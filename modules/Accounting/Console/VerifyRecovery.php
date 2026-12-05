<?php

namespace Modules\Accounting\Console;

use App\Tenancy\Environment;
use App\Tenancy\Models\Hostname;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\{NativeChangeCheckpoint, RecoveryReadiness};
use Modules\Accounting\Support\{CaptureRecoveryAuthorization, ReconciliationScheduleTenant};

final class VerifyRecovery extends Command
{
    protected $signature = 'accounting:verify-recovery
        {--hostname= : Dominio exacto del tenant recuperado}
        {--native-mode= : Estado de origen conservado fuera del respaldo: inactive, manual o scheduled}
        {--native-epoch= : Época conservada fuera del respaldo}
        {--checkpoint-sequence= : Secuencia semilla en modo scheduled, o última confirmada en modo manual}
        {--checkpoint-hash= : Huella externa de esa secuencia}
        {--record-controls : Calcula los controles en la instalación de origen detenida}
        {--expected-controls-sha256= : Huella de los controles del corte conservada fuera del respaldo}
        {--capture-authorization= : Archivo firmado de autorización para revisar el destino de captura}
        {--record-binding-intent : Guarda la autorización pendiente en el diario externo programado}
        {--apply-binding-intent : Aplica la autorización pendiente y reanuda la captura del destino}';
    protected $description = 'Comprueba el Diario, la auditoría, los archivos privados y la publicación nativa recuperada.';

    public function handle(RecoveryReadiness $readiness, CaptureRecoveryAuthorization $authorizations, NativeChangeCheckpoint $checkpoint): int
    {
        try {
            $hostname = $this->option('hostname');
            $mode = $this->option('native-mode');
            $epoch = $this->option('native-epoch');
            $sequence = $this->option('checkpoint-sequence');
            $hash = $this->option('checkpoint-hash');
            $record = $this->option('record-controls');
            $expected = $this->option('expected-controls-sha256');
            $authorizationPath = $this->option('capture-authorization');
            $recordIntent = $this->option('record-binding-intent');
            $applyIntent = $this->option('apply-binding-intent');
            $anchor = null;
            if (!is_string($hostname) || $hostname === '' || trim($hostname) !== $hostname ||
                !in_array($mode, ['inactive', 'manual', 'scheduled'], true) ||
                ($authorizationPath !== null && ($authorizationPath === '' || $mode === 'inactive' || $record)) ||
                (($recordIntent || $applyIntent) && ($authorizationPath === null || $mode !== 'scheduled'))
                || ($recordIntent && $applyIntent) ||
                ($record ? $expected !== null : (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D', $expected)))) {
                throw $this->optionsProblem();
            }
            if ($mode === 'inactive') {
                if ($epoch !== null || $sequence !== null || $hash !== null) { throw $this->optionsProblem(); }
            } else {
                $anchor = $this->anchor($mode, $epoch, $sequence, $hash);
            }

            $host = Hostname::query()->with('website')->where('fqdn', $hostname)->first();
            if (!$host?->website || $host->fqdn !== $hostname) {
                throw new ApiProblem('RECOVERY_TENANT', 'El dominio indicado no corresponde al tenant recuperado.');
            }
            $environment = app(Environment::class);
            $environment->hostname($host);
            $environment->tenant($host->website);
            ReconciliationScheduleTenant::assertNative(true);

            if ($applyIntent) {
                if (!app()->isDownForMaintenance()) {
                    throw new ApiProblem('RECOVERY_MAINTENANCE', 'Detén la instalación restaurada antes de aplicar la identidad de captura.', 409);
                }
                $receipt = $checkpoint->applyBindingIntent($hostname, $epoch, $anchor, $expected, $authorizationPath);
                $this->line(json_encode(['state' => 'binding_applied', 'capture_resumed' => true, 'receipt' => $receipt],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                return self::SUCCESS;
            }

            if ($recordIntent) {
                $intent = $checkpoint->recordBindingIntent($hostname, $epoch, $anchor, $expected, $authorizationPath);
                $this->line(json_encode(['state' => 'binding_intent_recorded', 'capture_resumed' => false,
                    'intent' => $intent], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                return self::SUCCESS;
            }

            $result = $readiness->verify($hostname, $mode, $epoch, $anchor, $expected);
            if ($authorizationPath !== null) {
                $review = $result['capture_binding_review'] ?? null;
                $authorization = $review === null ? null : $authorizations->read($authorizationPath, $review);
                $result['capture_binding_authorization_verified'] = $authorization !== null;
                if ($authorization !== null) {
                    $result['capture_binding_authorization'] = $authorization;
                }
            }
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            return $result['state'] === ($record ? 'checks_passed' : 'ready') ? self::SUCCESS : self::FAILURE;
        } catch (ApiProblem $problem) {
            $this->error($problem->errorCode . ' · ' . $problem->getMessage());
        } catch (\Throwable) {
            $this->error('RECOVERY_VERIFICATION_FAILED · No se pudo verificar la recuperación. Revisa el esquema y los permisos de lectura.');
        }
        return self::FAILURE;
    }

    private function anchor(string $mode, ?string $epoch, ?string $sequence, ?string $hash): array
    {
        if (!Str::isUuid($epoch ?? '')) { throw $this->optionsProblem(); }
        if ($mode === 'manual' && $sequence === '0' && $hash === null) {
            return ['sequence' => 0, 'hash' => null];
        }
        $parsed = filter_var($sequence, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($parsed) || $hash === null || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw $this->optionsProblem();
        }
        return ['sequence' => $parsed, 'hash' => $hash];
    }

    private function optionsProblem(): ApiProblem
    {
        return new ApiProblem('RECOVERY_OPTIONS', 'Indica el dominio exacto, el estado nativo de origen y si vas a obtener o cotejar los controles del corte. Para un estado nativo activo indica también su época y punto externo.');
    }
}
