<?php

namespace Tests\Feature\Core;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Services\GeneralSettingService;
use Modules\Merchant\Models\Merchant;
use Tests\TestCase;

class GeneralSettingPricingDefaultsTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();
        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        Schema::dropIfExists('merchants');
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->text('address')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('timezone')->default('Asia/Jakarta');
            $table->string('currency')->default('IDR');
            $table->string('locale')->default('id');
            $table->json('metadata')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Merchant A', 'email' => 'a@example.test', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Merchant B', 'email' => 'b@example.test', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
        MerchantContext::set($this->merchantA);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_returns_default_pricing_config_when_unset(): void
    {
        $service = app(GeneralSettingService::class);
        $general = $service->get();
        $pricing = $service->getPricingDefaults();

        $this->assertSame('markup', $general['default_pricing_method']);
        $this->assertSame(25.0, $general['default_pricing_percent']);
        $this->assertSame(500, $general['default_price_rounding_step']);

        $this->assertSame('markup', $pricing['default_pricing_method']);
        $this->assertSame(25.0, $pricing['default_pricing_percent']);
        $this->assertSame(500, $pricing['default_price_rounding_step']);
    }

    public function test_updates_and_isolates_pricing_defaults_per_merchant(): void
    {
        $service = app(GeneralSettingService::class);
        $updated = $service->update([
            'default_pricing_method' => 'margin',
            'default_pricing_percent' => 30,
            'default_price_rounding_step' => 1000,
        ]);

        $this->assertSame('margin', $updated['default_pricing_method']);
        $this->assertSame(30.0, $updated['default_pricing_percent']);
        $this->assertSame(1000, $updated['default_price_rounding_step']);

        // Merchant B harus tetap memiliki default independen
        MerchantContext::set($this->merchantB);
        $merchantBPricing = $service->getPricingDefaults();
        $this->assertSame('markup', $merchantBPricing['default_pricing_method']);
        $this->assertSame(25.0, $merchantBPricing['default_pricing_percent']);
        $this->assertSame(500, $merchantBPricing['default_price_rounding_step']);
    }

    public function test_rejects_margin_percent_100_or_higher(): void
    {
        $service = app(GeneralSettingService::class);

        $this->expectException(ValidationException::class);
        $service->update([
            'default_pricing_method' => 'margin',
            'default_pricing_percent' => 100,
        ]);
    }
}
