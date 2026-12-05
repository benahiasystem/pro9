<?php

namespace Modules\Accounting\Console;

use Illuminate\Console\Command;
use Modules\Accounting\Support\WorkspaceAuthorizationSigner;

final class InitializeWorkspaceSigning extends Command
{
    protected $signature = 'accounting:workspace-signing-key';
    protected $description = 'Prepara la clave de trabajo local de esta instalación y muestra solo su clave pública';

    public function handle(): int
    {
        try {
            if (!extension_loaded('sodium')) {
                throw new \RuntimeException('La firma de copias locales requiere PHP Sodium.');
            }
            $path = config('accounting.workspace_signing_seed_file');
            if (!is_string($path) || $path === '') {
                throw new \RuntimeException('Configura la ruta privada de la semilla de trabajo local.');
            }
            if (is_link($path)) {
                throw new \RuntimeException('La semilla configurada debe ser un archivo privado regular.');
            }
            if (!file_exists($path)) {
                $this->createSeed($path);
            }
            clearstatcache(true, $path);
            if (is_link($path) || !is_file($path)) {
                throw new \RuntimeException('La semilla configurada debe ser un archivo privado regular.');
            }
            $this->line(WorkspaceAuthorizationSigner::configured()->publicKeyBase64());
            return self::SUCCESS;
        } catch (\RuntimeException $problem) {
            $this->error($problem->getMessage());
            return self::FAILURE;
        }
    }

    private function createSeed(string $path): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('SAB no pudo preparar el directorio privado de firma.');
        }
        $temporary = @tempnam($directory, '.workspace-');
        if ($temporary === false) {
            throw new \RuntimeException('SAB no pudo preparar el archivo privado de firma.');
        }
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        try {
            if (realpath(dirname($temporary)) !== realpath($directory) || !@chmod($temporary, 0600) ||
                @file_put_contents($temporary, $seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
                throw new \RuntimeException('SAB no pudo guardar la semilla privada.');
            }
            // Publish the complete private file without replacing any existing seed.
            if (!@link($temporary, $path) && !is_file($path)) {
                throw new \RuntimeException('SAB no pudo publicar la semilla privada en el directorio configurado.');
            }
        } finally {
            sodium_memzero($seed);
            @unlink($temporary);
        }
    }
}
