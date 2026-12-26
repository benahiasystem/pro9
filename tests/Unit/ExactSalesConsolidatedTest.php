<?php

namespace Tests\Unit;

use App\Support\Exact\Decimal;
use App\Support\Exact\SalesConsolidated;
use App\Support\Exact\ReportDataset;
use App\Support\Exact\SalesReportProjection;
use PHPUnit\Framework\TestCase;

// ######## INICIO CALCULOS EXACTOS SAB ########
class ExactSalesConsolidatedTest extends TestCase
{
    private function row(array $changes=[]): array
    {
        return array_replace(['id'=>1, 'item_id'=>5, 'source_type'=>'document', 'document_type_id'=>'01',
            'currency_type_id'=>'VES', 'exchange_rate_sale'=>'1.00000000', 'quantity'=>'1', 'total'=>'500',
            'item'=>['unit_type_id'=>'UND', 'description'=>'Precio original', 'unit_price'=>'999', 'internal_id'=>'A']], $changes);
    }

    public function test_group_sums_actual_lines_and_never_the_first_catalog_price(): void
    {
        $rows = [SalesConsolidated::line($this->row()), SalesConsolidated::line($this->row(['id'=>2, 'quantity'=>'2', 'total'=>'1400']))];
        $group = SalesConsolidated::group($rows)[0];
        self::assertSame('3', $group['quantity']);
        self::assertSame('1900', $group['total_sale']);
        self::assertSame('1900', SalesConsolidated::summary([$group])['total_sale']);
        self::assertSame('1900', SalesConsolidated::summary($rows)['total_sale']);
    }

    public function test_fractions_survive_grouping_historical_conversion_and_credit_notes(): void
    {
        $usd = $this->row(['currency_type_id'=>'USD', 'exchange_rate_sale'=>'3.00000000', 'quantity'=>'0.333333333333', 'total'=>'0.333333333333',
            'calculation_snapshot'=>Decimal::snapshot(['quantity'=>'1/3', 'total'=>'1/3'])]);
        $rows = [SalesConsolidated::line($usd), SalesConsolidated::line(array_replace($usd, ['id'=>2])),
            SalesConsolidated::line($this->row(['id'=>3, 'document_type_id'=>'07', 'total'=>'0.5', 'quantity'=>'0.5']))];
        $summary = SalesConsolidated::summary($rows);
        $groups = SalesConsolidated::group($rows);
        self::assertSame('3/2', (string)Decimal::readRequired($summary, 'total_sale'));
        self::assertSame('1/6', (string)Decimal::readRequired($groups[0], 'quantity'));
        self::assertSame('2/3', (string)Decimal::readRequired($groups[0], 'total_usd'));
        self::assertSame($summary, SalesConsolidated::summary($groups));
    }

    public function test_unit_groups_and_union_identity_do_not_collide(): void
    {
        $first = SalesConsolidated::line($this->row());
        $other = SalesConsolidated::line($this->row(['source_type'=>'sale_note', 'item'=>['unit_type_id'=>'KG', 'description'=>'Otra unidad']]));
        self::assertNotSame($first['report_key'], $other['report_key']);
        self::assertCount(2, SalesConsolidated::group([$first, $other]));
    }

    public function test_sales_metrics_keep_document_adjustments_returns_and_historical_rates_exact(): void
    {
        $components = array_map([Decimal::class, 'of'], [
            'line_total'=>'110.2', 'header_discount'=>'5', 'header_charge'=>'2',
            'header_iva_adjustment'=>'-0.8', 'header_other_taxes'=>'3', 'header_prepayment'=>'2', 'report_total'=>'107.4',
        ]);
        $sale = SalesConsolidated::line($this->row(['currency_type_id'=>'USD', 'exchange_rate_sale'=>'3',
            'quantity'=>'4', 'total'=>'110.2', 'total_value'=>'95', 'total_igv'=>'15.2',
            'total_discount'=>'10', 'total_charge'=>'5']), $components);
        $credit = SalesConsolidated::line($this->row(['document_type_id'=>'07', 'note_credit_type_id'=>'07',
            'quantity'=>'1', 'total'=>'23.2', 'total_value'=>'20', 'total_igv'=>'3.2', 'total_discount'=>'0', 'total_charge'=>'0']));
        $other = SalesConsolidated::line($this->row(['item_id'=>6, 'total'=>'100']));
        $groups = SalesConsolidated::groupedDataset([$sale, $credit, $other]);
        $row = $groups->paginate(1,1)->items()[0];
        foreach (['sold_quantity'=>'4','returned_quantity'=>'1','quantity'=>'3','gross_sale'=>'280',
            'discount'=>'45','charge'=>'21','net_sale'=>'256','iva'=>'40','other_adjustments'=>'3','total_sale'=>'299',
            'average_price'=>'256/3','sales_share'=>'29900/399'] as $field=>$expected) {
            self::assertTrue(Decimal::readRequired($row, $field)->isEqualTo(Decimal::of($expected)), $field);
        }
        self::assertSame(2, SalesConsolidated::summary($groups)['product_count']);
    }

    public function test_zero_denominators_and_zero_physical_return_do_not_invent_quantities_or_ratios(): void
    {
        $credit = SalesConsolidated::line($this->row(['document_type_id'=>'07','note_credit_type_id'=>'01',
            'calculation_snapshot'=>Decimal::snapshot(['inventory_quantity'=>'0'])]));
        self::assertSame('0', $credit['returned_quantity']);
        $debit = SalesConsolidated::line($this->row(['document_type_id'=>'08']));
        $row = SalesConsolidated::groupedDataset([$credit, $debit])->paginate(1,1)->items()[0];
        self::assertSame('0', $row['quantity']);
        self::assertSame('0', $row['total_sale']);
        self::assertNull($row['average_price']);
        self::assertNull($row['sales_share']);
    }

    public function test_visible_cents_reconcile_without_changing_exact_sales_or_credit_notes(): void
    {
        foreach (['01','07'] as $type) {
            $rows = [];
            foreach (['0.006', '0.004'] as $id=>$base) {
                $rows[] = SalesConsolidated::line($this->row(['id'=>$id, 'document_type_id'=>$type,
                    'total_value'=>$base, 'total_igv'=>$base, 'total_discount'=>'0', 'total_charge'=>'0',
                    'total'=>Decimal::represent(Decimal::of($base)->multipliedBy(2))]));
            }
            [$projected, $summary] = SalesReportProjection::prepare(new ReportDataset($rows));
            self::assertEmpty($summary['rounding'] ?? []);
            $display = [];
            foreach ($projected as $i=>$row) {
                self::assertSame($rows[$i]['calculation_snapshot'], $row['calculation_snapshot']);
                $d = $row['display'];
                self::assertSame($d['gross_sale'], $d['net_sale']);
                self::assertSame($type === '07' ? '-0.01' : '0.01', $d['total_sale']);
                self::assertTrue(Decimal::of($d['net_sale'])->plus($d['iva'])->isEqualTo($d['total_sale']));
                $display[] = $d;
            }
            foreach (SalesConsolidated::MONEY as $field) {
                self::assertSame(Decimal::represent(Decimal::readRequired($summary, $field), 2, true),
                    Decimal::represent(Decimal::sum(array_column($display, $field)), 2, true));
            }
        }
    }

    public function test_incompatible_rounded_totals_disclose_the_cent_without_creating_tax_or_charges(): void
    {
        $line = SalesConsolidated::line($this->row(['total_value'=>'0.004','total_igv'=>'0.004',
            'total_discount'=>'0','total_charge'=>'0','total'=>'0.008']));
        [$rows, $summary] = SalesReportProjection::prepare(new ReportDataset([$line]));
        $display = $rows->paginate(1, 1)->items()[0]['display'];
        self::assertSame('0.00', $display['iva']);
        self::assertSame('0.00', $display['other_adjustments']);
        self::assertSame('0.01', $display['total_sale']);
        self::assertTrue($summary['rounding']['rounding_total_sale']);
        self::assertSame('0.01', $summary['display']['rounding_total_sale']);
        self::assertSame('0.01', $display['rounding_total_sale']);
    }

    /** @dataProvider invalidRows */
    public function test_missing_operands_or_historical_rate_fail(array $changes): void
    {
        $this->expectException(\UnexpectedValueException::class);
        SalesConsolidated::line($this->row($changes));
    }

    public static function invalidRows(): array
    {
        return [[['total'=>null]], [['currency_type_id'=>'USD', 'exchange_rate_sale'=>null]],
            [['currency_type_id'=>'USD', 'exchange_rate_sale'=>'0']], [['currency_type_id'=>'PEN']]];
    }
}
// ######## FIN CALCULOS EXACTOS SAB ########
