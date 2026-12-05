<?php

namespace Modules\Accounting\Console;

use Illuminate\Console\Command;
use Modules\Accounting\Support\WorkspaceAuthorizationSigner;

final class VerifyPwaBuild extends Command
{
    protected $signature = 'accounting:verify-pwa-build {--path= : Carpeta del compilado que se publicará}';
    protected $description = 'Comprueba el alcance instalable y la clave de firma del paquete PWA';

    public function handle(): int
    {
        try {
            $directory = $this->option('path') ?: public_path('contabilidad');
            $build = $this->readJson($directory . '/accounting-build.json');
            $manifest = $this->readJson($directory . '/manifest.webmanifest');
            if (($build['schema'] ?? null) !== 1 || ($build['scope'] ?? null) !== '/contabilidad/' ||
                ($manifest['scope'] ?? null) !== '/contabilidad/' || ($manifest['start_url'] ?? null) !== '/contabilidad/' ||
                ($manifest['id'] ?? null) !== '/contabilidad/' || ($manifest['display'] ?? null) !== 'standalone') {
                throw new \RuntimeException('El paquete no declara el alcance instalable de Contabilidad en SAB.');
            }

            $key = $build['workspace_key_id'] ?? null;
            $signer = WorkspaceAuthorizationSigner::configured();
            if (!is_string($key) || !hash_equals($signer->publicKeyId(), $key)) {
                throw new \RuntimeException('El paquete fue compilado con una clave pública distinta a la de esta instalación.');
            }

            foreach (['index.html', 'sw.js'] as $file) {
                $path = $directory . '/' . $file;
                if (!is_file($path) || !is_readable($path) || filesize($path) === 0) {
                    throw new \RuntimeException('El paquete está incompleto. Falta ' . $file . '.');
                }
            }

            $entry = $build['entry'] ?? null;
            if (!is_string($entry) || !preg_match('#^assets/[a-zA-Z0-9_.-]+\.js$#D', $entry)) {
                throw new \RuntimeException('El paquete no identifica un módulo de entrada válido.');
            }
            $entryPath = $directory . '/' . $entry;
            $code = is_file($entryPath) ? @file_get_contents($entryPath) : false;
            $html = @file_get_contents($directory . '/index.html');
            if (!is_string($code) || !str_contains($code, $signer->publicKeyBase64()) ||
                !is_string($html) || !str_contains($html, '/contabilidad/' . $entry)) {
                throw new \RuntimeException('La aplicación compilada no está vinculada a la clave pública de esta instalación.');
            }

            $this->info('El paquete corresponde a la clave de esta instalación y declara el alcance /contabilidad/.');
            return self::SUCCESS;
        } catch (\RuntimeException $problem) {
            $this->error($problem->getMessage());
            return self::FAILURE;
        } catch (\JsonException $problem) {
            $this->error('El paquete contiene metadatos JSON inválidos.');
            return self::FAILURE;
        }
    }

    private function readJson(string $path): array
    {
        $contents = is_file($path) ? @file_get_contents($path, false, null, 0, 16385) : false;
        if (!is_string($contents) || strlen($contents) > 16384) {
            throw new \RuntimeException('Faltan metadatos válidos del paquete. Comprueba ' . basename($path) . '.');
        }
        $decoded = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Los metadatos del paquete deben ser un objeto JSON.');
        }
        return $decoded;
    }
}
