<?php

// ########### INICIO CAMBIO VALIDACIÓN PREVIA IMPORTACIÓN ITEMS
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ItemImportPipelineSourceContractTest extends TestCase
{
    /** @test */
    public function validation_is_executed_before_the_existing_items_importer(): void
    {
        $source = file_get_contents(__DIR__ . '/../../app/Http/Controllers/Tenant/ItemController.php');
        $validationPosition = strpos($source, '$workbookValidator->validate');
        $importPosition = strpos($source, 'new ItemsImport()', $validationPosition);

        self::assertNotFalse($validationPosition);
        self::assertNotFalse($importPosition);
        self::assertLessThan($importPosition, $validationPosition);
        self::assertStringContainsString('if (!$validation->passes())', $source);
        self::assertStringContainsString("DB::connection('tenant')->transaction", $source);
        self::assertStringContainsString("['token' => \$token], false", $source);
        self::assertStringContainsString("exists:tenant.warehouses,id", $source);
        self::assertStringContainsString("required|file|mimes:xlsx|max:10240", $source);
    }

    /** @test */
    public function the_frontend_requests_and_downloads_the_error_workbook_automatically(): void
    {
        $source = file_get_contents(__DIR__ . '/../../resources/js/views/tenant/items/import.vue');

        self::assertStringContainsString("this.\$http.get(url, {responseType: 'blob'})", $source);
        self::assertStringContainsString('window.URL.createObjectURL(blob)', $source);
        self::assertStringContainsString('link.download = filename', $source);
        self::assertStringContainsString('link.click()', $source);
        self::assertStringContainsString('finally {', $source);
        self::assertStringContainsString('this.loading_submit = false', $source);
    }

    /** @test */
    public function the_download_route_requires_a_uuid(): void
    {
        $routes = file_get_contents(__DIR__ . '/../../routes/web.php');
        self::assertStringContainsString("items/import/validation/{token}", $routes);
        self::assertStringContainsString("->whereUuid('token')", $routes);
    }

    /** @test */
    public function the_production_bundle_exposes_the_validated_flow(): void
    {
        $build = getenv('SAB_TEST_BUILD_DIR') ?: __DIR__ . '/../../public/build';
        $manifestPath = $build . '/manifest.json';
        if (!is_file($manifestPath)) {
            self::markTestSkipped('No production build is present. Run this verification after the user compiles the frontend.');
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        self::assertIsArray($manifest);
        self::assertArrayHasKey('resources/js/app.js', $manifest);

        $entry = 'resources/js/app.js';
        $items = 'resources/js/views/tenant/items/index.vue';
        $pending = [$entry];
        if (isset($manifest[$items])) {
            self::assertContains($items, $manifest[$entry]['dynamicImports'] ?? []);
            $pending[] = $items;
        }
        $assets = [];
        while ($pending) {
            $key = array_pop($pending);
            if (isset($assets[$key])) {
                continue;
            }
            self::assertArrayHasKey($key, $manifest);
            $chunk = $manifest[$key];
            $path = $build . '/' . $chunk['file'];
            self::assertFileExists($path);
            $assets[$key] = file_get_contents($path);
            array_push($pending, ...($chunk['imports'] ?? []));
        }
        $asset = implode("\n", $assets);
        self::assertStringContainsString('VALIDACION_ITEMS.xlsx', $asset);
        self::assertStringContainsString('validation_failed', $asset);
        self::assertStringContainsString('responseType:"blob"', $asset);
    }
}
// ########### FIN CAMBIO VALIDACIÓN PREVIA IMPORTACIÓN ITEMS
