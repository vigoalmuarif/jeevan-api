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

class SalesReportTest extends TestCase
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

    public function test_summary_report_computes_accurate_metrics_timezone_and_merchant_isolation(): void
    {
        $owner = User::query()->findOrFail(10);

        // Date range in Asia/Jakarta (UTC+7): 2026-12-10 to 2026-12-11
        // Tx 101: 2026-12-10 04:00 UTC (11:00 WIB Dec 10) -> branch 1, completed, grand 110000, tax 10000, cogs 50000, order_disc 5000, item_disc 5000
        // Tx 102: 2026-12-10 17:30 UTC (00:30 WIB Dec 11!) -> branch 2, completed, grand 60000, tax 0, cogs 25000
        // Tx 103: voided -> ignored in gross_sales, counted in voided_count
        // Tx 201: merchant 2 -> MUST NOT leak
        // Return 301: 2026-12-11 03:00 UTC (10:00 WIB Dec 11) -> branch 1, refund 22000, tax 2000, cogs_reversed 10000
        $response = $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/summary?date_from=2026-12-10&date_to=2026-12-11');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.can_view_profit', true)
            ->assertJsonPath('data.summary.gross_sales', 170000)
            ->assertJsonPath('data.summary.discount_total', 10000)
            ->assertJsonPath('data.summary.returns_total', 22000)
            ->assertJsonPath('data.summary.net_sales', 148000)
            ->assertJsonPath('data.summary.tax_total', 10000)
            ->assertJsonPath('data.summary.net_sales_excl_tax', 140000)
            ->assertJsonPath('data.summary.total_cogs', 65000)
            ->assertJsonPath('data.summary.gross_profit', 75000)
            ->assertJsonPath('data.summary.transaction_count', 2)
            ->assertJsonPath('data.summary.voided_count', 1)
            ->assertJsonCount(2, 'data.series')
            ->assertJsonPath('data.series.0.period', '2026-12-10')
            ->assertJsonPath('data.series.0.tx_count', 1)
            ->assertJsonPath('data.series.1.period', '2026-12-11')
            ->assertJsonPath('data.series.1.tx_count', 1)
            ->assertJsonCount(2, 'data.branch_breakdown');
    }

    public function test_item_sales_report_supports_product_variant_category_and_masks_profit_for_non_report_staff(): void
    {
        $owner = User::query()->findOrFail(10);
        $cashierViewOnly = User::query()->findOrFail(11);

        // Owner sees COGS & Profit, with order_discount_allocated deducted from net_sales (DEC-13)
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/items?date_from=2026-12-10&date_to=2026-12-11&group_by=product')
            ->assertOk()
            ->assertJsonPath('data.can_view_profit', true)
            ->assertJsonPath('data.rows.0.label', 'Kopi Susu')
            ->assertJsonPath('data.rows.0.net_sales', 100000)
            ->assertJsonPath('data.rows.0.total_cogs', 50000)
            ->assertJsonPath('data.rows.0.gross_profit', 50000);

        // Group by category
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/items?date_from=2026-12-10&date_to=2026-12-11&group_by=category')
            ->assertOk()
            ->assertJsonPath('data.filters.group_by', 'category')
            ->assertJsonPath('data.rows.0.label', 'Minuman');

        // Cashier with sales.view (without sales.report) gets masked profit fields and scoped to branch 1 only
        $this->actingAs($cashierViewOnly, 'merchant')
            ->getJson('/api/sales/reports/items?date_from=2026-12-10&date_to=2026-12-11&group_by=product')
            ->assertOk()
            ->assertJsonPath('data.can_view_profit', false)
            ->assertJsonPath('data.summary.total_cogs', null)
            ->assertJsonPath('data.summary.gross_profit', null)
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.total_cogs', null)
            ->assertJsonPath('data.rows.0.gross_profit', null);

        // Cashier trying to access unassigned branch 2 -> 403
        $this->actingAs($cashierViewOnly, 'merchant')
            ->getJson('/api/sales/reports/items?date_from=2026-12-10&date_to=2026-12-11&branch_id=2')
            ->assertStatus(403);
    }

    public function test_payments_and_taxes_reports_return_accurate_reconciliation(): void
    {
        $owner = User::query()->findOrFail(10);

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/payments?date_from=2026-12-10&date_to=2026-12-11')
            ->assertOk()
            ->assertJsonPath('data.summary.total_received', 170000)
            ->assertJsonPath('data.summary.total_mdr_fee', 770)
            ->assertJsonPath('data.summary.total_net_settlement', 169230)
            ->assertJsonCount(2, 'data.payment_methods')
            ->assertJsonCount(2, 'data.channels');

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/taxes?date_from=2026-12-10&date_to=2026-12-11')
            ->assertOk()
            ->assertJsonPath('data.summary.taxable_base', 100000)
            ->assertJsonPath('data.summary.non_taxable_sales', 60000)
            ->assertJsonPath('data.summary.tax_collected', 10000)
            ->assertJsonPath('data.summary.return_tax_reversed', 2000)
            ->assertJsonPath('data.summary.net_tax_payable', 8000)
            ->assertJsonPath('data.summary.service_charge_total', 5000);
    }

    public function test_exports_xlsx_and_pdf_for_all_four_reports(): void
    {
        $owner = User::query()->findOrFail(10);
        $endpoints = ['summary', 'items', 'payments', 'taxes'];

        foreach ($endpoints as $endpoint) {
            $xlsxRes = $this->actingAs($owner, 'merchant')
                ->get("/api/sales/reports/{$endpoint}/export?date_from=2026-12-10&date_to=2026-12-11&format=xlsx");

            $xlsxRes->assertOk();
            $this->assertStringContainsString('.xlsx', (string) $xlsxRes->headers->get('content-disposition'));

            $pdfRes = $this->actingAs($owner, 'merchant')
                ->get("/api/sales/reports/{$endpoint}/export?date_from=2026-12-10&date_to=2026-12-11&format=pdf");

            $pdfRes->assertOk();
            $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('content-type'));
            $this->assertStringStartsWith('%PDF-', (string) $pdfRes->getContent());
        }
    }

    public function test_enforces_validation_authentication_authorization_and_module_entitlement(): void
    {
        // 1. Unauthenticated -> 401
        $this->getJson('/api/sales/reports/summary')->assertStatus(401);

        // 2. Validation 422 (date_to < date_from & invalid format)
        $owner = User::query()->findOrFail(10);
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/summary?date_from=2026-12-15&date_to=2026-12-10')
            ->assertStatus(422);

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/summary/export?format=csv')
            ->assertStatus(422);

        // 3. Unauthorized user without sales.view / sales.report -> 403
        $unauthorized = User::query()->findOrFail(12);
        $this->actingAs($unauthorized, 'merchant')
            ->getJson('/api/sales/reports/summary')
            ->assertStatus(403);

        // 4. Module entitlement disabled -> 403 MODULE_NOT_ENTITLED
        DB::table('merchant_modules')
            ->where('merchant_id', 1)
            ->where('module_id', 1)
            ->update(['is_active' => false]);
        Cache::flush();

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/summary')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status', 30)->default('active');
            $table->string('timezone', 64)->default('Asia/Jakarta');
            $table->string('currency', 10)->default('IDR');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60)->unique();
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

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('plan_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id');
            $table->string('status', 30)->default('active');
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_all_branches')->default(false);
            $table->string('active_session_id', 120)->nullable();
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

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code', 30)->nullable();
            $table->string('name');
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('sku', 60)->nullable();
            $table->timestamps();
        });

        Schema::create('price_lists', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('transaction_number', 50);
            $table->string('status', 30)->default('completed');
            $table->string('order_type', 20)->default('dine_in');
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->string('sales_channel', 60)->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('service_charge_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->timestamp('sold_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('product_name', 180)->nullable();
            $table->string('sku', 60)->nullable();
            $table->decimal('quantity', 15, 4)->default(1);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('order_discount_allocated', 15, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('sales_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->string('payment_method', 30);
            $table->string('payment_method_name', 80)->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('mdr_rate', 5, 2)->default(0);
            $table->decimal('fee_amount', 15, 2)->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->string('status', 30)->default('completed');
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('total_refund', 15, 2)->default(0);
            $table->decimal('exchange_total', 15, 2)->default(0);
            $table->decimal('total_cogs_reversed', 15, 2)->default(0);
            $table->decimal('total_cogs_exchange', 15, 2)->default(0);
            $table->timestamp('returned_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    private function seedFixtures(): void
    {
        $now = Carbon::parse('2026-12-10 04:00:00', 'UTC');

        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Kopi Nusantara', 'slug' => 'kopi-nusantara', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'currency' => 'IDR', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Resto Lain', 'slug' => 'resto-lain', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'currency' => 'IDR', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('modules')->insert([
            ['id' => 1, 'code' => 'sales', 'name' => 'Sales', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('merchant_modules')->insert([
            ['merchant_id' => 1, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['merchant_id' => 2, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('roles')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'owner', 'guard_name' => 'merchant'],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'cashier', 'guard_name' => 'merchant'],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'no_sales_role', 'guard_name' => 'merchant'],
        ]);

        DB::table('permissions')->insert([
            ['id' => 1, 'name' => 'sales.view', 'guard_name' => 'merchant'],
            ['id' => 2, 'name' => 'sales.report', 'guard_name' => 'merchant'],
        ]);

        DB::table('role_has_permissions')->insert([
            ['permission_id' => 1, 'role_id' => 2], // cashier only has sales.view (NO sales.report)
        ]);

        DB::table('users')->insert([
            ['id' => 10, 'merchant_id' => 1, 'name' => 'Owner Cafe', 'email' => 'owner@kopi.test', 'password' => Hash::make('secret123'), 'is_active' => true, 'is_all_branches' => true],
            ['id' => 11, 'merchant_id' => 1, 'name' => 'Kasir Satu', 'email' => 'kasir@kopi.test', 'password' => Hash::make('secret123'), 'is_active' => true, 'is_all_branches' => false],
            ['id' => 12, 'merchant_id' => 1, 'name' => 'Staf Gudang', 'email' => 'gudang@kopi.test', 'password' => Hash::make('secret123'), 'is_active' => true, 'is_all_branches' => true],
        ]);

        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => User::class, 'model_id' => 10, 'merchant_id' => 1],
            ['role_id' => 2, 'model_type' => User::class, 'model_id' => 11, 'merchant_id' => 1],
            ['role_id' => 3, 'model_type' => User::class, 'model_id' => 12, 'merchant_id' => 1],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'CBG-01', 'name' => 'Cabang Pusat', 'is_main' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'code' => 'CBG-02', 'name' => 'Cabang Selatan', 'is_main' => false, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 2, 'code' => 'OTH-01', 'name' => 'Cabang Lain', 'is_main' => true, 'is_active' => true],
        ]);

        DB::table('user_branches')->insert([
            ['user_id' => 11, 'branch_id' => 1],
        ]);

        DB::table('categories')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Minuman'],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Makanan'],
        ]);

        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi Susu'],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Croissant'],
        ]);

        DB::table('product_categories')->insert([
            ['product_id' => 1, 'category_id' => 1, 'is_primary' => true],
            ['product_id' => 2, 'category_id' => 2, 'is_primary' => true],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'sku' => 'KOP-001'],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'sku' => 'CRO-001'],
        ]);

        DB::table('price_lists')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'GoFood'],
        ]);

        DB::table('sales_transactions')->insert([
            [
                'id' => 101,
                'merchant_id' => 1,
                'branch_id' => 1,
                'transaction_number' => 'POS-001',
                'status' => 'completed',
                'order_type' => 'dine_in',
                'price_list_id' => null,
                'sales_channel' => null,
                'subtotal' => 105000,
                'discount_amount' => 5000,
                'service_charge_amount' => 5000,
                'tax_amount' => 10000,
                'grand_total' => 110000,
                'total_cogs' => 50000,
                'sold_at' => '2026-12-10 04:00:00',
            ],
            [
                'id' => 102,
                'merchant_id' => 1,
                'branch_id' => 2,
                'transaction_number' => 'POS-002',
                'status' => 'completed',
                'order_type' => 'delivery',
                'price_list_id' => 1,
                'sales_channel' => 'GoFood',
                'subtotal' => 60000,
                'discount_amount' => 0,
                'service_charge_amount' => 0,
                'tax_amount' => 0,
                'grand_total' => 60000,
                'total_cogs' => 25000,
                'sold_at' => '2026-12-10 17:30:00', // 00:30 WIB on 2026-12-11
            ],
            [
                'id' => 103,
                'merchant_id' => 1,
                'branch_id' => 1,
                'transaction_number' => 'POS-003',
                'status' => 'voided',
                'order_type' => 'dine_in',
                'price_list_id' => null,
                'sales_channel' => null,
                'subtotal' => 50000,
                'discount_amount' => 0,
                'service_charge_amount' => 0,
                'tax_amount' => 0,
                'grand_total' => 50000,
                'total_cogs' => 20000,
                'sold_at' => '2026-12-10 05:00:00',
            ],
            [
                'id' => 201,
                'merchant_id' => 2,
                'branch_id' => 3,
                'transaction_number' => 'OTH-001',
                'status' => 'completed',
                'order_type' => 'dine_in',
                'price_list_id' => null,
                'sales_channel' => null,
                'subtotal' => 999000,
                'discount_amount' => 0,
                'service_charge_amount' => 0,
                'tax_amount' => 99000,
                'grand_total' => 999000,
                'total_cogs' => 300000,
                'sold_at' => '2026-12-10 06:00:00',
            ],
        ]);

        DB::table('sales_transaction_items')->insert([
            [
                'id' => 1,
                'merchant_id' => 1,
                'sales_transaction_id' => 101,
                'product_id' => 1,
                'product_variant_id' => 1,
                'product_name' => 'Kopi Susu',
                'sku' => 'KOP-001',
                'quantity' => 5,
                'unit_price' => 22000,
                'discount_amount' => 5000,
                'order_discount_allocated' => 5000,
                'tax_rate' => 10,
                'tax_amount' => 10000,
                'subtotal' => 105000,
                'total' => 110000,
                'total_cogs' => 50000,
            ],
            [
                'id' => 2,
                'merchant_id' => 1,
                'sales_transaction_id' => 102,
                'product_id' => 2,
                'product_variant_id' => 2,
                'product_name' => 'Croissant',
                'sku' => 'CRO-001',
                'quantity' => 2,
                'unit_price' => 30000,
                'discount_amount' => 0,
                'order_discount_allocated' => 0,
                'tax_rate' => 0,
                'tax_amount' => 0,
                'subtotal' => 60000,
                'total' => 60000,
                'total_cogs' => 25000,
            ],
        ]);

        DB::table('sales_payments')->insert([
            [
                'id' => 1,
                'merchant_id' => 1,
                'sales_transaction_id' => 101,
                'payment_method' => 'qris',
                'payment_method_name' => 'QRIS Static',
                'amount' => 110000,
                'mdr_rate' => 0.70,
                'fee_amount' => 770,
                'paid_at' => '2026-12-10 04:00:00',
            ],
            [
                'id' => 2,
                'merchant_id' => 1,
                'sales_transaction_id' => 102,
                'payment_method' => 'cash',
                'payment_method_name' => 'Tunai',
                'amount' => 60000,
                'mdr_rate' => 0,
                'fee_amount' => 0,
                'paid_at' => '2026-12-10 17:30:00',
            ],
        ]);

        DB::table('sales_returns')->insert([
            [
                'id' => 301,
                'merchant_id' => 1,
                'branch_id' => 1,
                'sales_transaction_id' => 101,
                'status' => 'completed',
                'tax_amount' => 2000,
                'total_refund' => 22000,
                'exchange_total' => 0,
                'total_cogs_reversed' => 10000,
                'total_cogs_exchange' => 0,
                'returned_at' => '2026-12-11 03:00:00',
            ],
        ]);
    }
}
