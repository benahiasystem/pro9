<?php

namespace Modules\Accounting\Console;

use App\Tenancy\Environment;
use App\Tenancy\Models\Hostname;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\Company;
use Modules\Accounting\Services\ArchiveRecovery;
use Modules\Accounting\Support\{ArchiveRecoveryReceipt, ReconciliationScheduleTenant};

final class RestoreArchive extends Command
{
    protected $signature = 'accounting:restore-archive
        {--hostname= : Dominio exacto del tenant de destino}
        {--company= : UUID de la empresa de destino}
        {--receipt= : Archivo JSON con el comprobante firmado}
        {--file= : Archivo de respaldo cuya huella coincide con el comprobante}';
    protected $description = 'Recupera un archivo contable histórico con evidencia de procedencia firmada.';

    public function handle(ArchiveRecovery $recovery): int
    {
        try {
            $hostname = $this->option('hostname');
            $companyId = $this->option('company');
            $receiptPath = $this->option('receipt');
            $file = $this->option('file');
            if (!is_string($hostname) || $hostname === '' || trim($hostname) !== $hostname || !Str::isUuid($companyId ?? '') ||
                !is_string($receiptPath) || !is_file($receiptPath) || is_link($receiptPath) || !is_string($file) || $file === '') {
                $this->error('Indica el tenant, la empresa, el comprobante firmado y la copia de respaldo.');
                return self::FAILURE;
            }
            $host = Hostname::query()->with('website')->where('fqdn', $hostname)->first();
            if (!$host?->website || $host->fqdn !== $hostname) {
                $this->error('El tenant indicado no corresponde a la instalación.');
                return self::FAILURE;
            }
            $environment = app(Environment::class);
            $environment->hostname($host);
            $environment->tenant($host->website);
            ReconciliationScheduleTenant::assertNative(true);
            $company = Company::withoutGlobalScopes()->findOrFail($companyId);
            $receipt = @file_get_contents($receiptPath, false, null, 0, ArchiveRecoveryReceipt::LIMIT + 1);
            if (!is_string($receipt)) {
                $this->error('No se pudo abrir el comprobante firmado.');
                return self::FAILURE;
            }
            $result = app(CompanyContext::class)->run($company, fn() => $recovery->restore($receipt, $file));
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (ApiProblem $problem) {
            $this->error($problem->errorCode . ' · ' . $problem->getMessage());
        } catch (\Throwable) {
            $this->error('No se confirmó la recuperación del archivo. Revisa el tenant, la empresa y la evidencia.');
        }
        return self::FAILURE;
    }
}
