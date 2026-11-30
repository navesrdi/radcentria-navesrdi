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
        $case->qrTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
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

        return DB::transaction(function () use ($staff, $hash, $column) {
            $qr = QrToken::where($column, $hash)->first();

            // Same generic failure for unknown, cross-tenant, expired, revoked and replayed tokens.
            if (! $qr || $qr->institution_id !== $staff->institution_id || $qr->revoked_at || $qr->redeemed_at || $qr->expires_at->isPast()) {
                AuditLogger::record('passport.redeem_denied', $staff, null, [], institutionId: $staff->institution_id);
                throw new PassportException;
            }
            $case = $qr->imagingCase;
            if (! CaseAccess::canView($staff, $case)) {
                AuditLogger::record('passport.redeem_denied', $staff, null, [], institutionId: $staff->institution_id);
                throw new PassportException;
            }

            $affected = QrToken::where('id', $qr->id)->whereNull('redeemed_at')
                ->update(['redeemed_at' => now(), 'redeemed_by' => $staff->id, 'updated_at' => now()]);
            if ($affected !== 1) {
                throw new PassportException;
            }
            AuditLogger::record('passport.redeemed', $staff, $case);

            return $case->refresh();
        });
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
