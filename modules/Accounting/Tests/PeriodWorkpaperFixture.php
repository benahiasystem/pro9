<?php

namespace Modules\Accounting\Tests;

use Illuminate\Support\Str;
use Modules\Accounting\Models\{Attachment, Period};
use Modules\Accounting\Services\AttachmentStorage;
use Modules\Accounting\Support\PrivateStorage;

final class PeriodWorkpaperFixture
{
    public static function seed(Period $period, int $user): void
    {
        if (getenv('SAB_POSTGRES_TESTS') !== '1' && !config('accounting.isolated_tests')) {
            throw new \LogicException('Los papeles ficticios solo se preparan en pruebas.');
        }

        $id = (string) Str::uuid();
        $bytes = "Papel de trabajo ficticio de caja y bancos.\n";
        $sha = hash('sha256', $bytes);
        $relative = app(AttachmentStorage::class)->originalRelative($id);
        $directory = app(PrivateStorage::class)->directory(dirname($relative));
        if (file_put_contents($directory . '/original.bin', $bytes) !== strlen($bytes)) {
            throw new \RuntimeException('No se pudo preparar el archivo de la prueba.');
        }

        Attachment::create([
            'id' => $id,
            'resource_type' => 'period',
            'resource_id' => $period->id,
            'original_name' => 'conciliacion-ficticia.txt',
            'path' => $relative,
            'mime' => 'text/plain',
            'size' => strlen($bytes),
            'sha256' => $sha,
            'scan_status' => 'verified',
            'uploaded_by' => $user,
            'title' => 'Conciliación ficticia',
            'reason' => 'Soporte de las pruebas aisladas de cierre mensual.',
            'identity_hash' => hash('sha256', $id),
            'resource_version' => $period->version,
            'after_posting' => false,
        ]);
    }
}
