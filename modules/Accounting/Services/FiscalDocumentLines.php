<?php

namespace Modules\Accounting\Services;

use Brick\Math\BigDecimal;

final class FiscalDocumentLines
{
    public const PAYABLE = 'Cuenta por pagar por el total de la factura.';
    public const RECEIVABLE = 'Cuenta por cobrar por el total de la factura.';
    public const PURCHASE_COST = 'Compra e IVA incorporado al costo según el perfil revisado.';
    public const PURCHASE_BASE = 'Base de la compra.';
    public const SALES_BASE = 'Ingreso por la operación, sin volver a reconocerlo al cobrar.';
    public const NOTE_BASE = 'Ajuste de la base según la nota validada.';
    public const VAT = 'IVA según las reglas y el perfil capturados en la validación.';
    public const OTHER = 'Otros tributos con determinación documentada.';
    public const ROUNDING = 'Diferencia explícita de redondeo al convertir a VES.';

    public const IGTF_RECEIVABLE = 'Cuenta por cobrar de la nota de IGTF.';
    public const IGTF_PAYABLE = 'IGTF por enterar de la nota de débito.';
    public const IGTF_APPLICATION = 'Aplicación del cobro fiscal derivado de SAB.';

    public function compareIgtfNote(array $row, iterable $lines, array $plan): array
    {
        $fiscal = $row['voided_amounts_ves'] ?? $row['amounts_ves_exact'];
        $total = BigDecimal::of($fiscal['total']);
        $tax = BigDecimal::of($fiscal['other_taxes']);
        $roles = [
            self::IGTF_RECEIVABLE => ['debit', 'credit', $plan['tax_item']['account_id'] ?? null, $total],
            self::IGTF_PAYABLE => ['credit', 'debit', $plan['accounts']['tax_account_id'] ?? null, $tax],
            self::IGTF_APPLICATION => ['credit', 'debit', $plan['tax_item']['account_id'] ?? null, $total],
        ];
        $grouped = [];
        foreach ($lines as $line) {
            if (isset($roles[$line->description])) { $grouped[$line->description][] = $line; }
        }
        $matches = [];
        $observed = [];
        foreach ($roles as $description => [$side, $opposite, $account, $amount]) {
            $group = $grouped[$description] ?? [];
            $line = count($group) === 1 ? $group[0] : null;
            $value = $line ? BigDecimal::of($line->{$side}) : null;
            $observed[$description] = $value;
            $matches[$description] = $line && $account && $line->account_id === $account &&
                $line->document_reference === $row['number'] && $value->isEqualTo($amount) &&
                BigDecimal::of($line->{$opposite})->isZero();
        }
        $valid = $matches[self::IGTF_RECEIVABLE] && $matches[self::IGTF_APPLICATION] &&
            $tax->isEqualTo($total) && $total->isPositive() && BigDecimal::of($fiscal['base'])->isZero() &&
            BigDecimal::of($fiscal['vat'])->isZero() && ($plan['tax_item']['source_document_id'] ?? null) === $row['document_id'] &&
            BigDecimal::of($plan['tax_item']['book_amount'] ?? '0')->isEqualTo($total);
        return ['status' => $valid && $matches[self::IGTF_PAYABLE] ? 'matched' : 'amounts_require_review',
            'purchase_vat_in_cost' => false, 'fields' => [
                'total' => $this->result($total, $observed[self::IGTF_RECEIVABLE], $valid, false),
                'other_taxes' => $this->result($tax, $observed[self::IGTF_PAYABLE], $matches[self::IGTF_PAYABLE], false),
            ], 'unidentified_lines' => 0];
    }

    public function compare(array $row, iterable $lines, ?array $note = null): array
    {
        $purchase = str_starts_with($row['kind'], 'purchase_');
        $creditNote = str_ends_with($row['kind'], '_credit_note');
        $debitBase = $purchase !== $creditNote;
        $cost = $purchase && ($row['rule_snapshot']['profile']['details']['input_tax_treatment'] ?? 'cost') !== 'deductible';
        $fiscal = $row['voided_amounts_ves'] ?? $row['amounts_ves_exact'];
        $base = BigDecimal::of($fiscal['base'])->abs();
        $vat = BigDecimal::of($fiscal['vat'])->abs();
        $other = BigDecimal::of($fiscal['other_taxes'])->abs();
        $total = BigDecimal::of($fiscal['total'])->abs();
        $baseAndVat = $base->plus($vat);
        $expected = [
            'total' => [$purchase ? self::PAYABLE : self::RECEIVABLE, !$debitBase, $total],
            'base' => [$note ? self::NOTE_BASE : ($purchase ? ($cost ? self::PURCHASE_COST : self::PURCHASE_BASE) : self::SALES_BASE),
                $debitBase, $cost ? $baseAndVat : $base],
            'vat' => [self::VAT, $debitBase, $cost ? BigDecimal::zero() : $vat],
            'other_taxes' => [self::OTHER, $debitBase, $other],
        ];
        $rounding = $baseAndVat->plus($other)->minus($total);
        $expected['rounding'] = [self::ROUNDING, $debitBase ? $rounding->isNegative() : $rounding->isPositive(), $rounding->abs()];
        $byDescription = [];
        $ordered = [];
        foreach ($lines as $line) {
            $byDescription[$line->description][] = $line;
            $ordered[] = $line;
        }
        if ($note) { unset($expected['total']); }
        $fields = [];
        $matched = true;
        foreach ($expected as $field => [$description, $debit, $amount]) {
            $items = $byDescription[$description] ?? [];
            unset($byDescription[$description]);
            $line = $items[0] ?? null;
            $observed = !$items && $amount->isZero() ? BigDecimal::zero() : (count($items) === 1
                ? BigDecimal::of($debit ? $line->debit : $line->credit) : null);
            $valid = $observed !== null && $observed->isEqualTo($amount) && (!$line ||
                (BigDecimal::of($debit ? $line->credit : $line->debit)->isZero() &&
                    $line->document_reference === $row['number']));
            $fields[$field] = $this->result($amount, $observed, $valid, $creditNote && $field !== 'rounding');
            $matched = $matched && $valid;
        }
        if ($note) {
            $samePlan = $this->sameNoteLines($note['lines'] ?? [], $ordered);
            $observed = BigDecimal::zero();
            foreach ($byDescription as $group) {
                foreach ($group as $line) { $observed = $observed->plus($line->debit)->minus($line->credit); }
            }
            if ($debitBase) { $observed = $observed->negated(); }
            $valid = $samePlan && $observed->isEqualTo($total);
            $fields = ['total' => $this->result($total, $observed, $valid, $creditNote), ...$fields];
            $matched = $matched && $valid;
            if ($samePlan) { $byDescription = []; }
        }
        return ['status' => $matched && !$byDescription ? 'matched' : 'amounts_require_review',
            'purchase_vat_in_cost' => $cost, 'fields' => $fields, 'unidentified_lines' => array_sum(array_map('count', $byDescription))];
    }

    private function sameNoteLines(array $expected, array $posted): bool
    {
        if (!$expected || count($expected) !== count($posted)) { return false; }
        foreach ($expected as $index => $line) {
            foreach (['account_id', 'description', 'document_reference'] as $field) {
                if (($line[$field] ?? null) !== $posted[$index]->{$field}) { return false; }
            }
            foreach (['debit', 'credit'] as $field) {
                if (!BigDecimal::of($line[$field])->isEqualTo($posted[$index]->{$field})) { return false; }
            }
        }
        return true;
    }

    private function result(BigDecimal $expected, ?BigDecimal $posted, bool $matches, bool $negative): array
    {
        if ($negative) {
            $expected = $expected->negated();
            $posted = $posted?->negated();
        }
        return ['expected_ves' => (string) $expected, 'posted_ves' => $posted === null ? null : (string) $posted, 'matches' => $matches];
    }
}
