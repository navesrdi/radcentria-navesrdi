<?php

namespace App\Domain\Evidence;

use App\Models\EvidenceSource;
use Illuminate\Support\Collection;

/**
 * Curated, versioned source catalog. Any reference not in the catalog is removed — never fabricated.
 */
class EvidenceCatalog
{
    public static function all(?string $audience = null): Collection
    {
        return EvidenceSource::query()
            ->when($audience, fn ($q) => $q->where('audience', $audience))
            ->orderBy('id')->get();
    }

    /** Canonical source URLs of the curated catalog (the only links Marie may render as clickable). */
    public static function canonicalUrls(): array
    {
        static $urls = null;

        return $urls ??= EvidenceSource::whereNotNull('url')->pluck('url')->filter()->values()->all();
    }

    /** @return list<string> */
    public static function filterIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if ($ids === []) {
            return [];
        }

        return EvidenceSource::whereIn('id', $ids)->pluck('id')->all();
    }

    /**
     * Keep only references whose sourceId exists in the catalog.
     *
     * @return array{0: list<array>, 1: int} [valid references, removed count]
     */
    public static function verifyReferences(array $refs, ?string $audience = null): array
    {
        $known = EvidenceSource::query()
            ->when($audience, fn ($q) => $q->where('audience', $audience))
            ->pluck('id')->flip();
        $valid = [];
        $removed = 0;
        foreach ($refs as $ref) {
            $id = is_array($ref) ? (string) ($ref['sourceId'] ?? '') : (string) $ref;
            if ($id !== '' && $known->has($id)) {
                $valid[] = ['sourceId' => $id, 'section' => is_array($ref) ? mb_substr((string) ($ref['section'] ?? ''), 0, 200) : ''];
            } else {
                $removed++;
            }
        }

        return [$valid, $removed];
    }

    public static function card(EvidenceSource $s): array
    {
        return [
            'id' => $s->id,
            'title' => $s->title,
            'organization' => $s->organization,
            'versionLabel' => $s->version_label,
            'url' => $s->url,
            'section' => $s->section,
            'scope' => $s->scope,
            'audience' => $s->audience,
            'accessedOn' => $s->accessed_on?->toDateString(),
            'status' => $s->status,
            'reviewer' => $s->reviewer,
            'summary' => $s->summary,
            'limitations' => $s->limitations,
            'urlStatus' => $s->url_status,
            'category' => $s->category,
            'modality' => $s->modality,
            'language' => $s->language,
            'storageMode' => $s->storage_mode,
            'usageRestrictions' => $s->usage_restrictions,
            'editionNote' => $s->edition_note,
        ];
    }
}
