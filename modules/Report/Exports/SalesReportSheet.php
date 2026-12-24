<?php

namespace Modules\Report\Exports;

use App\Support\Exact\Decimal;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Format the reading sheet only. The separate fraction sheet stays lossless. */
final class SalesReportSheet
{
    private const MONEY = '#,##0.00;[Red]-#,##0.00;0.00';
    private const WIDTHS = [
        '#'=>6, 'Documento'=>21, 'Código interno'=>28, 'Producto'=>36, 'Unidad'=>11,
        'Categoría'=>22, 'Marca'=>18, 'Fecha'=>15, 'Tipo'=>20, 'Cliente'=>36, 'Vendedor'=>26,
        'Vendida'=>14, 'Devuelta'=>14, 'Cantidad neta'=>18, 'Participación (%)'=>18,
    ];

    public static function format(Worksheet $sheet, int $count): void
    {
        if (!$count) return;
        $head = 1;
        $bottom = $sheet->getHighestDataRow();
        while ($head <= $bottom && $sheet->getCell("A$head")->getValue() !== '#') ++$head;
        if ($head > $bottom) throw new \LogicException('Falta la cabecera del reporte de ventas.');
        $last = $sheet->getHighestDataColumn($head);
        $end = $head + $count + 1;
        $sheet->setShowGridlines(false);
        $sheet->freezePane('B'.($head + 1));
        $sheet->getDefaultRowDimension()->setRowHeight(20);
        $sheet->getStyle("A1:$last$bottom")->getAlignment()->setVertical('center');
        for ($i = 1; $i <= Coordinate::columnIndexFromString($last); ++$i) {
            $col = Coordinate::stringFromColumnIndex($i);
            $label = $sheet->getCell($col.$head)->getValue();
            $width = self::WIDTHS[$label] ?? 21;
            $range = $col.($head + 1).':'.$col.$end;
            $quantity = in_array($label, ['Vendida', 'Devuelta', 'Cantidad neta'], true);
            $percent = $label === 'Participación (%)';
            if ($quantity || $percent || !isset(self::WIDTHS[$label])) {
                $sheet->getStyle($range)->getNumberFormat()->setFormatCode($percent ? '0.00%' : ($quantity ? 'General' : self::MONEY));
                for ($n = $head + 1; $n <= $end; ++$n) {
                    $length = self::number($sheet, $col.$n, $percent);
                    $width = max($width, $length + 6);
                }
            } elseif ($label === '#') {
                $sheet->getStyle($range)->getAlignment()->setHorizontal('center');
            } else {
                $sheet->getStyle($range)->getAlignment()->setWrapText(true);
            }
            $sheet->getColumnDimension($col)->setAutoSize(false)->setWidth($width);
        }

        // Keep long labels out of the narrow sequence column.
        for ($n = 1; $n < $head; ++$n) {
            $labels = array_filter($sheet->rangeToArray("A$n:$last$n", null, false, false)[0], static fn($value)=>$value !== null && $value !== '');
            $labels = array_map(static fn($text)=>preg_replace('/^([^:]+):\s*/u', '$1: ', $text), $labels);
            if (!$labels) continue;
            $sheet->mergeCells("A$n:$last$n");
            $sheet->setCellValueExplicit("A$n", implode('      ·      ', $labels), DataType::TYPE_STRING);
            $sheet->getStyle("A$n")->getAlignment()->setWrapText(true);
            $sheet->getRowDimension($n)->setRowHeight($n === 1 ? 30 : 26);
        }
        if ($head > 1) {
            self::band($sheet, "A1:{$last}1", '163B59', 'FFFFFF');
            $sheet->getStyle('A1')->getFont()->setSize(15);
        }
        self::band($sheet, "A$head:$last$head", '11648A', 'FFFFFF');
        $sheet->getStyle("A$head:$last$head")->getAlignment()->setWrapText(true)->setHorizontal('center');
        $sheet->getRowDimension($head)->setRowHeight(32);
        self::band($sheet, "A$end:$last$end", 'D7EBF6', '123753');
        $sheet->getRowDimension($end)->setRowHeight(26);
        for ($n = $head + 1; $n < $end; ++$n) {
            $sheet->getRowDimension($n)->setRowHeight(-1);
            if (($n - $head) % 2 === 0) {
                $sheet->getStyle("A$n:$last$n")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F0F6FA');
            }
        }
        for ($n = $end + 1; $n <= $bottom; ++$n) {
            $label = $sheet->getCell("A$n")->getValue();
            if (!$label) continue;
            if ($sheet->getCell("B$n")->getValue() !== null) {
                $component = $sheet->getCell("B$n")->getValue();
                $sheet->mergeCells("A$n:C$n");
                $sheet->mergeCells("D$n:E$n");
                $sheet->setCellValueExplicit("D$n", $component, DataType::TYPE_STRING);
                self::number($sheet, "D$n");
                $sheet->getStyle("D$n")->getNumberFormat()->setFormatCode(self::MONEY);
            } else {
                if (isset($sheet->getMergeCells()["A$n:B$n"])) $sheet->unmergeCells("A$n:B$n");
                $sheet->mergeCells("A$n:$last$n");
                if (str_starts_with($label, 'Composición')) self::band($sheet, "A$n:$last$n", 'D7EBF6', '123753');
            }
        }
    }

    private static function band(Worksheet $sheet, string $range, string $fill, string $text): void
    {
        $style = $sheet->getStyle($range);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($fill);
        $style->getFont()->setBold(true)->getColor()->setRGB($text);
    }

    private static function number(Worksheet $sheet, string $address, bool $percent = false): int
    {
        $cell = $sheet->getCell($address);
        $value = trim((string)$cell->getValue());
        if (!preg_match('/^-?\d+(?:\.\d+)?$/D', $value)) return 0;
        // Excel retains only 15 significant digits. Do not silently discard cents on large amounts.
        $digits = ltrim(str_replace(['-', '.'], '', $value), '0');
        if (strlen($digits) <= 15) {
            $number = $percent ? Decimal::represent(Decimal::of($value)->dividedBy(100)) : $value;
            $cell->setValueExplicit($number, DataType::TYPE_NUMERIC);
        }
        return strlen($value);
    }
}
