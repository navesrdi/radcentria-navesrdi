<?php

namespace App\Domain\Passport;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\CaseAccess;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\Role;
use App\Models\ImagingCase;
use App\Models\QrToken;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Imaging Passport: opaque, high-entropy, expiring, single-redemption handoff token.
 * Only hashes are stored. The QR carries only the token URL — no personal or medical data.
 * The token alone never grants access: redemption requires an authorized staff session.
 */
class PassportService
{
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ'; // no 0/O/1/I/L

    /** @return array{token: string, code: string, model: QrToken} plaintext is returned once, never stored */
    public function issue(ImagingCase $case, ?User $by): array
    {
        $case->qrTokens()->whereNull('revoked_at')->whereNull('redeemed_at')->update(['revoked_at' => now()]);

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $code = $this->randomCode();
        $ttl = WorkflowPolicy::for($case)->passportTtlHours();

        $model = QrToken::create([
            'imaging_case_id' => $case->id,
            'institution_id' => $case->institution_id,
            'token_hash' => self::hash($token),
            'code_hash' => self::hash(self::normalizeCode($code)),
            'purpose' => 'intake_handoff',
            'expires_at' => now()->addHours($ttl),
            'created_by' => $by?->id,
        ]);

        // Plaintext is kept only in the patient's session so they can re-display it (never in DB or logs).
        session()->put("passport.{$case->id}", Crypt::encryptString(json_encode(['token' => $token, 'code' => $code, 'id' => $model->id])));
        AuditLogger::record('passport.issued', $by, $case);

        return ['token' => $token, 'code' => $code, 'model' => $model];
    }

    public function revoke(ImagingCase $case, User $by): void
    {
        // Only unredeemed tokens are revoked (a redemption that already happened stays on record).
        $case->qrTokens()->whereNull('revoked_at')->whereNull('redeemed_at')->update(['revoked_at' => now()]);
        session()->forget("passport.{$case->id}");
        AuditLogger::record('passport.revoked', $by, $case);
    }

    /** Active plaintext passport for the patient (from their session) if still valid. */
    public function activeForPatient(ImagingCase $case): ?array
    {
        $enc = session("passport.{$case->id}");
        if (! $enc) {
            return null;
        }
        try {
            $s = json_decode(Crypt::decryptString($enc), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        $model = QrToken::find($s['id']);
        if (! $model || $model->revoked_at || $model->redeemed_at || $model->expires_at->isPast()) {
            return ['status' => $model?->redeemed_at ? 'redeemed' : 'expired'] + ($model ? ['expiresAt' => $model->expires_at->toIso8601String()] : []);
        }

        return ['status' => 'active', 'token' => $s['token'], 'code' => $s['code'], 'expiresAt' => $model->expires_at->toIso8601String()];
    }

    /**
     * Redeem by token (QR) or short code (manual). Returns the case or throws PassportException
     * with a generic message (no enumeration hints).
     */
    public function redeem(User $staff, ?string $token, ?string $code): ImagingCase
    {
        if (! $staff->role->isStaff() || $staff->role === Role::Admin) {
            throw new PassportException;
        }

        $hash = $token !== null ? self::hash($token) : ($code !== null ? self::hash(self::normalizeCode($code)) : null);
        if ($hash === null) {
            throw new PassportException;
        }
        $column = $token !== null ? 'token_hash' : 'code_hash';

        // No wrapping transaction on purpose (Sprint 5): reads first, then ONE autocommit conditional UPDATE. A
        // read-then-write transaction on SQLite (WAL) fails immediately with SQLITE_BUSY when another worker commits
        // in between; a single UPDATE simply waits for the write lock (busy_timeout) and then re-checks every
        // condition. Denials are audited OUTSIDE any transaction so a rollback can never erase them.
        $deny = function (string $why) use ($staff) {
            AuditLogger::record('passport.redeem_denied', $staff, null, [$why], institutionId: $staff->institution_id);
            throw new PassportException;
        };
        $qr = QrToken::where($column, $hash)->first();
        // Same generic failure for unknown, cross-tenant, expired, revoked and replayed tokens.
        if (! $qr || $qr->institution_id !== $staff->institution_id || $qr->revoked_at || $qr->redeemed_at || $qr->expires_at->isPast()) {
            $deny('invalid');
        }
        $case = $qr->imagingCase;
        if (! CaseAccess::canView($staff, $case)) {
            $deny('access');
        }

        return (function () use ($qr, $staff, $case, $deny) {

            // Single conditional UPDATE: consumption, expiry, revocation and tenant are checked atomically, so two
            // workers (or a consume racing a revoke) can never both succeed. SQLite serializes writers; the loser
            // sees 0 affected rows and gets the same generic failure (audited).
            $affected = QrToken::where('id', $qr->id)
                ->whereNull('redeemed_at')->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->where('institution_id', $staff->institution_id)
                ->update(['redeemed_at' => now(), 'redeemed_by' => $staff->id, 'updated_at' => now()]);
            if ($affected !== 1) {
                $deny('race_or_revoked');
            }
            AuditLogger::record('passport.redeemed', $staff, $case);

            return $case->refresh();
        })();
    }

    /**
     * Judge demo handoff (P0): the sandbox nurse imports the active passport of THEIR sandbox case without a camera
     * or a copied code. Same atomic conditional UPDATE and audit as a scan; validated on the server: demo mode, a
     * demo nurse of this very sandbox session, the sandbox's own case, CaseAccess, not expired / revoked / redeemed.
     *
     * @return array{case: ?ImagingCase, reason: ?string}
     */
    public function demoHandoff(User $staff, ?string $sessionSandboxKey, ?ImagingCase $sandboxCase): array
    {
        if (! config('radcentria.demo_mode') || ! $staff->is_demo || $staff->role !== Role::Nurse
            || $staff->sandbox_key === null || $sessionSandboxKey === null || ! hash_equals($staff->sandbox_key, $sessionSandboxKey)
            || ! $sandboxCase || $sandboxCase->sandbox_key !== $staff->sandbox_key || ! CaseAccess::canView($staff, $sandboxCase)) {
            return ['case' => null, 'reason' => 'not_allowed'];
        }
        $qr = $sandboxCase->qrTokens()->latest('id')->first();
        if (! $qr) {
            return ['case' => null, 'reason' => 'none'];
        }
        if ($qr->redeemed_at) {
            return ['case' => null, 'reason' => 'redeemed'];
        }
        if ($qr->revoked_at || $qr->expires_at->isPast()) {
            return ['case' => null, 'reason' => 'expired'];
        }
        $affected = QrToken::where('id', $qr->id)->whereNull('redeemed_at')->whereNull('revoked_at')
            ->where('expires_at', '>', now())->where('institution_id', $staff->institution_id)
            ->update(['redeemed_at' => now(), 'redeemed_by' => $staff->id, 'updated_at' => now()]);
        if ($affected !== 1) {
            AuditLogger::record('passport.redeem_denied', $staff, null, ['race_or_revoked'], institutionId: $staff->institution_id);

            return ['case' => null, 'reason' => 'redeemed'];
        }
        AuditLogger::record('passport.redeemed', $staff, $sandboxCase, ['demo_handoff']);

        return ['case' => $sandboxCase->refresh(), 'reason' => null];
    }

    /** Status of the sandbox case's passport for the nurse's handoff card (no token is ever exposed). */
    public function demoHandoffStatus(User $staff, ?string $sessionSandboxKey, ?ImagingCase $sandboxCase): ?array
    {
        if (! config('radcentria.demo_mode') || ! $staff->is_demo || $staff->role !== Role::Nurse || ! $sandboxCase
            || $staff->sandbox_key === null || $sessionSandboxKey !== $staff->sandbox_key || $sandboxCase->sandbox_key !== $staff->sandbox_key) {
            return null;
        }
        $qr = $sandboxCase->qrTokens()->latest('id')->first();
        $status = match (true) {
            ! $qr => 'none',
            $qr->redeemed_at !== null => 'redeemed',
            $qr->revoked_at !== null || $qr->expires_at->isPast() => 'expired',
            default => 'active',
        };

        return ['status' => $status, 'caseId' => $sandboxCase->id, 'reference' => $sandboxCase->reference, 'patient' => $sandboxCase->patient->name];
    }

    public static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    public static function normalizeCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    private function randomCode(): string
    {
        $chars = '';
        for ($i = 0; $i < 10; $i++) {
            $chars .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        return 'RC-'.substr($chars, 0, 5).'-'.substr($chars, 5);
    }

    public static function shouldStartNursing(ImagingCase $case, User $staff): bool
    {
        return $case->state === CaseState::IntakeSubmitted && $staff->role === Role::Nurse;
    }
}
