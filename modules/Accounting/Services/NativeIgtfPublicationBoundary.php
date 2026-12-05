<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Str;

use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{NativeChangeContract, ReconciliationHash as H, TenantDB as DB};

/** A fiscal observation made under source locks, bound to an exact published prefix. */
final class NativeIgtfPublicationBoundary
{
    public const TABLE = 'accounting_native_igtf_boundaries';
    private const FORMAT = 'accounting.native-igtf-publication-boundary.v1';

    public function __construct(private NativeChangeContract $contract, private NativeChangeStream $stream,
        private NativeIgtfTaxBaseline $baseline)
    {
    }

    public function seal(string $epoch, ?array $anchor): array
    {
        if (DB::getDriverName() !== 'pgsql' || DB::transactionLevel() !== 0) {
            throw new ApiProblem('NATIVE_IGTF_BOUNDARY_ROOT', 'El punto fiscal requiere una transacción PostgreSQL propia.', 409);
        }

        return $this->contract->withInstallationLock(function () use ($epoch, $anchor) {
            $boundary = $this->stream->verifiedSnapshot($epoch, $anchor);
            $this->requireFiscalProfile($boundary);
            if ($boundary['pending'] !== 0) {
                throw new ApiProblem('NATIVE_IGTF_BOUNDARY_PENDING', 'Publica los cambios pendientes antes de sellar el punto fiscal.', 409);
            }
            if (($anchor['sequence'] ?? 0) !== $boundary['sequence'] || ($anchor['hash'] ?? null) !== $boundary['stream_hash']) {
                throw $this->integrity();
            }
            $baseline = $this->baseline->initialRow($boundary, '0');
            $retentions = app(NativeRetentionOpeningBaseline::class)->selected($boundary);
            $clock = DB::selectOne(<<<'SQL'
                SELECT to_char(instant AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS observed_at_utc,
                    (instant AT TIME ZONE 'America/Caracas')::date::text AS observed_date
                FROM (SELECT clock_timestamp() AS instant) AS observed
                SQL, [], false);
            $receipt = ['format' => self::FORMAT, 'epoch' => $epoch, 'binding' => $boundary['binding'],
                'capture_profile_version' => $boundary['capture_profile_version'],
                'sequence' => $boundary['sequence'], 'stream_hash' => $boundary['stream_hash'],
                'baseline_manifest_hash' => $baseline['manifest_hash'] ?? null,
                'observed_at_utc' => $clock->observed_at_utc, 'observed_date' => $clock->observed_date];
            if ($retentions !== null) { $receipt['retention_opening_hash'] = $retentions['manifest_hash']; }
            $receipt['retention_voucher_observation'] = app(NativeRetentionVoucherObservation::class)->capture($boundary);
            $hash = H::content($receipt);
            DB::table(self::TABLE)->insert(['epoch' => $epoch, 'receipt_hash' => $hash,
                'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
            return [...$receipt, 'receipt_hash' => $hash];
        }, true);
    }

    /** Resolve only a receipt whose hash was supplied independently of the database. */
    public function resolve(array $boundary, string $hash): array
    {
        DB::assertReadSnapshot();
        $this->requireFiscalProfile($boundary);
        if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) { throw $this->integrity(); }
        $stored = DB::table(self::TABLE)->where('epoch', $boundary['epoch'])->where('receipt_hash', $hash)->first();
        if (!$stored) { throw $this->integrity(); }
        $receipt = json_decode($stored->receipt, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($receipt) || !hash_equals($hash, H::content($receipt)) ||
            ($receipt['format'] ?? null) !== self::FORMAT || ($receipt['epoch'] ?? null) !== $boundary['epoch'] ||
            ($receipt['capture_profile_version'] ?? null) !== $boundary['capture_profile_version'] ||
            H::content($receipt['binding'] ?? null) !== H::content($boundary['binding']) ||
            !is_int($receipt['sequence'] ?? null) || $receipt['sequence'] < 0 || $receipt['sequence'] > $boundary['sequence'] ||
            !array_key_exists('stream_hash', $receipt) || !array_key_exists('baseline_manifest_hash', $receipt)) {
            throw $this->integrity();
        }

        if (array_key_exists('retention_opening_hash', $receipt) &&
            (!is_string($receipt['retention_opening_hash']) || !preg_match('/^[a-f0-9]{64}$/D', $receipt['retention_opening_hash']))) {
            throw $this->integrity();
        }
        if (array_key_exists('retention_voucher_observation', $receipt)) {
            $reference = $receipt['retention_voucher_observation'];
            if (!is_array($reference) || !Str::isUuid($reference['id'] ?? null) ||
                !is_string($reference['manifest_hash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $reference['manifest_hash'])) {
                throw $this->integrity();
            }
        }
        $publishedHash = $receipt['sequence'] === 0 ? null : DB::table('accounting_native_inbox')
            ->where('epoch', $boundary['epoch'])->where('stream_sequence', $receipt['sequence'])->value('stream_hash');
        if (($receipt['sequence'] > 0 && !is_string($publishedHash)) || $receipt['stream_hash'] !== $publishedHash) {
            throw $this->integrity();
        }
        return [...$receipt, 'receipt_hash' => $hash];
    }

    public function forReconciliation(string $hash, string $through): array
    {
        DB::assertReadSnapshot();
        $epoch = DB::table(self::TABLE)->where('receipt_hash', $hash)->value('epoch');
        if (!is_string($epoch)) { throw $this->integrity(); }
        $boundary = $this->stream->verifiedSnapshot($epoch);
        $receipt = $this->resolve($boundary, $hash);
        if ($receipt['observed_date'] !== $through) {
            throw new ApiProblem('NATIVE_IGTF_BOUNDARY_DATE',
                'La fecha observada del punto fiscal debe coincidir con la fecha final del corte.', 409);
        }
        return ['boundary' => $boundary, 'proof' => [
            'receipt_hash' => $receipt['receipt_hash'], 'observed_at_utc' => $receipt['observed_at_utc'],
            'observed_date' => $receipt['observed_date'], 'epoch' => $receipt['epoch'],
            'sequence' => $receipt['sequence'], 'stream_hash' => $receipt['stream_hash'],
            'baseline_manifest_hash' => $receipt['baseline_manifest_hash'], 'amounts_reconstructed_from_boundary' => false,
            ...array_intersect_key($receipt, ['retention_opening_hash' => true, 'retention_voucher_observation' => true]),
        ]];
    }

    public function verifyRetentionOpeningForRecovery(array $boundary): ?array
    {
        DB::assertReadSnapshot();
        $opening = app(NativeRetentionOpeningBaseline::class)->selected($boundary);
        $receipts = DB::table(self::TABLE)->where('epoch', $boundary['epoch'])
            ->where(fn($query) => $query->whereNotNull('receipt->retention_opening_hash')
                ->orWhereNotNull('receipt->retention_voucher_observation'));
        if ($opening === null && !$receipts->exists()) { return null; }
        $digest = hash_init('sha256');
        $count = 0;
        foreach ($receipts->lazyById(128, 'receipt_hash') as $row) {
            $receipt = $this->resolve($boundary, $row->receipt_hash);
            if (isset($receipt['retention_opening_hash']) &&
                ($opening['manifest_hash'] ?? null) !== $receipt['retention_opening_hash']) {
                throw new ApiProblem('NATIVE_RETENTION_OPENING_INTEGRITY', 'El recibo fiscal no coincide con la línea base recuperada.', 409);
            }
            if (isset($receipt['retention_voucher_observation'])) {
                app(NativeRetentionVoucherObservation::class)->selected([
                    ...$boundary, 'sequence' => $receipt['sequence'], 'stream_hash' => $receipt['stream_hash'],
                ], $receipt['retention_voucher_observation'], []);
            }
            hash_update($digest, $row->receipt_hash);
            ++$count;
        }
        return ['manifest_hash' => $opening['manifest_hash'] ?? null, 'receipt_count' => $count,
            'receipts_sha256' => hash_final($digest)];
    }

    private function requireFiscalProfile(array $boundary): void
    {
        if ($boundary['capture_profile_version'] !== NativeChangeContract::FISCAL_TAX_CONTEXT_VERSION) {
            throw new ApiProblem('NATIVE_IGTF_BOUNDARY_PROFILE', 'La época no conserva los cambios de impuestos de IGTF.', 409);
        }
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_IGTF_BOUNDARY_CHECKPOINT', 'El punto fiscal no corresponde a la secuencia publicada verificada.', 409);
    }
}
