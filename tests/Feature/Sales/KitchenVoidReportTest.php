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

class KitchenVoidReportTest extends TestCase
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

    public function test_lists_void_logs_with_summary_and_enforces_merchant_isolation(): void
    {
        $owner = User::query()->findOrFail(10);

        $response = $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/kitchen-voids');

        $response->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('summary.total_logs', 3)
            ->assertJsonPath('summary.total_voided_qty', 4)
            ->assertJsonPath('summary.total_voided_amount', 155000)
            ->assertJsonPath('summary.unique_transactions_count', 2)
            ->assertJsonPath('summary.top_reason.code', 'wrong_input')
            ->assertJsonPath('summary.top_reason.count', 2)
            ->assertJsonPath('summary.top_requester.id', 11)
            ->assertJsonPath('summary.top_requester.name', 'Kasir Andi');

        $returnedIds = collect($response->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([101, 102, 103], $returnedIds);
        $this->assertNotContains(201, $returnedIds);
    }

    public function test_filters_by_branch_reason_requester_search_and_merchant_timezone_date_range(): void
    {
        $owner = User::query()->findOrFail(10);

        // Filter by branch 2
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/kitchen-voids?filter[branch_id]=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', 103)
            ->assertJsonPath('summary.total_voided_amount', 60000);

        // Filter by reason_code
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/kitchen-voids?filter[reason_code]=guest_cancelled')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', 102);

        // Filter by requested_by + search
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/kitchen-voids?filter[requested_by]=11&filter[search]=Kopi')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', 101);

        // Timezone boundary check (Asia/Jakarta = UTC+7):
        // Log 101 created at 2026-12-10 17:30:00 UTC => 2026-12-11 00:30:00 WIB (Dec 11 in Jakarta!)
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/kitchen-voids?filter[date_from]=2026-12-11&filter[date_to]=2026-12-11')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', 101);
    }

    public function test_options_returns_only_merchant_scoped_branches_and_staff(): void
    {
        $owner = User::query()->findOrFail(10);

        $response = $this->actingAs($owner, 'merchant')
            ->getJson('/api/sales/reports/kitchen-voids/options');

        $response->assertOk();

        $branchIds = collect($response->json('data.branches'))->pluck('id')->all();
        $requesterIds = collect($response->json('data.requesters'))->pluck('id')->all();
        $authorizerIds = collect($response->json('data.authorizers'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([1, 2], $branchIds);
        $this->assertNotContains(3, $branchIds);
        $this->assertEqualsCanonicalizing([11, 12], $requesterIds);
        $this->assertNotContains(21, $requesterIds);
        $this->assertEqualsCanonicalizing([10], $authorizerIds);
    }

    public function test_export_csv_returns_safe_csv_and_neutralizes_formula_injection(): void
    {
        $owner = User::query()->findOrFail(10);

        $response = $this->actingAs($owner, 'merchant')
            ->get('/api/sales/reports/kitchen-voids/export');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="audit-void-dapur-', (string) $response->headers->get('Content-Disposition'));

        $body = $response->getContent();
        $this->assertIsString($body);
        $this->assertStringContainsString('Kopi Susu Gula Aren', $body);
        // Formula injection neutralization: "=HYPERLINK(...)" must be prefixed with '
        $this->assertStringContainsString('"\'=HYPERLINK(""http://evil.test"",""Click"")"', $body);
        // Merchant B data must never appear
        $this->assertStringNotContainsString('Menu Rahasia Merchant B', $body);
    }

    public function test_denies_user_without_required_sales_permission(): void
    {
        $staffWithoutPerm = User::query()->findOrFail(13);

        $this->actingAs($staffWithoutPerm, 'merchant')
            ->getJson('/api/sales/reports/kitchen-voids')
            ->assertForbidden();
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('status')->default('active');
            $table->string('timezone')->default('Asia/Jakarta');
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

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('code', 30);
            $table->string('name', 80)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('transaction_number', 50);
            $table->string('status', 30)->default('held');
            $table->string('hold_label', 120)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_item_void_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('dining_table_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variant_unit_id')->nullable();
            $table->string('item_name', 180);
            $table->decimal('voided_qty', 15, 4);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('voided_amount', 15, 2)->default(0);
            $table->string('reason_code', 40);
            $table->string('reason_note', 255)->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('authorized_by')->nullable();
            $table->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        $now = Carbon::parse('2026-12-10 05:00:00', 'UTC');

        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Kopi Nusantara', 'slug' => 'kopi-nusantara', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Resto Lain', 'slug' => 'resto-lain', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'created_at' => $now, 'updated_at' => $now],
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
            ['id' => 2, 'merchant_id' => 1, 'name' => 'staff_limited', 'guard_name' => 'merchant'],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'owner', 'guard_name' => 'merchant'],
        ]);

        DB::table('users')->insert([
            ['id' => 10, 'merchant_id' => 1, 'name' => 'Owner Cafe', 'email' => 'owner@kopi.test', 'password' => Hash::make('secret123'), 'is_active' => true],
            ['id' => 11, 'merchant_id' => 1, 'name' => 'Kasir Andi', 'email' => 'andi@kopi.test', 'password' => Hash::make('secret123'), 'is_active' => true],
            ['id' => 12, 'merchant_id' => 1, 'name' => 'Kasir Budi', 'email' => 'budi@kopi.test', 'password' => Hash::make('secret123'), 'is_active' => true],
            ['id' => 13, 'merchant_id' => 1, 'name' => 'Staf Gudang', 'email' => 'gudang@kopi.test', 'password' => Hash::make('secret123'), 'is_active' => true],
            ['id' => 21, 'merchant_id' => 2, 'name' => 'Kasir Merchant B', 'email' => 'kasir@lain.test', 'password' => Hash::make('secret123'), 'is_active' => true],
        ]);

        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => User::class, 'model_id' => 10, 'merchant_id' => 1],
            ['role_id' => 2, 'model_type' => User::class, 'model_id' => 13, 'merchant_id' => 1],
            ['role_id' => 3, 'model_type' => User::class, 'model_id' => 21, 'merchant_id' => 2],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Pusat', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang Selatan', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Cabang Merchant B', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('dining_tables')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'code' => 'T-01', 'name' => 'Meja 1', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'branch_id' => 2, 'code' => 'S-02', 'name' => 'Outdoor 2', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 2, 'branch_id' => 3, 'code' => 'B-01', 'name' => 'Meja B1', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('sales_transactions')->insert([
            ['id' => 50, 'merchant_id' => 1, 'branch_id' => 1, 'transaction_number' => 'POS-20261210-0001', 'status' => 'completed', 'hold_label' => 'Meja T-01', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 51, 'merchant_id' => 1, 'branch_id' => 2, 'transaction_number' => 'POS-20261210-0002', 'status' => 'held', 'hold_label' => 'Meja S-02', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 60, 'merchant_id' => 2, 'branch_id' => 3, 'transaction_number' => 'POS-20261210-9999', 'status' => 'completed', 'hold_label' => 'Meja B-01', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('sales_item_void_logs')->insert([
            [
                'id' => 101,
                'merchant_id' => 1,
                'branch_id' => 1,
                'sales_transaction_id' => 50,
                'dining_table_id' => 1,
                'product_id' => 1,
                'product_variant_unit_id' => 1,
                'item_name' => 'Kopi Susu Gula Aren',
                'voided_qty' => 2,
                'unit_price' => 25000,
                'voided_amount' => 50000,
                'reason_code' => 'wrong_input',
                'reason_note' => '=HYPERLINK("http://evil.test","Click")',
                'requested_by' => 11,
                'authorized_by' => 10,
                // 17:30 UTC on Dec 10 = 00:30 WIB on Dec 11
                'created_at' => Carbon::parse('2026-12-10 17:30:00', 'UTC'),
                'updated_at' => Carbon::parse('2026-12-10 17:30:00', 'UTC'),
            ],
            [
                'id' => 102,
                'merchant_id' => 1,
                'branch_id' => 1,
                'sales_transaction_id' => 50,
                'dining_table_id' => 1,
                'product_id' => 2,
                'product_variant_unit_id' => 2,
                'item_name' => 'Nasi Goreng Spesial',
                'voided_qty' => 1,
                'unit_price' => 45000,
                'voided_amount' => 45000,
                'reason_code' => 'guest_cancelled',
                'reason_note' => 'Tamu terlalu lama menunggu',
                'requested_by' => 11,
                'authorized_by' => 10,
                'created_at' => Carbon::parse('2026-12-10 06:00:00', 'UTC'),
                'updated_at' => Carbon::parse('2026-12-10 06:00:00', 'UTC'),
            ],
            [
                'id' => 103,
                'merchant_id' => 1,
                'branch_id' => 2,
                'sales_transaction_id' => 51,
                'dining_table_id' => 2,
                'product_id' => 3,
                'product_variant_unit_id' => 3,
                'item_name' => 'Pasta Carbonara',
                'voided_qty' => 1,
                'unit_price' => 60000,
                'voided_amount' => 60000,
                'reason_code' => 'wrong_input',
                'reason_note' => 'Salah klik meja',
                'requested_by' => 12,
                'authorized_by' => 10,
                'created_at' => Carbon::parse('2026-12-09 08:00:00', 'UTC'),
                'updated_at' => Carbon::parse('2026-12-09 08:00:00', 'UTC'),
            ],
            [
                'id' => 201,
                'merchant_id' => 2,
                'branch_id' => 3,
                'sales_transaction_id' => 60,
                'dining_table_id' => 3,
                'product_id' => 99,
                'product_variant_unit_id' => 99,
                'item_name' => 'Menu Rahasia Merchant B',
                'voided_qty' => 5,
                'unit_price' => 100000,
                'voided_amount' => 500000,
                'reason_code' => 'kitchen_issue',
                'reason_note' => 'Rahasia',
                'requested_by' => 21,
                'authorized_by' => 21,
                'created_at' => Carbon::parse('2026-12-10 06:00:00', 'UTC'),
                'updated_at' => Carbon::parse('2026-12-10 06:00:00', 'UTC'),
            ],
        ]);
    }
}
