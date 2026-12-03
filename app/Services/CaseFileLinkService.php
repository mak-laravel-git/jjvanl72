<?php

namespace App\Services;

use App\Models\DentalCase;
use App\Models\DentalCaseFile;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Builds and verifies the public links used in the "case created" email.
 *
 * A link is an opaque, URL-safe token: the case/file ids and expiry are
 * encrypted with the application key (AES + HMAC), so nothing in the URL can
 * be read, guessed or altered. No database row is kept, which means a single
 * link cannot be revoked individually.
 */
class CaseFileLinkService
{
    public const TYPE_FILE = 'file';

    public const TYPE_ZIP = 'zip';

    public function fileUrl(DentalCaseFile $file): string
    {
        return $this->url([
            't' => self::TYPE_FILE,
            'c' => (int) $file->case_id,
            'f' => (int) $file->id,
        ]);
    }

    public function zipUrl(DentalCase $case): string
    {
        return $this->url([
            't' => self::TYPE_ZIP,
            'c' => (int) $case->id,
        ]);
    }

    /**
     * Decrypt and validate a token. Returns null when it is not a genuine
     * link (tampered, truncated, wrong key, malformed payload).
     *
     * @return array{type: string, case_id: int, file_id: int|null, expires_at: int}|null
     */
    public function decode(string $token): ?array
    {
        try {
            $json = Crypt::decryptString($this->fromUrlSafe($token));
            $payload = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|Throwable) {
            return null;
        }

        if (! is_array($payload)) {
            return null;
        }

        $type = $payload['t'] ?? null;
        $caseId = $payload['c'] ?? null;
        $fileId = $payload['f'] ?? null;
        $expiresAt = $payload['e'] ?? null;

        $valid = in_array($type, [self::TYPE_FILE, self::TYPE_ZIP], true)
            && is_int($caseId)
            && is_int($expiresAt)
            && ($type === self::TYPE_ZIP || is_int($fileId));

        if (! $valid) {
            return null;
        }

        return [
            'type' => $type,
            'case_id' => $caseId,
            'file_id' => $type === self::TYPE_FILE ? $fileId : null,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @param  array{expires_at: int}  $payload
     */
    public function isExpired(array $payload): bool
    {
        return $payload['expires_at'] < now()->getTimestamp();
    }

    /**
     * @param  array<string, int|string>  $payload
     */
    private function url(array $payload): string
    {
        $payload['e'] = now()->addDays($this->ttlDays())->getTimestamp();

        $token = $this->toUrlSafe(Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)));

        return route('public.case-files.show', ['token' => $token]);
    }

    private function ttlDays(): int
    {
        return max(1, (int) config('mail.case_notifications.link_ttl_days', 30));
    }

    private function toUrlSafe(string $encrypted): string
    {
        return rtrim(strtr(base64_encode($encrypted), '+/', '-_'), '=');
    }

    private function fromUrlSafe(string $token): string
    {
        $decoded = base64_decode(strtr($token, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }
}
