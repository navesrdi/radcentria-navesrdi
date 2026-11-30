<?php

namespace App\Domain\Cases;

use App\Domain\Audit\AuditLogger;
use App\Domain\Screening\Egfr;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowException;
use App\Models\CaseFact;
use App\Models\ImagingCase;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Append-only facts with provenance. Every write bumps the case version under an optimistic check.
 */
class FactService
{
    /** @return array<string, CaseFact> current (latest, active, not superseded) fact per key */
    public function current(ImagingCase $case): array
    {
        return $this->currentCollection($case)->all();
    }

    public function currentCollection(ImagingCase $case): Collection
    {
        $facts = CaseFact::where('imaging_case_id', $case->id)->where('status', 'active')->orderBy('id')->get();
        $superseded = $facts->pluck('supersedes_id')->filter()->flip();

        return $facts->reject(fn ($f) => $superseded->has($f->id))
            ->groupBy('key')
            ->map(fn ($g) => $g->last());
    }

    /**
     * Record one or more facts. Each item: key, value, unit?, observed_on?, note?, supersedes_id?.
     *
     * @param  list<array>  $items
     * @return list<CaseFact>
     */
    public function record(ImagingCase $case, ?User $author, FactSource $source, array $items, ?int $expectedVersion, ?string $sourceDetail = null, string $status = 'active'): array
    {
        return DB::transaction(function () use ($case, $author, $source, $items, $expectedVersion, $sourceDetail, $status) {
            $case->refresh();
            if ($expectedVersion !== null && $case->version !== $expectedVersion) {
                throw WorkflowException::stale();
            }

            $current = $this->current($case);
            $created = [];
            $safetyChanged = false;

            foreach ($items as $item) {
                $key = $item['key'];
                if (! FactCatalog::exists($key)) {
                    throw new WorkflowException("Unknown checklist item: {$key}");
                }
                $unit = FactCatalog::get($key)['unit'] ?? null;
                $raw = $item['value'] ?? null;
                $note = $item['note'] ?? null;

                if ($key === 'serum_creatinine' && isset($item['unit']) && is_numeric($raw)) {
                    $inputUnit = $item['unit'];
                    $mg = Egfr::toMgDl((float) $raw, $inputUnit);
                    if (strtolower($inputUnit) !== 'mg/dl') {
                        $note = trim(($note ? $note.' · ' : '')."entered as {$raw} {$inputUnit}");
                    }
                    $raw = $mg;
                }

                $value = FactCatalog::normalize($key, $raw);
                if ($value === null) {
                    throw new WorkflowException('Invalid value for '.FactCatalog::get($key)['label'].'.');
                }

                $supersedes = $item['supersedes_id'] ?? ($current[$key]->id ?? null);
                if ($supersedes !== null && ! CaseFact::where('id', $supersedes)->where('imaging_case_id', $case->id)->exists()) {
                    throw new WorkflowException('Invalid superseded fact.');
                }

                $previous = $current[$key] ?? null;
                if ($status === 'active' && FactCatalog::isSafety($key) && (! $previous || $previous->value !== $value || $key === 'serum_creatinine')) {
                    $safetyChanged = true;
                }

                $created[] = CaseFact::create([
                    'imaging_case_id' => $case->id,
                    'key' => $key,
                    'value' => $value,
                    'unit' => $unit,
                    'observed_on' => $item['observed_on'] ?? null,
                    'source_type' => $source,
                    'source_detail' => $sourceDetail,
                    'author_id' => $author?->id,
                    'supersedes_id' => $status === 'active' ? $supersedes : null,
                    'status' => $status,
                    'note' => $note,
                    'case_version' => $case->version + 1,
                ]);
            }

            $this->bumpVersion($case);

            AuditLogger::record(
                $status === 'draft' ? 'facts.proposed' : 'facts.recorded',
                $author,
                $case,
                array_values(array_unique(array_map(fn ($i) => $i['key'], $items))),
            );

            if ($safetyChanged) {
                $this->invalidateDecisionsIfNeeded($case, $author);
            }

            app(ScreeningEngine::class)->evaluateAndStore($case);

            return $created;
        });
    }

    /** Promote an agent-proposed draft fact into an active patient-reported fact (human confirmation). */
    public function confirmDraft(ImagingCase $case, CaseFact $draft, User $user, ?int $expectedVersion = null): CaseFact
    {
        abort_unless($draft->imaging_case_id === $case->id && $draft->status === 'draft', 404);
        [$fact] = $this->record($case, $user, $draft->source_type, [[
            'key' => $draft->key,
            'value' => $draft->value,
            'note' => 'Confirmed from assistant proposal',
        ]], $expectedVersion, $draft->source_detail);
        $draft->status = 'accepted';
        $draft->save();

        return $fact;
    }

    public function bumpVersion(ImagingCase $case): void
    {
        $affected = ImagingCase::where('id', $case->id)->where('version', $case->version)
            ->update(['version' => $case->version + 1, 'updated_at' => now()]);
        if ($affected !== 1) {
            throw WorkflowException::stale();
        }
        $case->refresh();
    }

    /**
     * Invariant: if a safety-relevant fact is added after a decision, mark it stale and move the case to HOLD.
     */
    private function invalidateDecisionsIfNeeded(ImagingCase $case, ?User $author): void
    {
        $decision = $case->decisions()->where('is_stale', false)->latest('id')->first();
        $hasValidDecision = $decision && $decision->decision->permitsAcquisition();

        $holdStates = [CaseState::DecisionRecorded, CaseState::ReadyForAcquisition];
        $mustHold = in_array($case->state, $holdStates, true)
            || ($case->state === CaseState::ProtocolAssigned && $hasValidDecision);

        if ($decision && ! $decision->is_stale) {
            $decision->update(['is_stale' => true, 'stale_reason' => 'Safety-relevant information added after the decision', 'stale_at' => now()]);
            AuditLogger::record('decision.marked_stale', $author, $case, ['is_stale']);
        }

        if ($mustHold) {
            $from = $case->state;
            $affected = ImagingCase::where('id', $case->id)->where('version', $case->version)
                ->update(['state' => CaseState::Hold->value, 'version' => $case->version + 1, 'updated_at' => now()]);
            if ($affected !== 1) {
                throw WorkflowException::stale();
            }
            $case->refresh();
            AuditLogger::record('workflow.hold', null, $case, ['state'], $from->value, CaseState::Hold->value);
        }
    }
}
