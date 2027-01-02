<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

// ######## INICIO CONTRATO ORDEN DE MIGRACIONES TENANT ########
class TenantMigrationOrderContractTest extends TestCase
{
    public function test_all_tables_precede_the_final_foreign_keys(): void
    {
        $root = dirname(__DIR__, 2) . '/database/migrations/tenant/';
        $files = glob($root . '*.php');
        sort($files, SORT_STRING);
        self::assertSame('2026_12_31_160000_add_establishment_to_ecommerce_pickup_branches.php', basename(array_pop($files)));
        self::assertSame('2026_12_30_150000_create_hka_local_simulations.php', basename(array_pop($files)));
        self::assertSame('2026_12_24_140000_add_sales_exchange_rates.php', basename(array_pop($files)));
        self::assertSame('2026_12_24_130000_create_sale_note_change_lines.php', basename(array_pop($files)));
        self::assertSame('2026_12_24_120000_add_cash_reconciliation.php', basename(array_pop($files)));
        self::assertSame('2026_12_04_120100_add_issuer_rif_to_sale_notes.php', basename(array_pop($files)));
        self::assertSame('2026_12_04_120000_add_benahiacontable_enabled_to_configurations.php', basename(array_pop($files)));
        self::assertSame('2026_11_19_120000_remove_legacy_nrus.php', basename(array_pop($files)));
        self::assertSame('2026_08_17_000999_add_tenant_foreign_keys.php', basename(array_pop($files)));
        foreach ($files as $file) {
            self::assertMatchesRegularExpression('/_create_.+_table\.php$/', $file);
            self::assertDoesNotMatchRegularExpression('/ADD CONSTRAINT[^;]*FOREIGN KEY/s', file_get_contents($file));
        }
        $quotations = file_get_contents($root . '2026_08_17_000276_create_quotations_table.php');
        self::assertStringContainsString('$table->string(\'source\', 20)->collation(\'sab_ci_ai\')->default(\'admin\')', $quotations);
        self::assertStringNotContainsString('number_year', $quotations);
    }
}
// ######## FIN CONTRATO ORDEN DE MIGRACIONES TENANT ########
