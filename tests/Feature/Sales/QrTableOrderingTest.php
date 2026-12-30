<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\User\Models\User;
use Tests\TestCase;

class QrTableOrderingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();
        Cache::flush();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        Cache::flush();
        parent::tearDown();
    }

    public function test_staff_generates_rotates_and_toggles_table_qr_with_merchant_isolation(): void
    {
        $ownerA = User::query()->findOrFail(10);

        $qrRes = $this->actingAs($ownerA, 'merchant')
            ->getJson('/api/sales/tables/1/qr')
            ->assertOk();

        $token1 = (string) $qrRes->json('data.qr_token');
        $this->assertSame(32, strlen($token1));
        $this->assertTrue((bool) $qrRes->json('data.qr_enabled'));

        // Regenerate invalidates old token
        $regenRes = $this->actingAs($ownerA, 'merchant')
            ->postJson('/api/sales/tables/1/qr/regenerate')
            ->assertOk();

        $token2 = (string) $regenRes->json('data.qr_token');
        $this->assertNotSame($token1, $token2);

        // Old token returns 404 publicly
        $this->getJson("/api/public/qr/{$token1}/menu")->assertNotFound();

        // Disable QR -> public menu returns 404
        $this->actingAs($ownerA, 'merchant')
            ->patchJson('/api/sales/tables/1/qr/toggle', ['qr_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.qr_enabled', false);

        $this->getJson("/api/public/qr/{$token2}/menu")->assertNotFound();

        // Merchant A cannot access Merchant B's table QR
        $this->actingAs($ownerA, 'merchant')
            ->getJson('/api/sales/tables/2/qr')
            ->assertNotFound();
    }

    public function test_public_guest_submits_order_blocks_sold_out_and_staff_rejects_or_tracks(): void
    {
        $ownerA = User::query()->findOrFail(10);
        $token = (string) $this->actingAs($ownerA, 'merchant')
            ->getJson('/api/sales/tables/1/qr')
            ->assertOk()
            ->json('data.qr_token');

        // Clear auth to simulate unauthenticated public guest
        $this->app['auth']->forgetGuards();

        // 1. Public menu succeeds without exposing cost
        $menuRes = $this->getJson("/api/public/qr/{$token}/menu")->assertOk();
        $menuRes->assertJsonPath('data.merchant.name', 'Kafe Nusantara')
            ->assertJsonPath('data.table.code', 'T-01')
            ->assertJsonPath('data.ordering_mode', 'pending_approval');

        $items = $menuRes->json('data.items');
        $this->assertNotEmpty($items);
        $this->assertArrayNotHasKey('cost', $items[0]);
        $this->assertArrayNotHasKey('avg_cost', $items[0]);

        // 2. Submitting a sold-out (Quick 86) item MUST be rejected 422
        DB::table('pos_sold_out_items')->insert([
            'merchant_id' => 1,
            'branch_id' => 1,
            'product_id' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson("/api/public/qr/{$token}/orders", [
            'guest_name' => 'Andi',
            'items' => [
                ['product_variant_unit_id' => 1000, 'quantity' => 2],
            ],
        ])->assertUnprocessable();

        // Remove sold-out flag and submit valid order
        DB::table('pos_sold_out_items')->where('product_id', 100)->delete();

        $orderRes = $this->postJson("/api/public/qr/{$token}/orders", [
            'guest_name' => 'Andi',
            'guest_phone' => '08123456789',
            'guest_count' => 2,
            'notes' => 'Less ice',
            'items' => [
                ['product_variant_unit_id' => 1000, 'quantity' => 2, 'notes' => 'Gula sedikit'],
            ],
        ])->assertCreated();

        $orderCode = (string) $orderRes->json('data.order_code');
        $this->assertStringStartsWith('QR-', $orderCode);
        $this->assertSame('pending', $orderRes->json('data.status'));
        $this->assertEquals(50000, $orderRes->json('data.estimated_total'));

        // 3. Guest can track order status
        $this->getJson("/api/public/qr/{$token}/orders/{$orderCode}")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.kitchen_status', 'waiting_approval');

        // 4. Staff lists pending QR orders and rejects with reason
        $listRes = $this->actingAs($ownerA, 'merchant')
            ->getJson('/api/sales/qr-orders?branch_id=1')
            ->assertOk()
            ->assertJsonPath('summary.pending_count', 1);

        $qrOrderId = (int) $listRes->json('data.0.id');

        $this->actingAs($ownerA, 'merchant')
            ->postJson("/api/sales/qr-orders/{$qrOrderId}/reject", [
                'reason' => 'Tamu sudah pindah meja',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Tamu sudah pindah meja');

        // Guest sees rejected status
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/qr/{$token}/orders/{$orderCode}")
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Tamu sudah pindah meja');
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('status')->default('active');
            $table->string('timezone')->default('Asia/Jakarta');
            $table->string('industry_code')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('merchant_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('module_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('current_period_end')->nullable();
            $table->timestamps();
        });

        Schema::create('plan_modules', function (Blueprint $table) {
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->string('active_session_id', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->unsignedBigInteger('primary_warehouse_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('tax_id')->nullable();
            $table->string('name');
            $table->string('image_url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('track_stock')->default(false);
            $table->boolean('is_bundle')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->string('barcode')->nullable();
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(true);
            $table->boolean('is_active')->default(true);
            $table->decimal('cost', 15, 2)->default(0);
            $table->decimal('default_price', 15, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branch_active_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->timestamps();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
            $table->boolean('is_primary')->default(true);
            $table->timestamps();
        });

        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->decimal('min_qty', 15, 4)->default(1);
            $table->decimal('price', 15, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('path');
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('product_variant_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('path');
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('taxes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->decimal('rate', 8, 4)->default(0);
            $table->string('type')->default('exclusive');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('avg_cost', 15, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('pos_sold_out_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_id');
            $table->timestamps();
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('dining_area_id')->nullable();
            $table->string('code', 30);
            $table->string('name', 80);
            $table->integer('capacity')->default(4);
            $table->string('shape', 20)->default('square');
            $table->string('status', 20)->default('available');
            $table->unsignedBigInteger('active_transaction_id')->nullable();
            $table->integer('guest_count')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->string('qr_token', 64)->nullable()->unique();
            $table->boolean('qr_enabled')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('transaction_number', 50);
            $table->string('status', 30)->default('held');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('qr_order_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('dining_table_id');
            $table->string('order_code', 32);
            $table->string('guest_name', 120)->nullable();
            $table->string('guest_phone', 30)->nullable();
            $table->unsignedSmallInteger('guest_count')->default(1);
            $table->string('status', 20)->default('pending');
            $table->json('items_payload');
            $table->decimal('estimated_total', 15, 2)->default(0);
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('sales_transaction_id')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        $now = Carbon::now('UTC');

        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Kafe Nusantara', 'slug' => 'kafe-nusantara', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'industry_code' => 'fnb', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Resto Lain', 'slug' => 'resto-lain', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'industry_code' => 'fnb', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('modules')->insert([
            ['id' => 1, 'code' => 'sales', 'name' => 'Sales', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'code' => 'table_management', 'name' => 'Table Management', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('merchant_modules')->insert([
            ['merchant_id' => 1, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['merchant_id' => 1, 'module_id' => 2, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['merchant_id' => 2, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['merchant_id' => 2, 'module_id' => 2, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('roles')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'owner', 'guard_name' => 'merchant'],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'owner', 'guard_name' => 'merchant'],
        ]);

        DB::table('users')->insert([
            ['id' => 10, 'merchant_id' => 1, 'name' => 'Owner A', 'email' => 'owner@kafe.test', 'password' => Hash::make('secret123'), 'is_active' => true],
            ['id' => 20, 'merchant_id' => 2, 'name' => 'Owner B', 'email' => 'owner@lain.test', 'password' => Hash::make('secret123'), 'is_active' => true],
        ]);

        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => User::class, 'model_id' => 10, 'merchant_id' => 1],
            ['role_id' => 2, 'model_type' => User::class, 'model_id' => 20, 'merchant_id' => 2],
        ]);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Outlet Pusat', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Outlet B', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Kemang', 'primary_warehouse_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Cabang B', 'primary_warehouse_id' => 2, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('categories')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cup', 'code' => 'CUP', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('products')->insert([
            ['id' => 100, 'merchant_id' => 1, 'category_id' => 1, 'name' => 'Es Kopi Susu', 'is_active' => true, 'can_be_sold' => true, 'track_stock' => false, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 500, 'merchant_id' => 1, 'product_id' => 100, 'name' => 'Regular', 'sku' => 'KOPI-REG', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('product_variant_units')->insert([
            ['id' => 1000, 'merchant_id' => 1, 'product_variant_id' => 500, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'is_active' => true, 'cost' => 10000, 'default_price' => 25000, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('branch_active_products')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 500, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('product_categories')->insert([
            ['product_id' => 100, 'category_id' => 1, 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('dining_tables')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'code' => 'T-01', 'name' => 'Meja 1', 'capacity' => 4, 'status' => 'available', 'is_active' => true, 'qr_enabled' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'branch_id' => 2, 'code' => 'B-01', 'name' => 'Meja B1', 'capacity' => 4, 'status' => 'available', 'is_active' => true, 'qr_enabled' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }
}
