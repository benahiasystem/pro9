<?php

namespace Tests\Unit;

use App\Models\Tenant\PurchaseSettlementItem;
use App\Support\Venezuela\Localization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// ########## INICIO CAMBIO AFECTACIÓN IVA
class VenezuelaIvaContractTest extends TestCase
{
    /** @test */
    public function it_exposes_one_venezuelan_iva_source_of_truth(): void
    {
        self::assertSame(0.16, Localization::taxRate());
        self::assertSame(16.0, Localization::taxPercentage());
        self::assertSame(1.16, Localization::taxMultiplier());
        self::assertSame(['10', '20'], Localization::selectableAffectationIds());
    }

    /** @test */
    public function it_calculates_taxed_and_exempt_totals_without_renaming_internal_contracts(): void
    {
        $base = 100.0;
        $tax = round($base * Localization::taxRate(), 2);

        self::assertSame(16.0, $tax);
        self::assertSame(116.0, $base + $tax);
        self::assertSame(100.0, $base + 0.0);

        $model = (string) file_get_contents(app_path('Models/Tenant/Catalogs/AffectationIgvType.php'));
        self::assertStringContainsString('affectation_igv_type_id', $this->activeSourceContract());
        self::assertStringContainsString('selectableAffectationIds()', $model);
    }

    /** @test */
    public function it_seeds_only_current_tax_affectations(): void
    {
        $seed = require database_path('seeders/data/tenant_initial_data.php');
        $affectations = $seed['tables']['cat_affectation_igv_types']['rows'];
        self::assertSame(['10', '20', 'EXP'], array_column($affectations, 'id'));
        self::assertSame(['Gravado', 'Exento', 'Exportación — IVA 0 %'], array_column($affectations, 'description'));
        foreach ($seed['tables']['items']['rows'] as $item) {
            self::assertContains($item['sale_affectation_igv_type_id'], ['10', '20']);
            self::assertContains($item['purchase_affectation_igv_type_id'], ['10', '20']);
        }
    }

    /** @test */
    public function visible_item_contracts_use_iva_and_keep_igv_bindings(): void
    {
        foreach ([
            'modules/Item/Resources/assets/js/views/items/item-detail.vue',
            'resources/js/views/tenant/items/form.vue',
            'resources/js/views/tenant/items/index.vue',
            'modules/Digemid/Resources/assets/js/view/index.vue',
        ] as $path) {
            $source = (string) file_get_contents(base_path($path));
            self::assertMatchesRegularExpression('/(?:Incluye|Tiene) IVA/', $source, $path);
            self::assertDoesNotMatchRegularExpression('/(?:Incluye|Tiene) Igv/i', $source, $path);
            self::assertStringContainsString('igv', strtolower($source), $path);
        }
    }

    /** @test */
    public function store_and_frontend_defaults_use_the_venezuelan_rate(): void
    {
        $store = (string) file_get_contents(base_path('modules/Store/Http/Controllers/StoreController.php'));
        $mixin = (string) file_get_contents(resource_path('js/mixins/functions.js'));

        self::assertStringContainsString('Localization::taxRate()', $store);
        self::assertStringContainsString('percentage_igv: 0.16', $mixin);
        self::assertStringNotContainsString('return 0.18', $store);
    }

    /** @test */
    public function current_operation_structure_prepares_and_persists_sixteen_percent_iva(): void
    {
        // Numeric behavior is exercised by FiscalLineCalculationTest and fiscal-row.test.cjs.

        $quotation = (string) file_get_contents(app_path('Http/Controllers/Tenant/QuotationController.php'));
        self::assertStringContainsString('CommercialCalculation::defer', $quotation);

        foreach ([
            'app/Models/Tenant/DocumentItem.php',
            'app/Models/Tenant/SaleNoteItem.php',
            'app/Models/Tenant/PurchaseItem.php',
            'app/Models/Tenant/QuotationItem.php',
            'app/Models/Tenant/PurchaseSettlementItem.php',
            'app/Models/Tenant/TechnicalServiceItem.php',
            'modules/Order/Models/OrderNoteItem.php',
            'modules/Purchase/Models/FixedAssetPurchaseItem.php',
            'modules/Purchase/Models/PurchaseOrderItem.php',
            'modules/Sale/Models/ContractItem.php',
            'modules/Sale/Models/SaleOpportunityItem.php',
            'modules/Suscription/Models/Tenant/ItemRelSuscriptionPlan.php',
            'modules/FullSuscription/Models/Tenant/ItemRelSuscriptionPlan.php',
        ] as $path) {
            $model = (string) file_get_contents(base_path($path));
            self::assertStringContainsString("'percentage_igv'", $model, $path);
            self::assertStringContainsString("'total_igv'", $model, $path);
        }
    }

    /** @test */
    public function an_operation_detail_really_saves_the_sixteen_percent_rate_and_amount(): void
    {
        config(['database.connections.tenant' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        DB::purge('tenant');
        Schema::connection('tenant')->create('iva_contract_items', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('affectation_igv_type_id', 2);
            $table->decimal('total_base_igv', 12, 2);
            $table->decimal('percentage_igv', 12, 2);
            $table->decimal('total_igv', 12, 2);
            $table->decimal('total_taxes', 12, 2);
        });

        $base = 100.0;
        $iva = round($base * Localization::taxRate(), 2);

        $detail = new PurchaseSettlementItem();
        $detail->setTable('iva_contract_items');
        $detail->fill([
            'affectation_igv_type_id' => '10',
            'total_base_igv' => $base,
            'percentage_igv' => Localization::taxPercentage(),
            'total_igv' => $iva,
            'total_taxes' => $iva,
        ]);
        Model::withoutEvents(function () use ($detail): void {
            $detail->save();
        });

        $stored = DB::connection('tenant')->table('iva_contract_items')->first();
        self::assertEquals(16.0, (float) $stored->percentage_igv);
        self::assertEquals(16.0, (float) $stored->total_igv);
        self::assertEquals(16.0, (float) $stored->total_taxes);

        DB::disconnect('tenant');
    }

    /** @test */
    public function corrected_creation_flows_do_not_keep_the_obsolete_eighteen_percent_rate(): void
    {
        foreach ([
            'app/Http/Controllers/Tenant/QuotationController.php',
            'app/Imports/DocumentImportExcelFormat.php',
            'app/Imports/DocumentsImport.php',
            'app/Imports/DocumentsImportTwoFormat.php',
            'modules/Order/Imports/MiTiendaPeImport.php',
            'modules/Ecommerce/Http/Resources/ItemBarCollection.php',
            'modules/Ecommerce/Resources/assets/js/frontend/cart-app.js',
            'modules/Ecommerce/Resources/views/cart/detail2.blade.php',
            'resources/js/views/tenant/documents/invoiceupdate.vue',
            'resources/js/views/tenant/pos/partials/form.vue',
            'resources/js/views/tenant/quotations/form.vue',
            'resources/js/views/tenant/quotations/form_edit.vue',
            'resources/js/views/tenant/quotations/partials/define_prices.vue',
        ] as $path) {
            $source = (string) file_get_contents(base_path($path));
            self::assertDoesNotMatchRegularExpression('/(?<![\d.])(?:0\.18|1\.18)(?![\d.])/', $source, $path);
            self::assertDoesNotMatchRegularExpression('/(?:percentage_igv|porcentaje_igv)[^\n]{0,40}(?:\?\?|\?:|=|:)\s*[\'\"]?18\b/', $source, $path);
        }
    }

    /** @test */
    public function blade_markers_do_not_break_raw_php_blocks(): void
    {
        foreach ([
            'modules/Report/Resources/views/documents/report_pdf.blade.php',
            'modules/Report/Resources/views/documents/report_excel.blade.php',
        ] as $path) {
            $source = (string) file_get_contents(base_path($path));

            preg_match_all('/(?:@php|<\?php)(.*?)(?:@endphp|\?>)/s', $source, $phpBlocks);

            foreach ($phpBlocks[1] as $phpBlock) {
                self::assertStringNotContainsString('{{--', $phpBlock, $path);
            }
        }
    }

    /** @test */
    public function retired_ubl_templates_are_not_available_for_emission(): void
    {
        foreach ([
            'invoice.blade.php',
            'credit.blade.php',
            'debit.blade.php',
            'summary.blade.php',
            'purchase_settlement.blade.php',
        ] as $template) {
            self::assertFileDoesNotExist(app_path("CoreFacturalo/Templates/xml/{$template}"));
        }
    }

    /** @test */
    public function pos_totals_do_not_contain_the_obsolete_commented_summary(): void
    {
        $source = (string) file_get_contents(
            resource_path('js/views/tenant/pos/index.vue')
        );

        self::assertSame(1, substr_count($source, '<span>IVA</span>'));
        self::assertStringNotContainsString('<div class="col-12 text-right px-0" v-if="form.total_igv > 0">', $source);
        self::assertStringNotContainsString('</div> -->', $source);
    }

    /** @test */
    public function garage_pos_displays_the_configured_iva_rate_and_uses_the_invoice_snapshot(): void
    {
        $garage = (string) file_get_contents(resource_path('js/views/tenant/pos/garage.vue'));
        $payment = (string) file_get_contents(resource_path('js/views/tenant/pos/partials/fast_payment_garage.vue'));

        self::assertStringContainsString(':percentage-igv="percentage_igv"', $garage);
        self::assertSame(1, substr_count($payment, 'IVA ({{ ivaPercentageLabel }}%)'));
        self::assertStringContainsString("checkoutSummaryAmount('total_igv')", $payment);
        $summary = (string) file_get_contents(resource_path('js/mixins/payment-settlement-summary.js'));
        self::assertStringContainsString('const value = this.checkoutValue(this.form, field)', $summary);
        self::assertStringContainsString("this.displayUnitPrice(this.form.document_type_id === '01' ? value.fraction() : value)", $summary);
        self::assertStringNotContainsString('Number(form.total_igv).toFixed(2)', $payment);
        self::assertStringNotContainsString('total_plastic_bag_taxes', $payment);
        self::assertStringContainsString('exactAmount(rate).times(100).decimal()', $payment);
        self::assertStringNotContainsString('IVA (18%)', $payment);
    }

    /** @test */
    public function iva_change_markers_are_balanced(): void
    {
        $files=[];
        if (getenv('SAB_POSTGRES_TESTS')==='1') {
            $files=\Tests\Support\PostgresTestEnvironment::source()['files'];
        } else {
            // Static standalone check: never depends on Git status or a database.
            foreach (['app','modules','resources','database','config'] as $directory) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($directory),\FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file->isFile()) $files[substr($file->getPathname(),strlen(base_path())+1)]=hash_file('sha256',$file->getPathname());
                }
            }
        }
        $checked=0;$marked=0;
        foreach ($files as $file=>$hash) {
            if (!preg_match('~^(?:app|modules|resources|database|config)/.*\.(?:php|js|vue|scss)$~D',$file)) continue;
            if ($hash===null) {self::assertFileDoesNotExist(base_path($file));continue;}
            self::assertFileExists(base_path($file));
            self::assertSame($hash,hash_file('sha256',base_path($file)),$file);
            $source=file_get_contents(base_path($file));++$checked;
            if (str_contains($source,'########## INICIO CAMBIO IGV A IVA') || str_contains($source,'########## INICIO CAMBIO AFECTACIÓN IVA')) ++$marked;
            foreach ([['########## INICIO CAMBIO IGV A IVA','######### FIN CAMBIO IGV A IVA'],
                ['########## INICIO CAMBIO AFECTACIÓN IVA','######### FIN CAMBIO AFECTACIÓN IVA']] as [$start,$end]) {
                self::assertSame(substr_count($source,$start),substr_count($source,$end),$file);
            }
        }
        self::assertGreaterThan(0,$checked,'No se permite omitir el inventario de fuentes.');
        self::assertGreaterThan(0,$marked,'El inventario debe incluir las unidades fiscales.');
        fwrite(STDERR,json_encode(['iva_source_files_checked'=>$checked,'iva_marked_files'=>$marked]).PHP_EOL);
    }

    private function activeSourceContract(): string
    {
        return implode("\n", [
            (string) file_get_contents(app_path('Models/Tenant/Item.php')),
            (string) file_get_contents(resource_path('js/views/tenant/items/form.vue')),
        ]);
    }
}
// ######### FIN CAMBIO AFECTACIÓN IVA
