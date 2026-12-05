<?php

namespace Modules\Accounting\Support;

use Modules\Accounting\Domain\ApiProblem;
use ZipArchive;

/** Stages verified bytes before publishing a complete ZIP. */
final class CompanyExitPackage
{
    public const MAX_BYTES = 104857600;
    private int $bytes = 0;
    private array $entries = [];

    public function __construct(private string $staging, private ZipArchive $zip)
    {
    }

    public function add(string $name, iterable $chunks, ?string $expected = null, ?int $expectedBytes = null): array
    {
        if (isset($this->entries[$name]) || !preg_match('/^[a-zA-Z0-9_\/-]+(?:\.[a-z]+)*$/D', $name) ||
            str_starts_with($name, '/') || str_contains($name, '..')) {
            throw new \LogicException('Identidad interna inválida para la exportación.');
        }
        if (count($this->entries) >= 20000) { throw $this->tooLarge(); }
        $file = $this->staging . '/' . count($this->entries);
        $stream = fopen($file, 'xb');
        if (!$stream) { throw new \RuntimeException('No se pudo preparar la exportación privada.'); }
        $digest = hash_init('sha256');
        $bytes = 0;
        try {
            foreach ($chunks as $chunk) {
                $length = strlen($chunk);
                $this->bytes += $length;
                $bytes += $length;
                if ($this->bytes > self::MAX_BYTES) { throw $this->tooLarge(); }
                if (fwrite($stream, $chunk) !== $length) {
                    throw new \RuntimeException('No se pudo conservar el contenido de la exportación.');
                }
                hash_update($digest, $chunk);
            }
        } finally {
            fclose($stream);
        }
        $hash = hash_final($digest);
        if (($expected !== null && !hash_equals($expected, $hash)) || ($expectedBytes !== null && $bytes !== $expectedBytes)) {
            throw self::unavailable();
        }
        if (!$this->zip->addFile($file, $name)) {
            throw new \RuntimeException('No se pudo añadir un archivo a la exportación.');
        }
        return $this->entries[$name] = ['bytes' => $bytes, 'sha256' => $hash];
    }

    public function addFile(string $name, ?string $path, ?string $sha256, ?int $bytes = null): void
    {
        if ($path === null || !is_file($path) || is_link($path) || !is_string($sha256) || !preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
            throw self::unavailable();
        }
        $this->add($name, $this->read($path), $sha256, $bytes);
    }

    private function read(string $path): iterable
    {
        $file = @fopen($path, 'rb');
        if (!$file) { throw self::unavailable(); }
        try {
            while (!feof($file)) {
                $bytes = fread($file, 65536);
                if ($bytes === false) { throw self::unavailable(); }
                yield $bytes;
            }
        } finally {
            fclose($file);
        }
    }

    public function entries(): array
    {
        return $this->entries;
    }

    private function tooLarge(): ApiProblem
    {
        return new ApiProblem('COMPANY_EXPORT_SIZE', 'La exportación supera el límite de descarga. Contacta al responsable del respaldo de la empresa.', 413);
    }

    public static function unavailable(): ApiProblem
    {
        return new ApiProblem('COMPANY_EXPORT_EVIDENCE', 'Un soporte o informe falta o cambió. Recupera su evidencia para generar el paquete completo.', 409);
    }
}
