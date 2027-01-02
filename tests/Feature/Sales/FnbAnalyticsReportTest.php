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

class FnbAnalyticsReportTest extends TestCase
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

    public function test_computes_bcg_menu_engineering_peak_hours_turnover_and_kds_sla(): void
    {
        $owner = User::query()->findOrFail(10);

        $response = $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/fnb-analytics?date_from=2026-12-01&date_to=2026-12-31');

        $response->assertOk()
            ->assertJsonPath('data.can_view_profit', true)
            ->assertJsonPath('data.menu_engineering.total_menu_items', 4)
            ->assertJsonPath('data.menu_engineering.quadrant_counts.star', 1)
            ->assertJsonPath('data.menu_engineering.quadrant_counts.plowhorse', 1)
            ->assertJsonPath('data.menu_engineering.quadrant_counts.puzzle', 1)
            ->assertJsonPath('data.menu_engineering.quadrant_counts.dog', 1)
            ->assertJsonPath('data.peak_hours.peak_hour.hour', 12) // 05:00 UTC = 12:00 WIB
            ->assertJsonPath('data.table_turnover.dine_in_tx_count', 2)
            ->assertJsonPath('data.table_turnover.avg_turnover_minutes', 45)
            ->assertJsonPath('data.kds_sla.total_tickets', 2)
            ->assertJsonPath('data.kds_sla.completed_tickets', 2)
            ->assertJsonPath('data.kds_sla.avg_prep_minutes', 15)
            ->assertJsonPath('data.kds_sla.on_time_rate_pct', 50);

        // Excel & PDF exports
        $this->actingAs($owner, 'merchant')
            ->get('/api/sales/reports/fnb-analytics/export?date_from=2026-12-01&date_to=2026-12-31&format=xlsx')
            ->assertOk();

        $pdf = $this->actingAs($owner, 'merchant')
            ->get('/api/sales/reports/fnb-analytics/export?date_from=2026-12-01&date_to=2026-12-31&format=pdf')
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());
    }

    public function test_masks_menu_engineering_profit_for_non_report_staff_and_enforces_auth(): void
    {
        $this->getJson('/api/sales/reports/fnb-analytics')->assertStatus(401);

        $cashier = User::query()->findOrFail(11);
        $this->actingAs($cashier, 'merchant')
            ->getJson('/api/sales/reports/fnb-analytics?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.can_view_profit', false)
            ->assertJsonPath('data.menu_engineering.quadrant_counts', null)
            ->assertJsonPath('data.menu_engineering.items.0.unit_cm', null)
            ->assertJsonPath('data.menu_engineering.items.0.quadrant', null);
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
            $table->boolean('is_all_branches')->default(true);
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
            $table->boolean('is_main')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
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
            $table->boolean('is_primary')->default(true);
            $table->timestamps();
        });
        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('code', 30);
            $table->string('name', 80)->nullable();
            $table->timestamps();
        });
        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('transaction_number', 50);
            $table->string('status', 30)->default('completed');
            $table->string('order_type', 20)->default('dine_in');
            $table->unsignedBigInteger('dining_table_id')->nullable();
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->timestamp('sold_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('sales_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('product_name', 180)->nullable();
            $table->decimal('quantity', 15, 4)->default(1);
            $table->decimal('order_discount_allocated', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('kitchen_stations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('kitchen_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('kitchen_station_id')->nullable();
            $table->string('status', 20)->default('ready');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Kopi Nusantara', 'slug' => 'kopi-nusantara', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'currency' => 'IDR'],
        ]);
        DB::table('modules')->insert([
            ['id' => 1, 'code' => 'sales', 'name' => 'Sales', 'is_active' => true],
        ]);
        DB::table('merchant_modules')->insert([
            ['merchant_id' => 1, 'module_id' => 1, 'is_active' => true],
        ]);
        DB::table('roles')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'owner', 'guard_name' => 'merchant'],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'cashier', 'guard_name' => 'merchant'],
        ]);
        DB::table('permissions')->insert([
            ['id' => 1, 'name' => 'sales.view', 'guard_name' => 'merchant'],
        ]);
        DB::table('role_has_permissions')->insert([
            ['permission_id' => 1, 'role_id' => 2],
        ]);
        DB::table('users')->insert([
            ['id' => 10, 'merchant_id' => 1, 'name' => 'Owner', 'email' => 'owner@fnb.test', 'password' => Hash::make('secret'), 'is_active' => true, 'is_all_branches' => true],
            ['id' => 11, 'merchant_id' => 1, 'name' => 'Kasir', 'email' => 'kasir@fnb.test', 'password' => Hash::make('secret'), 'is_active' => true, 'is_all_branches' => true],
        ]);
        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => User::class, 'model_id' => 10, 'merchant_id' => 1],
            ['role_id' => 2, 'model_type' => User::class, 'model_id' => 11, 'merchant_id' => 1],
        ]);
        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'CBG-1', 'name' => 'Cabang Pusat', 'is_main' => true, 'is_active' => true],
        ]);
        DB::table('categories')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Menu Utama'],
        ]);
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Steak Signature'], // Star: high qty (20), high CM (40k)
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Es Teh Manis'],    // Plowhorse: high qty (25), low CM (5k)
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Wagyu Platter'],   // Puzzle: low qty (2), high CM (60k)
            ['id' => 4, 'merchant_id' => 1, 'name' => 'Kerupuk'],         // Dog: low qty (3), low CM (2k)
        ]);
        DB::table('product_categories')->insert([
            ['product_id' => 1, 'category_id' => 1, 'is_primary' => true],
            ['product_id' => 2, 'category_id' => 1, 'is_primary' => true],
            ['product_id' => 3, 'category_id' => 1, 'is_primary' => true],
            ['product_id' => 4, 'category_id' => 1, 'is_primary' => true],
        ]);
        DB::table('dining_tables')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'code' => 'T01', 'name' => 'Meja 1'],
        ]);

        // 2 dine-in transactions at 12:00 WIB (05:00 UTC), turnover 30m & 60m -> avg 45m
        DB::table('sales_transactions')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'transaction_number' => 'FNB-1', 'status' => 'completed', 'order_type' => 'dine_in', 'dining_table_id' => 1, 'grand_total' => 500000, 'created_at' => Carbon::parse('2026-12-10 04:30:00', 'UTC'), 'sold_at' => Carbon::parse('2026-12-10 05:00:00', 'UTC')],
            ['id' => 2, 'merchant_id' => 1, 'branch_id' => 1, 'transaction_number' => 'FNB-2', 'status' => 'completed', 'order_type' => 'dine_in', 'dining_table_id' => 1, 'grand_total' => 500000, 'created_at' => Carbon::parse('2026-12-11 04:00:00', 'UTC'), 'sold_at' => Carbon::parse('2026-12-11 05:00:00', 'UTC')],
        ]);

        DB::table('sales_transaction_items')->insert([
            ['id' => 1, 'merchant_id' => 1, 'sales_transaction_id' => 1, 'product_id' => 1, 'product_name' => 'Steak Signature', 'quantity' => 20, 'order_discount_allocated' => 0, 'subtotal' => 1200000, 'total_cogs' => 400000],
            ['id' => 2, 'merchant_id' => 1, 'sales_transaction_id' => 1, 'product_id' => 2, 'product_name' => 'Es Teh Manis', 'quantity' => 25, 'order_discount_allocated' => 0, 'subtotal' => 250000, 'total_cogs' => 125000],
            ['id' => 3, 'merchant_id' => 1, 'sales_transaction_id' => 2, 'product_id' => 3, 'product_name' => 'Wagyu Platter', 'quantity' => 2, 'order_discount_allocated' => 0, 'subtotal' => 200000, 'total_cogs' => 80000],
            ['id' => 4, 'merchant_id' => 1, 'sales_transaction_id' => 2, 'product_id' => 4, 'product_name' => 'Kerupuk', 'quantity' => 3, 'order_discount_allocated' => 0, 'subtotal' => 15000, 'total_cogs' => 9000],
        ]);

        DB::table('kitchen_stations')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'name' => 'Hot Kitchen'],
        ]);
        // 2 tickets: 10 min (on-time <= 15m) & 20 min (late > 15m) -> avg 15m, on-time 50%
        DB::table('kitchen_tickets')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'sales_transaction_id' => 1, 'kitchen_station_id' => 1, 'status' => 'ready', 'sent_at' => Carbon::parse('2026-12-10 04:30:00', 'UTC'), 'ready_at' => Carbon::parse('2026-12-10 04:40:00', 'UTC')],
            ['id' => 2, 'merchant_id' => 1, 'branch_id' => 1, 'sales_transaction_id' => 2, 'kitchen_station_id' => 1, 'status' => 'ready', 'sent_at' => Carbon::parse('2026-12-11 04:00:00', 'UTC'), 'ready_at' => Carbon::parse('2026-12-11 04:20:00', 'UTC')],
        ]);
    }
}
