<?php
// ######## INICIO TASAS COMERCIALES ########
namespace App\Services\ExchangeRates;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SalesExchangeRateService
{
    public function __construct(private BcvClient $client) {}

    private function db() { return DB::connection('tenant'); }
    private function settings() { return $this->db()->table('configurations')->orderBy('id'); }
    private function history() { return $this->db()->table('sales_exchange_rates'); }
    private function today(): string { return Carbon::now('America/Caracas')->toDateString(); }

    private function latest($config, string $date)
    {
        $query = $this->history()->where('mode', $config->sales_rate_mode)
            ->where('rate_date', '<=', $date)->orderByDesc('rate_date')->orderByDesc('id');
        if ($config->sales_rate_mode === 'manual') {
            return $date === $this->today()
                ? $query->where('version', $config->sales_rate_version)->first()
                : $query->first();
        }
        return (clone $query)->whereIn('origin', ['bcv','historical'])->first()
            ?? $query->where('origin', 'temporary')->where('version', $config->sales_rate_version)->first();
    }

    private function record($config, string $origin, string $rate, ?int $user, string $date): void
    {
        $this->history()->insert(['mode'=>$config->sales_rate_mode, 'version'=>$config->sales_rate_version,
            'origin'=>$origin, 'rate'=>ExchangeRateMath::rate($rate), 'rate_date'=>$date,
            'created_at'=>now(), 'user_id'=>$user]);
    }

    /** Preview a reference without changing the tenant, its retry window or its sale history. */
    public function preview(string $mode): array
    {
        $config = $this->settings()->first();
        $config->sales_rate_mode = $mode;
        $today = $this->today();
        $last = $this->latest($config, $today);
        if ($last && $last->origin === 'bcv' && $last->rate_date === $today) {
            return ['rate'=>ExchangeRateMath::rate($last->rate), 'warning'=>false];
        }
        try {
            return ['rate'=>$this->client->referenceRate($mode), 'warning'=>false];
        } catch (HttpException|ValidationException $e) {
            return ['rate'=>$last ? ExchangeRateMath::rate($last->rate) : null,
                'warning'=>true, 'date'=>$last?->rate_date, 'origin'=>$last?->origin];
        }
    }

    public function view(): array
    {
        $config = $this->settings()->first();
        $last = $this->latest($config, $this->today());
        return ['mode'=>$config->sales_rate_mode, 'version'=>(int)$config->sales_rate_version,
            'manual'=>$config->sales_manual_rate, 'rate'=>$last ? ExchangeRateMath::rate($last->rate) : null,
            'origin'=>$last?->origin, 'date'=>$last?->rate_date,
            'updated_at'=>$last?->created_at ? Carbon::parse($last->created_at)->setTimezone('America/Caracas')->toIso8601String() : null];
    }

    public function configure(string $mode, ?string $value, int $version, int $user, bool $temporary = false): array
    {
        return $this->db()->transaction(function () use ($mode, $value, $version, $user, $temporary) {
            $config = $this->settings()->lockForUpdate()->first();
            abort_unless(in_array($mode, ['manual','bcv_usd','bcv_eur'], true), 422, 'Referencia de ventas inválida.');
            abort_if((int)$config->sales_rate_version !== $version, 409, 'La configuración cambió. Actualice la pantalla.');
            $rate = $temporary || $mode === 'manual' ? ExchangeRateMath::rate($value) : null;
            if ($temporary) {
                abort_if($mode !== $config->sales_rate_mode || $mode === 'manual' ||
                    !$config->sales_rate_retry_at || Carbon::parse($config->sales_rate_retry_at)->gt(now()->addSeconds(30)) || $this->latest($config, $this->today()), 409,
                    'La contingencia ya no requiere una tasa temporal.');
            } else {
                $config->sales_rate_mode = $mode;
                $config->sales_rate_version++;
                $this->settings()->where('id', $config->id)->update(['sales_rate_mode'=>$mode,
                    'sales_manual_rate'=>$rate, 'sales_rate_version'=>$config->sales_rate_version,
                    'sales_rate_retry_at'=>null]);
            }
            if ($rate !== null) $this->record($config, $temporary ? 'temporary' : 'manual', $rate, $user, $this->today());
            return $this->view();
        });
    }

    // Reserve a short retry window without holding database locks during HTTP.
    private function refresh($config, string $date): void
    {
        if ($config->sales_rate_mode === 'manual' || $date !== $this->today()) return;
        $last = $this->latest($config, $date);
        if ($last && $last->origin === 'bcv' && $last->rate_date === $date) return;
        $query = $this->settings()->where('id', $config->id)->where('sales_rate_version', $config->sales_rate_version);
        if (!(clone $query)->where(fn($q) => $q->whereNull('sales_rate_retry_at')
            ->orWhere('sales_rate_retry_at', '<=', now()))->update(['sales_rate_retry_at'=>now()->addMinutes(2)])) return;
        try {
            $value = $this->client->referenceRate($config->sales_rate_mode);
        } catch (HttpException|ValidationException $e) {
            $this->db()->transaction(function () use ($query, $date) {
                $current = $query->lockForUpdate()->first();
                if (!$current) return;
                // Bootstrap dollar contingency from the tenant's unmodified original rates only.
                if ($current->sales_rate_mode === 'bcv_usd' && $this->db()->getSchemaBuilder()->hasTable('exchange_rates')) {
                    $previous = $this->db()->table('exchange_rates')->where('date', '<=', $date)
                        ->whereColumn('date', 'date_original')->whereColumn('sale', 'sale_original')
                        ->where('sale_original', '>', 0)->orderByDesc('date')->first();
                    $last = $this->latest($current, $date);
                    if ($previous && (!$last || $previous->date > $last->rate_date)
                        && ($rate = ExchangeRateMath::optionalRate($previous->sale_original))) {
                        $this->record($current, 'historical', $rate, null, $previous->date);
                    }
                }
                $query->update(['sales_rate_retry_at'=>now()->addSeconds(30)]);
            });
            return;
        }
        $this->db()->transaction(function () use ($query, $value, $date) {
            $current = $query->lockForUpdate()->first();
            if (!$current) return;
            $this->record($current, 'bcv', $value, null, $date);
            $query->update(['sales_rate_retry_at'=>null]);
        });
    }

    public function warm(string $date): void
    {
        $this->refresh($this->settings()->first(), $date);
    }

    public function resolve(string $date, ?int $claimFor = null, bool $refresh = true): array
    {
        if ($date > $this->today()) self::invalid('No se permiten tasas futuras.');
        if ($refresh) $this->warm($date);
        $config = $this->settings()->first();
        $last = $this->latest($config, $date);
        $result = ['mode'=>$config->sales_rate_mode, 'version'=>(int)$config->sales_rate_version];
        if ($date !== $this->today() && (!$last || $last->rate_date !== $date)) {
            self::invalid('No hay tasa de ventas registrada para esa fecha.');
        }
        if (!$last && $config->sales_rate_retry_at && Carbon::parse($config->sales_rate_retry_at)->gt(now()->addSeconds(30))) {
            abort(409, 'Se está consultando la tasa del BCV. Intente nuevamente en unos segundos.');
        }
        if (!$last) return $result + ['needs_temporary'=>true];
        $source = $last->origin === 'bcv' ? $last->mode : $last->origin;
        if ($last->origin === 'historical' || ($last->origin === 'bcv' && $last->rate_date !== $date)) {
            $source = $last->mode.'_fallback';
        }
        if ($claimFor !== null) {
            $result['claim'] = (string)Str::uuid();
            $this->db()->table('sales_rate_claims')->insert(['id'=>$result['claim'], 'rate_id'=>$last->id,
                'source'=>$source, 'user_id'=>$claimFor, 'issue_date'=>$date, 'created_at'=>now()]);
        }
        return $result + ['rate'=>ExchangeRateMath::rate($last->rate), 'date'=>$last->rate_date,
            'source'=>$source, 'warning'=>$last->origin === 'temporary' || str_ends_with($source, '_fallback')];
    }

    public static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['exchange_rate_sale'=>[$message]]);
    }

    public function apply(array &$data, bool $required = false): ?string
    {
        $id = $data['sales_rate_claim_id'] ?? null;
        if (!$id) {
            if ($required && app()->bound('request') && request()->is('documents', 'quotations', 'sale-notes')) {
                self::invalid('Actualice la tasa de venta antes de guardar.');
            }
            return null;
        }
        if (!is_string($id) || !Str::isUuid($id)) self::invalid('Referencia de tasa inválida.');
        $claim = $this->db()->table('sales_rate_claims')->where('id', $id)
            ->where('user_id', auth()->id())->whereNull('used_at')->lockForUpdate()->first();
        if (!$claim || $claim->issue_date !== ($data['date_of_issue'] ?? null)) self::invalid('La tasa no corresponde a esta operación.');
        $row = $this->history()->find($claim->rate_id);
        $rate = ExchangeRateMath::rate($row->rate);
        if (ExchangeRateMath::rate($data['exchange_rate_sale'] ?? null) !== $rate) self::invalid('La tasa de la venta fue modificada.');
        $data['exchange_rate_sale'] = $rate;
        $data['exchange_rate_source'] = $claim->source;
        $data['exchange_rate_date'] = $row->rate_date;
        foreach ($data['items'] as $key => $item) $data['items'][$key]['exchange_rate_sale'] = $rate;
        self::applyToPayments($data, $rate, $claim->source, $row->rate_date);
        if ($this->db()->table('sales_rate_claims')->where('id', $id)->whereNull('used_at')->update(['used_at'=>now()]) !== 1) {
            self::invalid('Esta referencia ya fue utilizada.');
        }
        return $id;
    }

    public static function applyToPayments(array &$data, string $rate, string $source, string $date): void
    {
        foreach ($data['payments'] ?? [] as $key => $payment) {
            if (!empty($payment['source_quotation_payment_id']) || !empty($payment['source_sale_note_payment_id'])
                || !empty($payment['source_technical_service_payment_id'])
                || (!empty($payment['id']) && (!empty($payment['quotation_id']) || !empty($payment['sale_note_id']) || !empty($payment['technical_service_id'])))) continue;
            if (isset($payment['exchange_rate']) && ExchangeRateMath::rate($payment['exchange_rate']) !== $rate
                && ($payment['currency_type_id'] ?? null) !== $data['currency_type_id']) self::invalid('La tasa del cobro no coincide con la venta.');
            $data['payments'][$key]['exchange_rate'] = $rate;
            $data['payments'][$key]['exchange_rate_source'] = $source;
            $data['payments'][$key]['exchange_rate_date'] = $date;
        }
    }

    /** A duplicate starts a new sale, without reusing the original reservation or receipts. */
    public function reserveDuplicate($source): ?array
    {
        if (!$source->sales_rate_claim_id && !$source->items()->withoutEagerLoads()->get()->contains(
            fn ($line) => data_get($line->calculation_snapshot, 'inputs.price_input.currency_type_id') === 'USD'
        )) return null;
        $date = $this->today();
        $reference = $this->resolve($date, auth()->id());
        if (empty($reference['claim'])) self::invalid('Registre una tasa temporal antes de duplicar la venta.');
        return ['sales_rate_claim_id'=>$reference['claim'], 'date_of_issue'=>$date,
            'exchange_rate_sale'=>$reference['rate'], 'items'=>[]];
    }

    public function applyDuplicate($copy, ?array $reference): void
    {
        if (!$reference) return;
        $copy->sales_rate_claim_id = $this->apply($reference);
        $copy->exchange_rate_sale = $reference['exchange_rate_sale'];
        $copy->date_of_issue = $reference['date_of_issue'];
    }

    public function restoreDuplicateInputs($line): bool
    {
        $inputs = $line->calculation_snapshot['inputs'] ?? [];
        if (($inputs['price_input']['currency_type_id'] ?? null) !== 'USD') return false;
        $line->price_input = $inputs['price_input'];
        if (isset($inputs['quantity_input'])) $line->quantity_input = $inputs['quantity_input'];
        return true;
    }

    public function link($record, ?string $id): void
    {
        if ($id) $this->db()->table($record->getTable())->where('id', $record->id)->update(['sales_rate_claim_id'=>$id]);
    }
}
// ######## FIN TASAS COMERCIALES ########
