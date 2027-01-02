<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\User\Models\User;
use Tests\TestCase;

class ReportsPhase2Test extends TestCase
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

    public function test_sales_discount_and_shift_reports_return_accurate_data_and_exports(): void
    {
        $owner = User::query()->findOrFail(10);

        // 1. Discount & Promo Audit Report
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/discounts?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.summary.total_discount_amount', 35000)
            ->assertJsonPath('data.summary.manual_discount_amount', 15000)
            ->assertJsonPath('data.summary.promo_voucher_amount', 20000)
            ->assertJsonPath('data.summary.pin_authorized_count', 1)
            ->assertJsonCount(2, 'data.by_source')
            ->assertJsonCount(2, 'data.logs');

        // 2. Shift & Cashier Variance Report
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/shifts?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.summary.total_shifts', 2)
            ->assertJsonPath('data.summary.closed_shifts', 2)
            ->assertJsonPath('data.summary.short_shifts_count', 1)
            ->assertJsonPath('data.summary.over_shifts_count', 1)
            ->assertJsonPath('data.summary.total_short_amount', 5000)
            ->assertJsonPath('data.summary.total_over_amount', 2000)
            ->assertJsonPath('data.summary.total_variance', -3000)
            ->assertJsonCount(1, 'data.by_cashier');

        // 3. Excel & PDF exports
        foreach (['/api/sales/reports/discounts/export', '/api/sales/reports/shifts/export'] as $url) {
            $this->actingAs($owner, 'merchant')
                ->get("{$url}?date_from=2026-12-01&date_to=2026-12-31&format=xlsx")
                ->assertOk();

            $pdf = $this->actingAs($owner, 'merchant')
                ->get("{$url}?date_from=2026-12-01&date_to=2026-12-31&format=pdf")
                ->assertOk();
            $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());
        }
    }

    public function test_inventory_valuation_dead_stock_stock_loss_and_value_masking(): void
    {
        $owner = User::query()->findOrFail(10);
        $staffViewOnly = User::query()->findOrFail(11);

        // Owner sees full valuation, dead stock (variant 2 has no sales_out), and stock loss
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/inventory/reports/valuation?dead_stock_days=30&date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.can_view_value', true)
            ->assertJsonPath('data.summary.total_sku_count', 2)
            ->assertJsonPath('data.summary.total_valuation', 300000)
            ->assertJsonPath('data.summary.dead_stock_sku_count', 1)
            ->assertJsonPath('data.summary.dead_stock_value', 200000)
            ->assertJsonPath('data.summary.stock_loss_value', 25000)
            ->assertJsonCount(1, 'data.dead_stocks')
            ->assertJsonPath('data.dead_stocks.0.sku', 'DEAD-001');

        // Staff with inventory.view only (no inventory.report) gets masked valuation fields
        $this->actingAs($staffViewOnly, 'merchant')
            ->getJson('/api/inventory/reports/valuation?dead_stock_days=30&date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.can_view_value', false)
            ->assertJsonPath('data.summary.total_valuation', null)
            ->assertJsonPath('data.summary.dead_stock_value', null)
            ->assertJsonPath('data.items.0.stock_value', null);

        // Exports
        $this->actingAs($owner, 'merchant')
            ->get('/api/inventory/reports/valuation/export?dead_stock_days=30&format=xlsx')
            ->assertOk();
        $pdf = $this->actingAs($owner, 'merchant')
            ->get('/api/inventory/reports/valuation/export?dead_stock_days=30&format=pdf')
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());
    }

    public function test_purchase_summary_report_and_exports(): void
    {
        $owner = User::query()->findOrFail(10);

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/purchase/reports/summary?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.summary.invoice_count', 1)
            ->assertJsonPath('data.summary.gross_purchase', 500000)
            ->assertJsonPath('data.summary.return_total', 50000)
            ->assertJsonPath('data.summary.net_purchase', 450000)
            ->assertJsonPath('data.summary.paid_total', 300000)
            ->assertJsonPath('data.summary.outstanding_balance', 200000)
            ->assertJsonCount(1, 'data.by_supplier')
            ->assertJsonCount(1, 'data.by_product');

        $this->actingAs($owner, 'merchant')
            ->get('/api/purchase/reports/summary/export?date_from=2026-12-01&date_to=2026-12-31&format=xlsx')
            ->assertOk();
        $pdf = $this->actingAs($owner, 'merchant')
            ->get('/api/purchase/reports/summary/export?date_from=2026-12-01&date_to=2026-12-31&format=pdf')
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());
    }

    public function test_enforces_auth_permissions_and_module_entitlements(): void
    {
        $this->getJson('/api/inventory/reports/valuation')->assertStatus(401);
        $this->getJson('/api/purchase/reports/summary')->assertStatus(401);

        $noAccessUser = User::query()->findOrFail(12);
        $this->actingAs($noAccessUser, 'merchant')->getJson('/api/sales/reports/discounts')->assertStatus(403);
        $this->actingAs($noAccessUser, 'merchant')->getJson('/api/inventory/reports/valuation')->assertStatus(403);
        $this->actingAs($noAccessUser, 'merchant')->getJson('/api/purchase/reports/summary')->assertStatus(403);

        // Disable inventory & purchase modules
        DB::table('merchant_modules')->where('merchant_id', 1)->whereIn('module_id', [2, 3])->update(['is_active' => false]);
        Cache::flush();

        $owner = User::query()->findOrFail(10);
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/inventory/reports/valuation')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/purchase/reports/summary')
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
            $table->boolean('is_all_warehouses')->default(false);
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
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code', 30)->nullable();
            $table->string('name');
            $table->boolean('is_system_outlet')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('user_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('warehouse_id');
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

        Schema::create('reason_codes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name', 120);
        });

        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->string('status', 20)->default('closed');
            $table->decimal('opening_cash', 15, 2)->default(0);
            $table->decimal('expected_cash', 15, 2)->nullable();
            $table->decimal('actual_cash', 15, 2)->nullable();
            $table->decimal('variance', 15, 2)->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('transaction_number', 50);
            $table->string('status', 30)->default('completed');
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->timestamp('sold_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_transaction_discounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->string('source_type', 30);
            $table->string('source_code', 80)->nullable();
            $table->string('name', 150);
            $table->string('scope', 20)->default('order');
            $table->string('discount_type', 20)->default('fixed');
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->unsignedBigInteger('reason_code_id')->nullable();
            $table->string('reason_note', 255)->nullable();
            $table->unsignedBigInteger('authorized_by')->nullable();
            $table->timestamps();
        });

        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 18, 4)->default(0);
            $table->decimal('avg_cost', 18, 4)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type', 40);
            $table->decimal('quantity', 18, 4);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->timestamp('mutated_at');
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('status', 30)->default('posted');
            $table->date('invoice_date');
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('paid_amount', 18, 4)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_invoice_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('description')->nullable();
            $table->decimal('unit_quantity', 18, 4)->default(0);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('status', 30)->default('posted');
            $table->date('return_date');
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    private function seedFixtures(): void
    {
        $now = Carbon::parse('2026-12-10 04:00:00', 'UTC');

        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Kopi Nusantara', 'slug' => 'kopi-nusantara', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'currency' => 'IDR'],
            ['id' => 2, 'name' => 'Merchant Lain', 'slug' => 'merchant-lain', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'currency' => 'IDR'],
        ]);

        DB::table('modules')->insert([
            ['id' => 1, 'code' => 'sales', 'name' => 'Sales', 'is_active' => true],
            ['id' => 2, 'code' => 'inventory', 'name' => 'Inventory', 'is_active' => true],
            ['id' => 3, 'code' => 'purchase', 'name' => 'Purchase', 'is_active' => true],
        ]);

        DB::table('merchant_modules')->insert([
            ['merchant_id' => 1, 'module_id' => 1, 'is_active' => true],
            ['merchant_id' => 1, 'module_id' => 2, 'is_active' => true],
            ['merchant_id' => 1, 'module_id' => 3, 'is_active' => true],
        ]);

        DB::table('roles')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'owner', 'guard_name' => 'merchant'],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'inv_staff', 'guard_name' => 'merchant'],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'limited', 'guard_name' => 'merchant'],
        ]);

        DB::table('permissions')->insert([
            ['id' => 1, 'name' => 'inventory.view', 'guard_name' => 'merchant'],
        ]);

        DB::table('role_has_permissions')->insert([
            ['permission_id' => 1, 'role_id' => 2],
        ]);

        DB::table('users')->insert([
            ['id' => 10, 'merchant_id' => 1, 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => Hash::make('secret'), 'is_active' => true, 'is_all_branches' => true, 'is_all_warehouses' => true],
            ['id' => 11, 'merchant_id' => 1, 'name' => 'Staf Gudang', 'email' => 'gudang@test.local', 'password' => Hash::make('secret'), 'is_active' => true, 'is_all_branches' => true, 'is_all_warehouses' => true],
            ['id' => 12, 'merchant_id' => 1, 'name' => 'Tanpa Akses', 'email' => 'none@test.local', 'password' => Hash::make('secret'), 'is_active' => true, 'is_all_branches' => true, 'is_all_warehouses' => true],
        ]);

        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => User::class, 'model_id' => 10, 'merchant_id' => 1],
            ['role_id' => 2, 'model_type' => User::class, 'model_id' => 11, 'merchant_id' => 1],
            ['role_id' => 3, 'model_type' => User::class, 'model_id' => 12, 'merchant_id' => 1],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'CBG-1', 'name' => 'Cabang Pusat', 'is_main' => true, 'is_active' => true],
        ]);
        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'WH-1', 'name' => 'Gudang Utama', 'is_system_outlet' => false, 'is_active' => true],
        ]);

        DB::table('categories')->insert([['id' => 1, 'merchant_id' => 1, 'name' => 'Minuman']]);
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi Arabika'],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Sirup Langka'],
        ]);
        DB::table('product_categories')->insert([
            ['product_id' => 1, 'category_id' => 1, 'is_primary' => true],
            ['product_id' => 2, 'category_id' => 1, 'is_primary' => true],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'sku' => 'ACT-001'],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'sku' => 'DEAD-001'],
        ]);

        DB::table('reason_codes')->insert([['id' => 1, 'merchant_id' => 1, 'name' => 'Komplain Pelanggan']]);

        DB::table('cashier_shifts')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'user_id' => 11, 'closed_by' => 10, 'status' => 'closed', 'opening_cash' => 100000, 'expected_cash' => 200000, 'actual_cash' => 195000, 'variance' => -5000, 'opened_at' => '2026-12-10 02:00:00', 'closed_at' => '2026-12-10 10:00:00'],
            ['id' => 2, 'merchant_id' => 1, 'branch_id' => 1, 'user_id' => 11, 'closed_by' => 10, 'status' => 'closed', 'opening_cash' => 100000, 'expected_cash' => 150000, 'actual_cash' => 152000, 'variance' => 2000, 'opened_at' => '2026-12-11 02:00:00', 'closed_at' => '2026-12-11 10:00:00'],
        ]);

        DB::table('sales_transactions')->insert([
            ['id' => 101, 'merchant_id' => 1, 'branch_id' => 1, 'cashier_shift_id' => 1, 'created_by' => 11, 'transaction_number' => 'POS-101', 'status' => 'completed', 'grand_total' => 200000, 'sold_at' => '2026-12-10 05:00:00'],
        ]);

        DB::table('sales_transaction_discounts')->insert([
            ['id' => 1, 'merchant_id' => 1, 'sales_transaction_id' => 101, 'source_type' => 'manual_ad_hoc', 'source_code' => null, 'name' => 'Diskon Manual', 'scope' => 'order', 'discount_type' => 'fixed', 'discount_value' => 15000, 'discount_amount' => 15000, 'reason_code_id' => 1, 'reason_note' => 'Tunggu lama', 'authorized_by' => 10],
            ['id' => 2, 'merchant_id' => 1, 'sales_transaction_id' => 101, 'source_type' => 'voucher', 'source_code' => 'HEMAT20', 'name' => 'Voucher Hemat', 'scope' => 'order', 'discount_type' => 'fixed', 'discount_value' => 20000, 'discount_amount' => 20000, 'reason_code_id' => null, 'reason_note' => null, 'authorized_by' => null],
        ]);

        DB::table('warehouse_stocks')->insert([
            ['id' => 1, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 1, 'quantity' => 10, 'avg_cost' => 10000, 'last_mutated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 2, 'quantity' => 20, 'avg_cost' => 10000, 'last_mutated_at' => '2026-08-01 00:00:00'],
        ]);

        DB::table('stock_mutations')->insert([
            ['id' => 1, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 1, 'mutation_type' => 'sales_out', 'quantity' => -2, 'total_cost' => -20000, 'mutated_at' => Carbon::now('UTC')->subDays(3)],
            ['id' => 2, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 2, 'mutation_type' => 'expiry_writeoff', 'quantity' => -2.5, 'total_cost' => -25000, 'mutated_at' => '2026-12-10 04:00:00'],
        ]);

        DB::table('suppliers')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'PT Kopi Jaya'],
        ]);

        DB::table('purchase_invoices')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'supplier_id' => 1, 'status' => 'posted', 'invoice_date' => '2026-12-10', 'discount_amount' => 0, 'tax_amount' => 50000, 'grand_total' => 500000, 'paid_amount' => 300000],
        ]);

        DB::table('purchase_invoice_items')->insert([
            ['id' => 1, 'merchant_id' => 1, 'purchase_invoice_id' => 1, 'product_variant_id' => 1, 'description' => 'Kopi Arabika', 'unit_quantity' => 10, 'unit_price' => 50000, 'line_total' => 500000],
        ]);

        DB::table('purchase_returns')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'supplier_id' => 1, 'status' => 'posted', 'return_date' => '2026-12-12', 'grand_total' => 50000],
        ]);
    }
}
