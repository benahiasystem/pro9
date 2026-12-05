<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\{ApiProblem, NativeDocumentAttribution};
use Modules\Accounting\Support\{NativeChangeContract, NativePaymentMovement, ReconciliationHash as H, TenantDB as DB};

final class NativeIgtfTaxBaseline
{
    public const MANIFESTS = 'accounting_native_igtf_tax_baselines';
    public const ROWS = 'accounting_native_igtf_tax_base_rows';
    private const LEGACY_FORMAT = 'accounting.native-igtf-tax-baseline.v1';
    private const FORMAT = 'accounting.native-igtf-tax-baseline.v2';

    public function __construct(private NativeChangeContract $contract)
    {
    }

    /** The caller holds the V5 activation locks until this manifest and the epoch commit. */
    public function capture(string $epoch, array $binding): array
    {
        DB::assertReadSnapshot();
        DB::table(self::MANIFESTS)->insert(['epoch' => $epoch]);
        $projection = $this->contract->fiscalTaxBaselineProjection();
        DB::table(self::ROWS)->insertUsing(['epoch', 'native_id', 'image'], DB::table('document_taxes as t')
            ->selectRaw("?::uuid, t.id, $projection", [$epoch])->whereRaw('t.tax_kind COLLATE "C" = ?', ['IGTF']));
        [$count, $rowsHash] = $this->inventory($epoch, self::FORMAT);
        $manifest = ['format' => self::FORMAT, 'epoch' => $epoch, 'binding' => $binding,
            'checkpoint_sequence' => 0, 'row_count' => $count, 'rows_hash' => $rowsHash];
        $hash = H::content($manifest);
        DB::table(self::MANIFESTS)->where('epoch', $epoch)->update([
            'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR), 'manifest_hash' => $hash,
        ]);
        return ['manifest_hash' => $hash, 'row_count' => $count];
    }

    public function initialRow(array $boundary, string $taxId): ?array
    {
        $baseline = $this->selectedRows($boundary, [$taxId]);
        if (!$baseline) { return null; }
        $row = $baseline['rows'][$taxId] ?? [];
        $joint = $row['joint_rows'] ?? null;
        return ['manifest_hash' => $baseline['manifest_hash'], 'image' => $row['image'] ?? null,
            'joint' => $joint === null ? null : $this->jointEvidence($joint), 'joint_rows' => $joint];
    }

    /** Verifies the inventory once and only retains the requested tax images. */
    public function selectedRows(array $boundary, array $taxIds): ?array
    {
        DB::assertReadSnapshot();
        $epoch = $boundary['epoch'];
        $stored = DB::table(self::MANIFESTS)->where('epoch', $epoch)->first();
        if (!$stored) { return null; }
        if ($stored->manifest === null || $stored->manifest_hash === null) { throw $this->integrity(); }
        $manifest = json_decode($stored->manifest, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || !in_array($manifest['format'] ?? null, [self::FORMAT, self::LEGACY_FORMAT], true) || ($manifest['epoch'] ?? null) !== $epoch ||
            ($manifest['checkpoint_sequence'] ?? null) !== 0 ||
            H::content($manifest['binding'] ?? null) !== H::content($boundary['binding']) ||
            !hash_equals((string) $stored->manifest_hash, H::content($manifest))) {
            throw $this->integrity();
        }

        [$count, $rowsHash, $selected] = $this->inventory($epoch, $manifest['format'], $taxIds);
        if ($count !== ($manifest['row_count'] ?? null) || $rowsHash !== ($manifest['rows_hash'] ?? null)) {
            throw $this->integrity();
        }
        return ['manifest_hash' => $stored->manifest_hash, 'rows' => $selected];
    }

    private function inventory(string $epoch, string $format, array $taxIds = []): array
    {
        $count = 0;
        $wanted = array_fill_keys($taxIds, true);
        $selected = [];
        $hash = hash_init('sha256');
        foreach (DB::table(self::ROWS)->where('epoch', $epoch)->lazyById(128, 'native_id') as $row) {
            $evidence = json_decode($row->image, false, 512, JSON_THROW_ON_ERROR);
            $image = $format === self::FORMAT ? ($evidence->tax ?? null) : $evidence;
            if (!$image instanceof \stdClass || !$this->contract->validFiscalTaxImage($image) ||
                $image->id !== (string) $row->native_id || $image->tax_kind !== 'IGTF') {
                throw $this->integrity();
            }
            if ($format === self::FORMAT && !$this->validJointShape($evidence)) { throw $this->integrity(); }
            hash_update($hash, H::content($evidence));
            ++$count;
            if (isset($wanted[$image->id])) {
                $selected[$image->id] = ['image' => $image, 'joint_rows' => $format === self::FORMAT ? $evidence : null];
            }
        }
        return [$count, hash_final($hash), $selected];
    }

    private function validJointShape(object $row): bool
    {
        if (count(get_object_vars($row)) !== 4 || !property_exists($row, 'receipt') ||
            !is_array($row->applications ?? null) || count($row->applications) > 2 ||
            !is_array($row->movements ?? null) || count($row->movements) > 2) {
            return false;
        }
        if ($row->receipt !== null && (!$row->receipt instanceof \stdClass ||
            !(($row->receipt->payment ?? null) instanceof \stdClass))) { return false; }
        foreach ($row->applications as $application) {
            if (!$application instanceof \stdClass || !(($application->payment ?? null) instanceof \stdClass) ||
                !is_bool($application->has_movement ?? null)) { return false; }
        }
        foreach ($row->movements as $movement) {
            if (!$movement instanceof \stdClass || !$this->contract->validTreasuryImage($movement)) { return false; }
        }
        return true;
    }

    public function jointEvidence(object $row): array
    {
        $receipt = $row->receipt->payment ?? null;
        $application = count($row->applications) === 1 ? $row->applications[0] : null;
        $parent = $row->receipt->owner ?? null;
        $childOwner = $application->owner ?? null;
        $issuer = NativeDocumentAttribution::canonicalTaxId($parent->issuer_number ?? null);
        $linked = $receipt !== null && $application !== null &&
            ($receipt->id ?? null) === $row->tax->document_payment_id &&
            ($receipt->receipt_parent_id ?? null) === null && $row->tax->document_payment_id !== null &&
            ($application->payment->receipt_parent_id ?? null) === $row->tax->document_payment_id &&
            ($application->payment->document_id ?? null) === $row->tax->document_id &&
            ($receipt->date_of_payment ?? null) !== null &&
            $receipt->date_of_payment === ($application->payment->date_of_payment ?? null) &&
            ($receipt->currency_type_id ?? null) !== null &&
            $receipt->currency_type_id === ($application->payment->currency_type_id ?? null) &&
            $issuer !== null && $issuer === NativeDocumentAttribution::canonicalTaxId($childOwner->issuer_number ?? null) &&
            ($parent->id ?? null) === ($receipt->document_id ?? null) &&
            ($childOwner->id ?? null) === ($application->payment->document_id ?? null) &&
            !empty($parent->external_id) && !empty($childOwner->external_id) && !$application->has_movement;

        $treasury = 'unverified';
        if ($linked && count($row->movements) === 1 && ($row->movements[0]->payment_id ?? null) === $receipt->id &&
            ($row->movements[0]->payment_type ?? null) === NativePaymentMovement::TYPES['sales']) {
            $movement = clone $row->movements[0];
            $movement->report_context = json_encode($movement->treasury_context, JSON_THROW_ON_ERROR);
            $treasury = NativePaymentMovement::inspect([$movement], 'sales', $receipt->payment_method_type_id ?? null,
                $receipt->currency_type_id, $receipt->date_of_payment)['state'];
        }
        return ['status' => $linked ? 'linked' : 'requires_review', 'treasury_state' => $treasury,
            'application_count_up_to_two' => count($row->applications), 'movement_count_up_to_two' => count($row->movements),
            'tax_base_exact_preserved' => isset($row->receipt->tax_base_exact), 'evidence_hash' => H::content($row)];
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_IGTF_BASELINE_INTEGRITY', 'La línea base de IGTF difiere de la evidencia sellada.', 409);
    }
}
