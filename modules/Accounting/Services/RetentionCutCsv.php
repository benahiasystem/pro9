<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Support\SpreadsheetText;

final class RetentionCutCsv
{
    public function write(array $evidence): string
    {
        $file = fopen('php://temp', 'w+b');
        try {
            fwrite($file, "\xEF\xBB\xBF");
            $this->row($file, ['Lado', 'Impuesto', 'Dirección', 'Comprobante', 'Fecha comprobante', 'Factura',
                'Contraparte', 'RIF contraparte', 'Concepto', 'Moneda', 'Base', 'Porcentaje', 'Retenido',
                'Aplicado en moneda de factura', 'Moneda de factura', 'Estado del registro', 'Asiento',
                'Fecha asiento', 'Identificador de reverso', 'Fecha reverso', 'Incidencias', 'Tarea',
                'Empresa', 'RIF empresa', 'Desde', 'Hasta', 'Corte', 'Huella del corte', 'Huella del registro',
                'Aplicación revertida en moneda de factura', 'Estado en el punto fiscal', 'Aplicado en el punto fiscal',
                'Moneda en el punto fiscal', 'Aplicado al cierre contable', 'Moneda al cierre contable',
                'Comprobante en el sello', 'Fecha del comprobante en el sello', 'Moneda del comprobante cotejado',
                'Base de retención cotejada', 'Base imponible cotejada', 'Importe retenido cotejado', 'Porcentaje de retención cotejado']);

            $manifest = $evidence['manifest'];
            $run = $evidence['run'];
            $context = [$manifest['company']['name'], $manifest['company']['tax_id'],
                $manifest['filters']['from'], $manifest['filters']['to'], $run->id, $run->manifest_hash];
            foreach ($evidence['records'] as $record) {
                if ($record['kind'] !== NativeRetentionReconciliation::KIND) { continue; }
                $current = $record['current'];
                $hasSealedVoucher = ($record['sealed_retention_voucher']['status'] ?? null) === 'observed';
                if ($current || empty($record['received']) || $hasSealedVoucher) {
                    $this->voucher($file, $record, $context, 'SAB', $current ?? []);
                }
                foreach ($record['received'] as $book) {
                    $this->voucher($file, $record, $context, 'Contabilidad', $book);
                }
            }
            rewind($file);
            return stream_get_contents($file);
        } finally {
            fclose($file);
        }
    }

    private function voucher($file, array $record, array $context, string $side, array $observation): void
    {
        $voucher = $observation['voucher'] ?? [];
        $exact = $voucher['exact'] ?? [];
        $directions = ['received' => 'Recibida', 'issued' => 'Emitida'];
        $reversalDate = $observation['reversal_date'] ?? substr((string) ($observation['reversed_at'] ?? ''), 0, 10);
        $reversedAmount = $observation['reversed_applied_original'] ??
            (($observation['observed_state'] ?? null) === 'reversed' ? ($observation['applied_original'] ?? null) : null);
        $sealed = $record['sealed_retention_state'] ?? [];
        $fiscal = $side === 'SAB' ? ($sealed['application'] ?? []) : [];
        $book = $side === 'Contabilidad' ? ($sealed['application']['book_at_interval_end'] ?? []) : [];
        $sealedVoucher = $record['sealed_retention_voucher'] ?? [];
        $documentary = $side === 'SAB' ? $sealedVoucher : ($sealedVoucher['book'] ?? []);
        $documentAmounts = $documentary['amounts'] ?? [];
        $this->row($file, [
            $side, $record['tax'], $directions[$observation['direction'] ?? 'received'],
            $voucher['number'] ?? '', $voucher['event_date'] ?? $observation['voucher_date'] ?? '',
            $record['document']['number'], $observation['party']['name'] ?? '',
            $observation['party']['tax_id'] ?? $voucher['native']['agent_rif'] ?? '', $voucher['concept'] ?? '',
            $voucher['currency'] ?? '', $this->amount($exact['base'] ?? null),
            $this->amount($exact['percentage'] ?? null), $this->amount($exact['amount'] ?? null),
            $this->amount(array_key_exists('applied_original', $observation) ? $observation['applied_original'] : ($exact['applied_amount'] ?? null)),
            $observation['invoice_currency'] ?? '', $observation['state'] ?? $observation['status'] ?? 'unavailable',
            $observation['entry_reference'] ?? '', $observation['accounting_date'] ?? '',
            $observation['reversal_entry_id'] ?? '', $reversalDate,
            implode(', ', $record['issues']), $record['task_id'] ?? '', ...$context, $record['evidence_hash'], $this->amount($reversedAmount),
            $side === 'SAB' ? ($sealed['state'] ?? $sealed['integrity'] ?? '') : '',
            $this->amount($fiscal['amount'] ?? null), $fiscal['currency'] ?? '',
            $this->amount($book['amount'] ?? null), $book['currency'] ?? '',
            $documentary['voucher_number'] ?? '', $documentary['voucher_date'] ?? '', $documentary['currency'] ?? '',
            $this->amount($documentAmounts['base'] ?? null), $this->amount($documentAmounts['taxable_base'] ?? null),
            $this->amount($documentAmounts['amount'] ?? null), $this->amount($documentary['percentage'] ?? null),
        ]);
    }

    private function amount(?array $fraction): string
    {
        if ($fraction === null) { return ''; }
        $value = D::represent($fraction);
        return D::of($value)->isEqualTo(D::of($fraction)) ? $value : $fraction['n'] . '/' . $fraction['d'];
    }

    private function row($file, array $columns): void
    {
        foreach ($columns as $index => $value) {
            $columns[$index] = SpreadsheetText::csv((string) $value, ($index >= 10 && $index <= 13) || in_array($index, [29, 31, 33, 38, 39, 40, 41], true));
        }
        fputcsv($file, $columns, ';', '"', '');
    }
}
