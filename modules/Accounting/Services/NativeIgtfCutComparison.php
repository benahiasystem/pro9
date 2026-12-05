<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, NativeDocumentAttribution, NativeSalesChange};

final class NativeIgtfCutComparison
{
    public function __construct(private NativeIgtfTaxReplay $replay) {}

    public function seal(array &$records, array $cut, string $bookTaxId): array
    {
        $operands = array_column(array_filter($records, fn($row) => isset($row['fiscal_cut_operand'])),
            'fiscal_cut_operand', 'identity');
        if (count($operands) > 250) {
            throw new ApiProblem('NATIVE_IGTF_CUT_LIMIT', 'El corte supera 250 cobros contabilizados con IGTF. Acorta el intervalo.', 413);
        }
        $images = $this->replay->imagesForCut($cut['boundary'], $cut['proof'],
            array_unique(array_column($operands, 'tax_id')));
        $documentIds = array_unique([...array_column($operands, 'native_principal_document_id'),
            ...array_column($operands, 'native_tax_document_id')]);
        $documents = $documentIds ? app(SabSourceReader::class)->attributedSalesQuery()
            ->whereIn('id', $documentIds)->pluck('external_id', 'id')->all() : [];
        $counts = ['matched' => 0, 'different' => 0, 'unverified' => 0];
        foreach ($records as &$record) {
            $source = $operands[$record['identity']] ?? null;
            unset($record['fiscal_cut_operand']);
            if (!$source) { continue; }

            $evidence = $this->compare($source, $images[$source['tax_id'] ?? ''] ?? [], $documents, $bookTaxId);
            $record['sealed_igtf_comparison'] = $evidence;
            ++$counts[$evidence['status']];
            if ($evidence['status'] !== 'matched') {
                $record['issues'][] = $evidence['status'] === 'different'
                    ? 'igtf_sealed_amounts_differ' : 'igtf_sealed_amounts_unverified';
            }
        }
        unset($record);
        return ['scope' => 'verified_posted_receipts_selected_in_capture', ...$counts];
    }

    private function compare(array $source, array $evidence, array $documents, string $bookTaxId): array
    {
        $tax = $evidence['tax_image'] ?? null;
        $receipt = $evidence['opening']->receipt ?? null;
        $application = $evidence['opening']->applications[0] ?? null;
        $book = NativeDocumentAttribution::canonicalTaxId($bookTaxId);
        if (!$tax || !$book ||
            (string) $tax->id !== ($source['tax_id'] ?? null) ||
            (string) $tax->document_payment_id !== ($source['payment_id'] ?? null) ||
            (string) $tax->document_id !== ($source['native_tax_document_id'] ?? null) ||
            ($application->payment->id ?? null) !== ($source['derived_payment_id'] ?? null) ||
            !$this->ownerMatches($receipt->owner ?? null, $source['native_principal_document_id'] ?? '', $documents, $book) ||
            !$this->ownerMatches($application->owner ?? null, $source['native_tax_document_id'] ?? '', $documents, $book)) {
            return ['status' => 'unverified', 'reason' => 'receipt_generation_unverified'];
        }

        $comparisons = [];
        $status = 'matched';
        foreach (NativeSalesChange::capturedAmounts($tax, ['amount', 'amount_ves']) as $field => $native) {
            $isVes = $field === 'amount_ves';
            $sealed = $native['exact'] ?? $native['recorded'];
            $posted = $source[$isVes ? 'tax_ves' : 'tax_original'] ?? null;
            if ($sealed === null || $posted === null) {
                return ['status' => 'unverified', 'reason' => 'missing_amount'];
            }
            try {
                $cutAmount = D::represent(D::of($sealed));
                $bookAmount = D::represent(D::of($posted));
            } catch (\Illuminate\Validation\ValidationException | \Brick\Math\Exception\MathException) {
                return ['status' => 'unverified', 'reason' => 'invalid_amount'];
            }
            if ($cutAmount !== $bookAmount) { $status = 'different'; }
            $comparisons[$field] = ['sealed' => $cutAmount, 'posted' => $bookAmount,
                'currency' => $isVes ? 'VES' : $source['document_currency']];
        }
        return ['status' => $status, 'amounts' => $comparisons];
    }

    private function ownerMatches(?object $owner, string $id, array $documents, string $book): bool
    {
        return ($owner->id ?? null) === $id && !empty($owner->external_id) &&
            $owner->external_id === ($documents[$id] ?? null) &&
            NativeDocumentAttribution::canonicalTaxId($owner->issuer_number ?? null) === $book;
    }
}
