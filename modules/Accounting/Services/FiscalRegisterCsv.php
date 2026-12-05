<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Support\SpreadsheetText;

final class FiscalRegisterCsv
{
    public const FORMAT_VERSION = '1.1-draft';

    private const FIELD_LABELS = [
        'total' => 'Total', 'base' => 'Base', 'vat' => 'IVA',
        'other_taxes' => 'Otros tributos', 'rounding' => 'Redondeo',
    ];

    public function write(array $register): string
    {
        $file = fopen('php://temp', 'w+b');
        try {
            fwrite($file, "\xEF\xBB\xBF");
            $this->row($file, ['Tipo', 'Perfil', 'Mes', 'Fecha fiscal', 'Fecha de emisión', 'Documento',
                'Control', 'Contraparte', 'RIF', 'Inicio observado', 'Final observado', 'Alícuota o tratamiento',
                'Base VES', 'IVA VES', 'Otros tributos VES', 'Total VES', 'Estado o incidencias', 'Empresa',
                'RIF empresa', 'Desde', 'Hasta', 'Registro', 'Formato', 'Huella de consulta',
                'Campo cotejado', 'Esperado VES', 'Contabilizado VES', 'Resultado del cotejo', 'Asiento', 'Fecha contable']);
            foreach ($register['sections'] as $section) {
                $prefix = [$section['profile']];
                foreach ($section['rows'] as $row) {
                    $amount = $row['amounts_ves'];
                    $state = $row['status'];
                    if (isset($row['ledger'])) {
                        $state .= ' · ' . $row['ledger']['status'];
                        foreach ($row['ledger']['entries'] as $entry) {
                            $state .= ' · ' . $entry['reference'] . ' ' . $entry['accounting_date'];
                            foreach ($entry['reversals'] as $reversal) {
                                $state .= ' · Reverso ' . $reversal['reference'] . ' ' . $reversal['accounting_date'];
                            }
                        }
                    }
                    $this->data($file, $register, ['Documento', ...$prefix, substr($row['fiscal_date'], 0, 7),
                        $row['fiscal_date'], $row['issue_date'], $row['number'], $row['control_number'],
                        $row['party']['name'] ?? '', $row['party']['tax_id'] ?? '', '', '', '',
                        $amount['base'], $amount['vat'], $amount['other_taxes'], $amount['total'], $state]);
                    $this->ledger($file, $register, $section['profile'], $row);
                    if (isset($row['voided_amounts_ves'])) {
                        $original = $row['voided_amounts_ves'];
                        $this->data($file, $register, ['Antecedente anulado', ...$prefix, substr($row['fiscal_date'], 0, 7),
                            $row['fiscal_date'], $row['issue_date'], $row['number'], $row['control_number'],
                            '', '', '', '', '', $original['base'], $original['vat'], $original['other_taxes'],
                            $original['total'], 'Importes históricos fuera de los totales']);
                    }
                }
                foreach ($section['formal_months'] ?? [] as $month) {
                    if ($register['side'] !== 'sales') { continue; }
                    foreach ($month['rows'] as $row) {
                        $this->data($file, $register, ['Venta diaria', ...$prefix, $month['month'], $row['date'],
                            '', '', '', '', '', $row['first_invoice'], $row['last_invoice'], '',
                            '', '', '', $row['total_ves'], implode(', ', $row['issues'])]);
                    }
                }
                foreach ($section['ordinary_months'] ?? [] as $month) {
                    $summary = [...$prefix, $month['month'], '', '', '', '', '', '', '', ''];
                    foreach ($month['rates'] as $rate) {
                        $this->data($file, $register, ['IVA por alícuota', ...$summary, $rate['rate_percent'],
                            $rate['base_ves'], $rate['vat_ves'], '', '', '']);
                    }
                    foreach ($month['non_taxed_treatments'] as $treatment) {
                        $this->data($file, $register, ['Base sin IVA', ...$summary, $treatment['treatment'],
                            $treatment['base_ves'], '', '', '', '']);
                    }
                    $this->data($file, $register, ['Sin clasificación', ...$summary, '',
                        $month['unclassified_base_ves'], $month['unclassified_vat_ves'], '', '', '']);
                    $this->data($file, $register, ['Redondeo', ...$summary, '',
                        $month['rounding_base_ves'], $month['rounding_vat_ves'], '', '', '']);
                }
            }
            $this->data($file, $register, ['Consulta preliminar', ...array_fill(0, 16, '')]);
            rewind($file);
            return stream_get_contents($file);
        } finally {
            fclose($file);
        }
    }

    private function ledger($file, array $register, string $profile, array $row): void
    {
        foreach ($row['ledger']['entries'] ?? [] as $entry) {
            $identity = [$profile, substr($row['fiscal_date'], 0, 7), $row['fiscal_date'],
                $row['issue_date'], $row['number'], $row['control_number']];
            $comparison = $entry['amount_comparison'] ?? null;
            $reference = [$entry['reference'], $entry['accounting_date']];
            $columns = array_pad(['Cotejo contable', ...$identity], 17, '');
            if (!$comparison) {
                $this->data($file, $register, $columns, ['', '', '', 'Importes sin verificar', ...$reference]);
            } else {
                if ($comparison['purchase_vat_in_cost']) {
                    $columns[16] = 'La base contable incluye el IVA incorporado al costo';
                }
                foreach ($comparison['fields'] as $field => $amount) {
                    $status = match (true) {
                        $amount['posted_ves'] === null => 'Importe contable sin verificar',
                        $amount['matches'] => 'Verificado',
                        default => 'Por revisar',
                    };
                    $this->data($file, $register, $columns, [self::FIELD_LABELS[$field] ?? $field,
                        $amount['expected_ves'], $amount['posted_ves'], $status, ...$reference]);
                }
                if ($comparison['unidentified_lines']) {
                    $this->data($file, $register, $columns,
                        ['', '', '', 'Renglones sin identificar: ' . $comparison['unidentified_lines'], ...$reference]);
                }
            }
            foreach ($entry['reversals'] as $reversal) {
                $status = $reversal['lines_match'] ? 'Renglones verificados' : 'Renglones por revisar';
                $this->data($file, $register, array_pad(['Cotejo de reverso', ...$identity], 17, ''),
                    ['', '', '', $status, $reversal['reference'], $reversal['accounting_date']]);
            }
        }
    }

    private function data($file, array $register, array $columns, array $comparison = []): void
    {
        $this->row($file, [...$columns, $register['company']['name'], $register['company']['tax_id'],
            $register['from'], $register['to'], $register['side'], $register['format_version'], $register['review_token'],
            ...array_pad($comparison, 6, '')]);
    }

    private function row($file, array $values): void
    {
        foreach ($values as $index => $value) {
            $numeric = ($index >= 12 && $index <= 15) || in_array($index, [25, 26], true);
            $values[$index] = SpreadsheetText::csv((string) $value, $numeric);
        }
        fputcsv($file, $values, ';', '"', '');
    }
}
