<?php

namespace Modules\Accounting\Support;

use Modules\Accounting\Domain\ApiProblem;

final class WorkspaceAuthorizationSigner
{
    private function __construct(private string $publicKey, private ?string $privateKey)
    {
    }

    public function __destruct()
    {
        if ($this->privateKey !== null) {
            sodium_memzero($this->privateKey);
        }
    }

    public static function configured(): self
    {
        $path = config('accounting.workspace_signing_seed_file');
        if (!is_string($path) || !is_file($path)) {
            throw new ApiProblem('WORKSPACE_SIGNER_UNAVAILABLE', 'SAB necesita configurar la firma de autorizaciones locales antes de preparar la copia.', 503);
        }
        $seed = @file_get_contents($path, false, null, 0, 33);
        if (!is_string($seed) || !extension_loaded('sodium') || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new ApiProblem('WORKSPACE_SIGNER_UNAVAILABLE', 'La firma de autorizaciones locales de SAB no está disponible.', 503);
        }

        try {
            return self::fromSeed($seed);
        } finally {
            sodium_memzero($seed);
        }
    }

    public static function fromSeed(string $seed): self
    {
        $pair = sodium_crypto_sign_seed_keypair($seed);

        try {
            return new self(sodium_crypto_sign_publickey($pair), sodium_crypto_sign_secretkey($pair));
        } finally {
            sodium_memzero($pair);
        }
    }

    public function publicKeyBase64(): string
    {
        return base64_encode($this->publicKey);
    }

    public function publicKeyId(): string
    {
        return hash('sha256', $this->publicKey);
    }

    public function seal(array $package, string $origin, ?string $challenge): array
    {
        $permissions = $package['company']['permissions'];
        $roles = $package['company']['roles'];
        sort($permissions, SORT_STRING);
        sort($roles, SORT_STRING);
        $issued = (int) now()->format('Uu');
        $payload = json_encode([
            'format' => 'sab.accounting.workspace.authorization.v1',
            'schema' => $package['schema'],
            'origin' => $origin,
            'challenge' => $challenge,
            'signed_at' => $issued,
            'tenant' => $package['backup_tenant'],
            'user' => (int) $package['user']['id'],
            'company' => $package['company']['id'],
            'organization' => $package['company']['organization_id'],
            'device' => $package['device_id'],
            'issued_at' => $package['issued_at'],
            'expires_at' => $package['expires_at'],
            'period' => $package['period'],
            'from' => $package['scope']['from'],
            'to' => $package['scope']['to'],
            'maximum_days' => $package['scope']['maximum_days'],
            'role' => $package['company']['role'],
            'roles' => $roles,
            'permissions' => $permissions,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return [
            'key_id' => $this->publicKeyId(),
            'challenge' => $challenge,
            'signed_at' => $issued,
            'payload' => base64_encode($payload),
            'signature' => base64_encode(sodium_crypto_sign_detached($payload, $this->privateKey)),
        ];
    }
}
