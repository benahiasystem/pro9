<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\SpreadsheetText;

final class VatAnnexCsv
{
    public function write(array $evidence): string
    {
        $manifest = $evidence['manifest'];
        $annex = $manifest['vat_annex'] ?? null;
        if ($annex === null) {
            throw new ApiProblem('VAT_ANNEX_UNAVAILABLE', 'Este corte se conservó antes de incorporar el anexo de IVA.', 404);
        }

        $context = [$manifest['company']['name'], $manifest['company']['tax_id'],
            $manifest['filters']['from'], $manifest['filters']['to'], $evidence['run']->id,
            $evidence['run']->manifest_hash, $annex['currency']];
        $file = fopen('php://temp', 'w+b');
        try {
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, ['Empresa', 'RIF', 'Desde', 'Hasta', 'Corte', 'Huella del corte', 'Moneda',
                'Lado', 'Perfil', 'Mes', 'Concepto', 'Alícuota', 'Base', 'IVA', 'Registros por revisar'], ';', '"', '');
            if ($annex['groups'] === []) {
                $this->row($file, [...$context, '', '', ''], 'Sin eventos fiscales');
            }
            foreach ($annex['groups'] as $group) {
                foreach ($group['months'] as $month) {
                    $period = [...$context, $group['source_kind'], $group['profile'], $month['month']];
                    foreach ($month['rates'] as $rate) {
                        $this->row($file, $period, 'Alícuota', $rate['rate_percent'], $rate['base_ves'], $rate['vat_ves']);
                    }
                    foreach ($month['non_taxed_treatments'] as $treatment) {
                        $this->row($file, $period, $treatment['treatment'], base: $treatment['base_ves']);
                    }
                    $this->row($file, $period, 'Sin clasificar', base: $month['unclassified_base_ves'],
                        vat: $month['unclassified_vat_ves'], review: (string) count($month['records_requiring_review']));
                    $this->row($file, $period, 'Redondeo', base: $month['rounding_base_ves'], vat: $month['rounding_vat_ves']);
                }
            }
            rewind($file);
            return stream_get_contents($file);
        } finally {
            fclose($file);
        }
    }

    public function writeComparison(array $evidence): string
    {
        $manifest = $evidence['manifest'];
        if (!isset($manifest['coverage']['document_fiscal_events']['native_header_comparison'])) {
            throw new ApiProblem('VAT_COMPARISON_UNAVAILABLE', 'Este corte se conservó antes de incorporar el cotejo nativo de IVA.', 404);
        }
        $context = [$manifest['company']['name'], $manifest['company']['tax_id'],
            $manifest['filters']['from'], $manifest['filters']['to'], $evidence['run']->id, $evidence['run']->manifest_hash];
        $file = fopen('php://temp', 'w+b');
        try {
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, ['Empresa', 'RIF', 'Desde', 'Hasta', 'Corte', 'Huella del corte', 'Origen', 'Documento',
                'Tipo', 'Fecha fiscal', 'Perfil fiscal', 'Huella del registro', 'Huella de validación fiscal',
                'Huella del desglose de SAB', 'Evidencia', 'Concepto', 'Unidad', 'Estado',
                'SAB decimal', 'SAB numerador', 'SAB denominador', 'Validación decimal', 'Validación numerador', 'Validación denominador'],
                ';', '"', '');
            foreach ($evidence['records'] as $record) {
                foreach ($record['fiscal_events'] ?? [] as $event) {
                    $header = $event['native_comparison'] ?? ['status' => 'unverified'];
                    $breakdown = $event['native_vat_comparison'] ?? null;
                    $detail = [...$context, $record['identity'], $record['document']['number'],
                        $event['kind'], $event['fiscal_date'], $event['profile'], $record['evidence_hash'],
                        $event['snapshot_sha256'], $breakdown['native_rows_sha256'] ?? ''];
                    $this->comparisonRow($file, $detail, ['Cabecera', 'Resultado', $header['currency'] ?? '', $header['status']]);
                    foreach ($header['fields'] ?? [] as $field => $values) {
                        $status = in_array($field, $header['different_fields'], true) ? 'different'
                            : (in_array($field, $header['unverified_fields'], true) ? 'unverified' : 'matched');
                        $this->comparisonRow($file, $detail, ['Cabecera', $field, $field === 'exchange_rate' ? 'VES/USD' : $header['currency'], $status],
                            $values['native'], $values['validated']);
                    }
                    if (!$breakdown) { continue; }
                    $currency = $header['currency'] ?? '';
                    $this->comparisonRow($file, $detail, ['Desglose', 'Resultado', $currency, $breakdown['status']]);
                    foreach ($breakdown['buckets'] ?? [] as $bucket) {
                        foreach (['base', 'vat'] as $field) {
                            $this->comparisonRow($file, $detail, ['Desglose', $bucket['bucket'] . ' · ' . $field, $currency,
                                $bucket['matches'] ? 'matched' : 'different'], $bucket['native'][$field] ?? null, $bucket['validated'][$field] ?? null);
                        }
                    }
                    if (isset($breakdown['header_discount'])) {
                        $this->comparisonRow($file, $detail, ['Ajuste comercial', 'Descuento de cabecera', $currency, 'verified'],
                            $breakdown['header_discount']['amount']);
                        $this->comparisonRow($file, $detail, ['Ajuste comercial', 'Factor gravado', '', 'derived'],
                            $breakdown['header_discount']['taxable_factor'] ?? null);
                    }
                    if (isset($breakdown['header_charge'])) {
                        $this->comparisonRow($file, $detail, ['Ajuste comercial', 'Cargo de cabecera con clasificación fiscal pendiente', $currency, 'review_required'],
                            $breakdown['header_charge']['amount']);
                    }
                }
                if (ftell($file) > 100 * 1024 * 1024) {
                    throw new ApiProblem('VAT_COMPARISON_EXPORT_TOO_LARGE', 'El cotejo de IVA supera 100 MiB. Selecciona un corte más pequeño.', 413);
                }
            }
            rewind($file);
            return stream_get_contents($file);
        } finally {
            fclose($file);
        }
    }

    private function comparisonRow($file, array $context, array $row, ?array $source = null, ?array $validated = null): void
    {
        $text = array_map(SpreadsheetText::csv(...), [...$context, ...$row]);
        $numbers = [];
        foreach ([$source, $validated] as $amount) {
            if ($amount === null) {
                array_push($numbers, '', '', '');
                continue;
            }
            $decimal = D::represent($amount);
            $exact = D::fraction($amount);
            array_push($numbers, D::of($decimal)->isEqualTo(D::of($exact)) ? $decimal : '', $exact['n'], $exact['d']);
        }
        fputcsv($file, [...$text, ...array_map(fn(string $value) => SpreadsheetText::csv($value, true), $numbers)], ';', '"', '');
    }

    private function row($file, array $context, string $concept, string $rate = '', string $base = '', string $vat = '', string $review = ''): void
    {
        $text = array_map(SpreadsheetText::csv(...), [...$context, $concept]);
        $numbers = array_map(fn(string $amount) => SpreadsheetText::csv($amount, true), [$rate, $base, $vat, $review]);
        fputcsv($file, [...$text, ...$numbers], ';', '"', '');
    }
}
