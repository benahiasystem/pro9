<?php

namespace Modules\Accounting\Support;

final class CaptureRecoveryAuthorization
{
    public const FORMAT = 'accounting.capture-recovery-authorization.v1';
    private const LIMIT = 8192;

    public function read(string $path, array $review): ?array
    {
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $contents = @file_get_contents($path, false, null, 0, self::LIMIT + 1);
        return is_string($contents) ? $this->verify($contents, $review) : null;
    }

    public function verify(string $contents, array $review): ?array
    {
        $key = config('accounting.capture_recovery.public_key');
        $expected = $review['review_sha256'] ?? null;
        unset($review['review_sha256']);
        if (strlen($contents) > self::LIMIT || !$this->digest($key) || !$this->digest($expected)
            || !hash_equals($expected, ReconciliationHash::content($review))) {
            return null;
        }

        try {
            $envelope = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
            $payload = $envelope['payload'] ?? null;
            $signature = $envelope['signature'] ?? null;
            if (!is_string($payload) || !is_string($signature) || !preg_match('/^[a-f0-9]{128}$/D', $signature)
                || !sodium_crypto_sign_verify_detached(hex2bin($signature), self::FORMAT . "\0" . $payload, hex2bin($key))) {
                return null;
            }
            $authorization = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
            if (($authorization['format'] ?? null) !== self::FORMAT
                || ($authorization['review_sha256'] ?? null) !== $expected
                || !$this->digest($authorization['source_fence_sha256'] ?? null)
                || !is_int($authorization['expires_at'] ?? null)
                || $authorization['expires_at'] <= now()->timestamp) {
                return null;
            }
            return [
                'review_sha256' => $expected,
                'source_fence_sha256' => $authorization['source_fence_sha256'],
                'expires_at' => $authorization['expires_at'],
                'authorization_sha256' => hash('sha256', self::FORMAT . "\0" . $payload . "\0" . $signature),
            ];
        } catch (\JsonException | \TypeError) {
            return null;
        }
    }

    private function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }
}
