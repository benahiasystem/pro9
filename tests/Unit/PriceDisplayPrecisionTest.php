<?php

namespace Tests\Unit;

use App\Http\Controllers\Tenant\ConfigurationController;
use App\Models\Tenant\Configuration;
use App\Models\Tenant\User;
use App\Support\Exact\PriceDisplay;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PriceDisplayPrecisionTest extends TestCase
{
    public function test_visual_preferences_fall_back_and_survive_theme_changes(): void
    {
        $first = new Configuration(['decimal_quantity' => 4]);
        $second = new Configuration(['decimal_quantity' => 11]);

        self::assertSame(4, $first->priceDisplayDecimals());
        self::assertSame(2, $second->priceDisplayDecimals());

        $first->visual = ['price_display_decimals' => 10, 'bg' => 'dark'];
        $first->visual = ['bg' => 'light'];
        $second->visual = ['price_display_decimals' => '4.5'];

        self::assertSame(10, $first->priceDisplayDecimals());
        self::assertSame('light', $first->visual->bg);
        self::assertSame(4, $first->decimal_quantity);
        self::assertSame(2, $second->priceDisplayDecimals());
    }

    public function test_saving_the_visual_precision_keeps_the_legacy_precision_and_other_visual_settings(): void
    {
        DB::purge('tenant');
        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        config(['database.connections.tenant' => $sqlite, 'database.connections.price_test_other_tenant' => $sqlite]);
        $createConfigurations = function (Blueprint $table) {
            $table->id();
            $table->integer('decimal_quantity');
            $table->json('visual')->nullable();
            $table->timestamps();
        };
        $connection = DB::connection('tenant');
        $otherTenant = DB::connection('price_test_other_tenant');
        $connection->getSchemaBuilder()->create('configurations', $createConfigurations);
        $otherTenant->getSchemaBuilder()->create('configurations', $createConfigurations);

        $configuration = Configuration::create(['decimal_quantity' => 6, 'visual' => ['bg' => 'dark']]);
        $this->actingAs(new User(['type' => 'admin']));
        $controller = app(ConfigurationController::class);

        foreach ([2, 4, 10] as $precision) {
            $response = $controller->storePriceDisplayDecimals(Request::create('/', 'POST', ['price_display_decimals' => $precision]));
            self::assertSame($precision, $response['price_display_decimals']);
            self::assertSame($precision, PriceDisplay::precision());
            self::assertSame(6, $configuration->fresh()->decimal_quantity);
            self::assertSame('dark', $configuration->fresh()->visual->bg);
        }

        try {
            $controller->storePriceDisplayDecimals(Request::create('/', 'POST', ['price_display_decimals' => '4.5']));
            self::fail('La precisión fraccionaria debe rechazarse.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('price_display_decimals', $error->errors());
            self::assertSame(10, PriceDisplay::precision());
        }

        $firstTenantPdo = $connection->getPdo();
        try {
            $connection->setPdo($otherTenant->getPdo());
            Configuration::create(['decimal_quantity' => 2]);
            $controller->storePriceDisplayDecimals(Request::create('/', 'POST', ['price_display_decimals' => 4]));
            self::assertSame(4, PriceDisplay::precision());
        } finally {
            $connection->setPdo($firstTenantPdo);
        }

        self::assertSame(10, PriceDisplay::precision());
    }
}
