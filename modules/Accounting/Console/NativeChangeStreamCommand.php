<?php

namespace Modules\Accounting\Console;

use App\Tenancy\Environment;
use App\Tenancy\Models\Hostname;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\NativeChangeCheckpoint;
use Modules\Accounting\Services\NativeChangeStream;
use Modules\Accounting\Services\NativeSalesBaseline;
use Modules\Accounting\Services\{NativeSalesPaymentBaseline, NativeSalesPaymentReplay};
use Modules\Accounting\Services\NativeSalesReplay;
use Modules\Accounting\Services\NativePurchaseReviewTimeline;
use Modules\Accounting\Services\{NativeIgtfPublicationBoundary, NativeIgtfTaxReplay};
use Modules\Accounting\Support\ReconciliationScheduleTenant;

final class NativeChangeStreamCommand extends Command
{
    protected $signature = 'accounting:native-changes
        {action : activate, arm, publish, verify, upgrade-treasury, baseline-sales, verify-baseline-sales, replay-sales, baseline-sales-payments, verify-baseline-sales-payments, replay-sales-payments, baseline-purchase-payments, verify-baseline-purchase-payments, replay-purchase-payments, seal-igtf-boundary, replay-igtf-tax o verify-purchase-reviews}
        {--hostname= : Dominio exacto del tenant}
        {--epoch= : Época activa para publicar o verificar}
        {--limit=100 : Tamaño máximo del lote}
        {--checkpoint-sequence= : Secuencia conservada fuera del respaldo}
        {--checkpoint-hash= : Huella externa de esa secuencia}
        {--tax-id= : Identificador del impuesto para replay-igtf-tax}
        {--fiscal-boundary-hash= : Huella externa del punto fiscal que delimita el replay}
        {--fiscal-baseline-hash= : Huella de la línea base fiscal conservada fuera de SAB}
        {--include-fiscal-taxes : Captura cambios del IGTF al activar un tenant sin época}
        {--automatic : Usa el diario externo para publicar o cambiar el perfil}';
    protected $description = 'Gestiona el registro privado de cambios nativos de un tenant de SAB.';

    public function handle(NativeChangeStream $stream, NativeChangeCheckpoint $checkpoint, NativeSalesBaseline $baseline, NativeSalesReplay $replay, NativeSalesPaymentBaseline $payments, NativeSalesPaymentReplay $paymentReplay, NativePurchaseReviewTimeline $purchaseTimeline, NativeIgtfTaxReplay $fiscalReplay, NativeIgtfPublicationBoundary $publicationBoundary): int
    {
        try {
            $action = $this->argument('action');
            $hostname = $this->option('hostname');
            $epoch = $this->option('epoch');
            $limit = $this->option('limit');
            $automatic = $this->option('automatic');
            $fiscalTaxes = (bool) $this->option('include-fiscal-taxes');
            $taxId = $this->option('tax-id');
            $baselineHash = $this->option('fiscal-baseline-hash');
            $fiscalBoundaryHash = $this->option('fiscal-boundary-hash');
            $sequence = $this->option('checkpoint-sequence');
            $hash = $this->option('checkpoint-hash');
            $emptyUpgrade = $action === 'upgrade-treasury' && !$automatic && $sequence === '0' && $hash === null;
            $anchor = $sequence === null && $hash === null ? null : [
                'sequence' => $emptyUpgrade ? 0 : filter_var($sequence, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
                'hash' => $hash,
            ];
            if (!is_string($hostname) || trim($hostname) !== $hostname || $hostname === '' ||
                !in_array($action, ['activate', 'arm', 'publish', 'verify', 'upgrade-treasury', 'baseline-sales', 'verify-baseline-sales', 'replay-sales', 'baseline-sales-payments', 'verify-baseline-sales-payments', 'replay-sales-payments', 'baseline-purchase-payments', 'verify-baseline-purchase-payments', 'replay-purchase-payments', 'seal-igtf-boundary', 'replay-igtf-tax', 'verify-purchase-reviews'], true) ||
                !preg_match('/^(?:[1-9][0-9]?|100)$/D', (string) $limit) ||
                ($action !== 'activate' && !Str::isUuid($epoch ?? '')) ||
                ($action === 'activate' && ($epoch !== null || $anchor !== null)) ||
                ($fiscalTaxes && $action !== 'activate') ||
                (($action === 'replay-igtf-tax') !== is_string($taxId)) ||
                ($baselineHash !== null && ($action !== 'replay-igtf-tax' || !preg_match('/^[a-f0-9]{64}$/D', $baselineHash))) ||
                ($fiscalBoundaryHash !== null && ($action !== 'replay-igtf-tax' || !preg_match('/^[a-f0-9]{64}$/D', $fiscalBoundaryHash))) ||
                ($automatic && !in_array($action, ['publish', 'upgrade-treasury'], true)) ||
                (($automatic || in_array($action, ['arm', 'upgrade-treasury'], true)) && $anchor === null) ||
                ($anchor !== null && !$emptyUpgrade && (!is_int($anchor['sequence']) || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)))) {
                throw new ApiProblem('NATIVE_STREAM_COMMAND_OPTIONS', 'Indica el hostname exacto, la acción y la época correspondiente.');
            }
            $host = Hostname::query()->with('website')->where('fqdn', $hostname)->first();
            if (!$host?->website || $host->fqdn !== $hostname) {
                throw new ApiProblem('NATIVE_STREAM_TENANT', 'El hostname indicado no corresponde a un tenant activo.');
            }
            $environment = app(Environment::class);
            $environment->hostname($host);
            $environment->tenant($host->website);
            ReconciliationScheduleTenant::assertNative(true);
            $aliases = $host->website->hostnames()->pluck('fqdn')->all();
            $result = match ($action) {
                'activate' => $stream->activate($fiscalTaxes),
                'arm' => $checkpoint->arm($hostname, $epoch, $anchor, $aliases),
                'publish' => $automatic
                    ? $checkpoint->run($hostname, $epoch, $anchor, (int) $limit)
                    : $checkpoint->publishManually($hostname, $epoch, $anchor, (int) $limit, $aliases),
                'verify' => $stream->verify($epoch, $anchor),
                'upgrade-treasury' => $automatic
                    ? $checkpoint->upgradeTreasury($hostname, $epoch, $anchor)
                    : $checkpoint->upgradeTreasuryManually($hostname, $epoch, $anchor, $aliases),
                'baseline-sales' => $baseline->capture($epoch, $anchor),
                'verify-baseline-sales' => $baseline->verify($epoch, $anchor),
                'replay-sales' => $replay->verify($epoch, $anchor),
                'baseline-sales-payments' => $payments->capture($epoch, $anchor),
                'verify-baseline-sales-payments' => $payments->verify($epoch, $anchor),
                'replay-sales-payments' => $paymentReplay->verify($epoch, $anchor),
                'baseline-purchase-payments' => app(\Modules\Accounting\Services\NativePurchasePaymentBaseline::class)->capture($epoch, $anchor),
                'verify-baseline-purchase-payments' => app(\Modules\Accounting\Services\NativePurchasePaymentBaseline::class)->verify($epoch, $anchor),
                'replay-purchase-payments' => app(\Modules\Accounting\Services\NativePurchasePaymentReplay::class)->verify($epoch, $anchor),
                'seal-igtf-boundary' => $publicationBoundary->seal($epoch, $anchor),
                'replay-igtf-tax' => $fiscalReplay->verify($epoch, $taxId, $anchor, $baselineHash, $fiscalBoundaryHash),
                'verify-purchase-reviews' => $purchaseTimeline->verify($epoch, $anchor),
            };
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        } catch (ApiProblem $problem) {
            $this->error($problem->errorCode . ' · ' . $problem->getMessage());
            return self::FAILURE;
        } catch (\Throwable) {
            $this->error('NATIVE_STREAM_FAILED · No se confirmó la operación; revisa el esquema y el tenant.');
            return self::FAILURE;
        }
    }
}
