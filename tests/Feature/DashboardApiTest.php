<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\MerchantModule;
use Modules\Merchant\Models\Module;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DashboardApiTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private int $branchA1;

    private int $branchA2;

    private int $branchB1;

    private int $warehouseA1;

    private int $warehouseA2;

    private int $warehouseB1;

    private int $productA;

    private int $variantA1;

    private int $variantA2;

    private int $supplierA;

    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();
        Cache::flush();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires isolated in-memory SQLite database.');
        }

        $this->createSchema();
        $this->seedPermissionsAndModules();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_unauthenticated_request_is_rejected_with_401(): void
    {
        $this->getJson('/api/dashboard/bootstrap')
            ->assertStatus(401);
    }

    public function test_user_without_dashboard_permission_gets_403(): void
    {
        $user = $this->createUserWithRole($this->merchantA, 'no_dash', ['product.view'], true);

        $this->actingAs($user, 'merchant')
            ->getJson('/api/dashboard/bootstrap')
            ->assertStatus(403);
    }

    public function test_disabled_dashboard_module_returns_403_module_not_entitled(): void
    {
        $owner = $this->createUserWithRole($this->merchantA, 'owner', [], true);

        $dashModule = Module::where('code', 'dashboard')->firstOrFail();
        MerchantModule::where('merchant_id', $this->merchantA->id)
            ->where('module_id', $dashModule->id)
            ->update(['is_active' => false]);
        Cache::flush();

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/dashboard/bootstrap')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    public function test_owner_sees_all_three_views_accurate_kpis_charts_and_fnb_ops(): void
    {
        $owner = $this->createUserWithRole($this->merchantA, 'owner', [], true);

        $boot = $this->actingAs($owner, 'merchant')
            ->getJson('/api/dashboard/bootstrap')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.default_view', 'sales')
            ->assertJsonPath('data.available_views', ['sales', 'inventory', 'purchase'])
            ->assertJsonPath('data.capabilities.sales_profit', true)
            ->assertJsonPath('data.capabilities.inventory_value', true)
            ->assertJsonPath('data.capabilities.purchase_payable', true)
            ->assertJsonPath('data.capabilities.finance', true)
            ->assertJsonPath('data.capabilities.fnb_ops', true);

        $this->assertCount(2, $boot->json('data.branches'));
        $this->assertCount(2, $boot->json('data.warehouses'));

        // Sales overview (7d default)
        $sales = $this->actingAs($owner, 'merchant')
            ->getJson('/api/dashboard/sales?preset=7d')
            ->assertOk()
            ->assertJsonPath('success', true);

        // Gross sales A = 150000 (branchA1) + 200000 (branchA2) = 350000; return = 50000 => Net = 300000
        // COGS A = (60000 + 80000) - 20000 reversed = 120000 => Gross profit = 180000 (60.0%)
        $this->assertSame(300000.0, (float) $sales->json('data.kpis.net_sales'));
        $this->assertSame(180000.0, (float) $sales->json('data.kpis.gross_profit'));
        $this->assertSame(60.0, (float) $sales->json('data.kpis.gross_margin_pct'));
        $this->assertSame(2, $sales->json('data.kpis.transaction_count'));
        $this->assertSame(1, $sales->json('data.kpis.voided_count'));
        $this->assertSame(5000000.0, (float) $sales->json('data.kpis.total_cash_bank_balance'));
        $this->assertSame(1, $sales->json('data.kpis.open_shifts_count'));
        $this->assertSame(2, $sales->json('data.kpis.low_stock_count'));
        $this->assertSame(1, $sales->json('data.fnb_ops.occupied_tables'));
        $this->assertSame(2, $sales->json('data.fnb_ops.total_tables'));
        $this->assertSame(1, $sales->json('data.fnb_ops.pending_qr_orders'));
        $this->assertSame(1, $sales->json('data.fnb_ops.today_reservations'));
        $this->assertCount(7, $sales->json('data.charts.sales_trend'));
        $this->assertCount(24, $sales->json('data.charts.peak_hours'));
        $this->assertSame('branches', $sales->json('data.charts.branch_or_channel.mode'));

        // Inventory overview
        $inv = $this->actingAs($owner, 'merchant')
            ->getJson('/api/dashboard/inventory?preset=7d')
            ->assertOk();

        $this->assertSame(2, $inv->json('data.kpis.active_sku_count'));
        $this->assertSame(1, $inv->json('data.kpis.low_stock_count'));
        $this->assertSame(1, $inv->json('data.kpis.out_of_stock_count'));
        $this->assertSame(1, $inv->json('data.kpis.expiring_batches_count'));
        $this->assertSame(1, $inv->json('data.kpis.in_transit_transfers_count'));
        $this->assertSame(1, $inv->json('data.kpis.pending_requests_count'));
        $this->assertSame(1, $inv->json('data.kpis.active_opnames_count'));
        $this->assertGreaterThan(0, (float) $inv->json('data.kpis.total_stock_value'));

        // Purchase overview
        $pur = $this->actingAs($owner, 'merchant')
            ->getJson('/api/dashboard/purchase?preset=30d')
            ->assertOk();

        $this->assertSame(1200000.0, (float) $pur->json('data.kpis.total_purchase_amount'));
        $this->assertSame(1, $pur->json('data.kpis.open_po_count'));
        $this->assertSame(2, $pur->json('data.kpis.pending_approval_count')); // 1 PO pending_approval + 1 PR submitted
        $this->assertSame(750000.0, (float) $pur->json('data.kpis.outstanding_payable'));
        $this->assertSame(1, $pur->json('data.kpis.overdue_invoices_count'));
    }

    public function test_cashier_role_is_scoped_to_assigned_branch_and_cannot_see_profit_or_other_domains(): void
    {
        $cashier = $this->createUserWithRole(
            $this->merchantA,
            'kasir',
            ['core.dashboard.view', 'sales.view', 'sales.create'],
            false,
            [$this->branchA1]
        );

        $this->actingAs($cashier, 'merchant')
            ->getJson('/api/dashboard/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.available_views', ['sales'])
            ->assertJsonPath('data.default_view', 'sales')
            ->assertJsonPath('data.capabilities.sales_profit', false)
            ->assertJsonPath('data.capabilities.finance', false);

        $sales = $this->actingAs($cashier, 'merchant')
            ->getJson('/api/dashboard/sales?preset=7d')
            ->assertOk();

        // Only Branch A1 (150000 - 50000 return = 100000), Branch A2 (200000) excluded!
        $this->assertSame(100000.0, (float) $sales->json('data.kpis.net_sales'));
        $this->assertNull($sales->json('data.kpis.gross_profit'));
        $this->assertNull($sales->json('data.kpis.gross_margin_pct'));
        $this->assertNull($sales->json('data.kpis.total_cash_bank_balance'));
        $this->assertSame('channels', $sales->json('data.charts.branch_or_channel.mode'));

        // Cannot inspect unauthorized branch A2
        $this->actingAs($cashier, 'merchant')
            ->getJson('/api/dashboard/sales?branch_id='.$this->branchA2)
            ->assertStatus(403);

        // Cannot access inventory or purchase endpoints
        $this->actingAs($cashier, 'merchant')
            ->getJson('/api/dashboard/inventory')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'PERMISSION_DENIED');

        $this->actingAs($cashier, 'merchant')
            ->getJson('/api/dashboard/purchase')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'PERMISSION_DENIED');
    }

    public function test_warehouse_role_defaults_to_inventory_and_is_blocked_from_sales_and_ap(): void
    {
        $gudang = $this->createUserWithRole(
            $this->merchantA,
            'gudang',
            [
                'core.dashboard.view',
                'inventory.view',
                'inventory.movement.view',
                'inventory.transfer.view',
                'purchase.order.view',
                'purchase.receipt.view',
            ],
            false,
            [],
            [$this->warehouseA1]
        );

        $this->actingAs($gudang, 'merchant')
            ->getJson('/api/dashboard/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.default_view', 'inventory')
            ->assertJsonPath('data.available_views', ['inventory', 'purchase'])
            ->assertJsonPath('data.capabilities.inventory_value', false)
            ->assertJsonPath('data.capabilities.purchase_payable', false);

        $inv = $this->actingAs($gudang, 'merchant')
            ->getJson('/api/dashboard/inventory?preset=7d')
            ->assertOk();

        // Value masked because no inventory.report
        $this->assertNull($inv->json('data.kpis.total_stock_value'));
        // Scoped to warehouseA1 only (1 low stock item instead of 2 across both warehouses)
        $this->assertSame(1, $inv->json('data.kpis.low_stock_count'));
        $this->assertSame(0, $inv->json('data.kpis.out_of_stock_count'));

        // Cannot filter unauthorized warehouseA2
        $this->actingAs($gudang, 'merchant')
            ->getJson('/api/dashboard/inventory?warehouse_id='.$this->warehouseA2)
            ->assertStatus(403);

        // Cannot access sales
        $this->actingAs($gudang, 'merchant')
            ->getJson('/api/dashboard/sales')
            ->assertStatus(403);
    }

    public function test_purchasing_role_defaults_to_purchase_and_sees_ap_but_no_stock_value(): void
    {
        $purchasing = $this->createUserWithRole(
            $this->merchantA,
            'purchasing',
            [
                'core.dashboard.view',
                'inventory.view',
                'purchase.order.view',
                'purchase.order.create',
                'purchase.invoice.view',
            ],
            true
        );

        $this->actingAs($purchasing, 'merchant')
            ->getJson('/api/dashboard/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.default_view', 'purchase')
            ->assertJsonPath('data.available_views', ['inventory', 'purchase'])
            ->assertJsonPath('data.capabilities.purchase_payable', true)
            ->assertJsonPath('data.capabilities.inventory_value', false);

        $this->actingAs($purchasing, 'merchant')
            ->getJson('/api/dashboard/purchase?preset=30d')
            ->assertOk()
            ->assertJsonPath('data.kpis.outstanding_payable', 750000);
    }

    public function test_custom_catalog_role_without_domain_views_gets_empty_views_for_welcome_state(): void
    {
        $catalogAdmin = $this->createUserWithRole(
            $this->merchantA,
            'admin_katalog_custom',
            ['core.dashboard.view', 'product.view'],
            true
        );

        $this->actingAs($catalogAdmin, 'merchant')
            ->getJson('/api/dashboard/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.available_views', [])
            ->assertJsonPath('data.default_view', null);
    }

    public function test_cross_merchant_isolation_blocks_other_merchant_data_and_filters(): void
    {
        $ownerA = $this->createUserWithRole($this->merchantA, 'owner', [], true);

        // Merchant B has a 9,999,999 sale that must NEVER leak into Merchant A
        $salesA = $this->actingAs($ownerA, 'merchant')
            ->getJson('/api/dashboard/sales?preset=7d')
            ->assertOk();

        $this->assertSame(300000.0, (float) $salesA->json('data.kpis.net_sales'));

        // Probing Merchant B's branch_id or warehouse_id returns 404
        $this->actingAs($ownerA, 'merchant')
            ->getJson('/api/dashboard/sales?branch_id='.$this->branchB1)
            ->assertStatus(404);

        $this->actingAs($ownerA, 'merchant')
            ->getJson('/api/dashboard/inventory?warehouse_id='.$this->warehouseB1)
            ->assertStatus(404);
    }

    public function test_validation_rejects_invalid_custom_date_range(): void
    {
        $owner = $this->createUserWithRole($this->merchantA, 'owner', [], true);

        // Range > 93 days
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/dashboard/sales?preset=custom&date_from=2026-01-01&date_to=2026-06-01')
            ->assertStatus(422);

        // date_to before date_from
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/dashboard/sales?preset=custom&date_from=2026-05-10&date_to=2026-05-01')
            ->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Fixtures & Schema Helpers
    // ------------------------------------------------------------------

    private function createUserWithRole(
        Merchant $merchant,
        string $roleName,
        array $permissions,
        bool $allBranches,
        array $branchIds = [],
        array $warehouseIds = []
    ): User {
        $user = User::create([
            'merchant_id' => $merchant->id,
            'name' => ucfirst($roleName).' User',
            'username' => $roleName.'_'.Str::lower(Str::random(6)),
            'email' => $roleName.'_'.Str::lower(Str::random(6)).'@test.local',
            'password' => Hash::make('password123'),
            'is_active' => true,
            'is_all_branches' => $allBranches,
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($merchant->id);

        $role = Role::firstOrCreate([
            'name' => $roleName,
            'guard_name' => 'merchant',
            'merchant_id' => $merchant->id,
        ], [
            'display_name' => ucfirst($roleName),
            'is_default' => false,
        ]);

        if (! empty($permissions)) {
            $permModels = Permission::whereIn('name', $permissions)->where('guard_name', 'merchant')->get();
            $role->syncPermissions($permModels);
        }

        $user->assignRole($role);

        foreach ($branchIds as $bId) {
            DB::table('user_branches')->insert([
                'user_id' => $user->id,
                'branch_id' => $bId,
                'merchant_id' => $merchant->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ($warehouseIds as $wId) {
            DB::table('user_warehouses')->insert([
                'user_id' => $user->id,
                'warehouse_id' => $wId,
                'merchant_id' => $merchant->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $user;
    }

    private function seedPermissionsAndModules(): void
    {
        $perms = [
            'core.dashboard.view',
            'product.view',
            'sales.view',
            'sales.create',
            'sales.pos.access',
            'sales.report',
            'inventory.view',
            'inventory.movement.view',
            'inventory.transfer.view',
            'inventory.request.view',
            'inventory.opname.view',
            'inventory.report',
            'purchase.request.view',
            'purchase.order.view',
            'purchase.order.create',
            'purchase.receipt.view',
            'purchase.invoice.view',
            'purchase.payment.view',
        ];

        foreach ($perms as $name) {
            Permission::create([
                'name' => $name,
                'guard_name' => 'merchant',
                'group' => explode('.', $name)[0],
                'display_name' => $name,
            ]);
        }

        foreach (['dashboard', 'sales', 'inventory', 'purchase', 'table_management', 'reservation'] as $code) {
            Module::create([
                'code' => $code,
                'name' => ucfirst($code),
                'category' => 'core',
                'is_active' => true,
            ]);
        }
    }

    private function seedFixtures(): void
    {
        $this->merchantA = Merchant::create([
            'code' => 'MRC-A',
            'name' => 'Kopi Nusantara',
            'slug' => 'kopi-nusantara',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
            'industry_package_code' => 'cafe',
            'status' => 'active',
        ]);

        $this->merchantB = Merchant::create([
            'code' => 'MRC-B',
            'name' => 'Toko Sebelah',
            'slug' => 'toko-sebelah',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
            'industry_package_code' => 'retail',
            'status' => 'active',
        ]);

        $modules = Module::all();
        foreach ([$this->merchantA, $this->merchantB] as $m) {
            foreach ($modules as $mod) {
                MerchantModule::create([
                    'merchant_id' => $m->id,
                    'module_id' => $mod->id,
                    'is_active' => true,
                ]);
            }
        }

        // Branches & Warehouses
        $this->warehouseA1 = DB::table('warehouses')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'name' => 'Outlet Pusat',
            'slug' => 'outlet-pusat',
            'code' => 'OUT-A1',
            'type' => 'storage',
            'is_system_outlet' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->warehouseA2 = DB::table('warehouses')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'name' => 'Gudang Pusat',
            'slug' => 'gudang-pusat',
            'code' => 'WH-A2',
            'type' => 'distribution_center',
            'is_system_outlet' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->warehouseB1 = DB::table('warehouses')->insertGetId([
            'merchant_id' => $this->merchantB->id,
            'name' => 'Gudang B',
            'slug' => 'gudang-b',
            'code' => 'WH-B1',
            'type' => 'storage',
            'is_system_outlet' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->branchA1 = DB::table('branches')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'code' => 'A1',
            'name' => 'Cabang Pusat',
            'is_main' => true,
            'is_active' => true,
            'primary_warehouse_id' => $this->warehouseA1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->branchA2 = DB::table('branches')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'code' => 'A2',
            'name' => 'Cabang Selatan',
            'is_main' => false,
            'is_active' => true,
            'primary_warehouse_id' => $this->warehouseA2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->branchB1 = DB::table('branches')->insertGetId([
            'merchant_id' => $this->merchantB->id,
            'code' => 'B1',
            'name' => 'Cabang B',
            'is_main' => true,
            'is_active' => true,
            'primary_warehouse_id' => $this->warehouseB1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('branch_warehouses')->insert([
            ['merchant_id' => $this->merchantA->id, 'branch_id' => $this->branchA1, 'warehouse_id' => $this->warehouseA1, 'is_primary' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $this->merchantA->id, 'branch_id' => $this->branchA2, 'warehouse_id' => $this->warehouseA2, 'is_primary' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $this->merchantB->id, 'branch_id' => $this->branchB1, 'warehouse_id' => $this->warehouseB1, 'is_primary' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Products, Variants, Units
        $unitId = DB::table('units')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'name' => 'Cup',
            'code' => 'cup',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->productA = DB::table('products')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'name' => 'Kopi Susu Gula Aren',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->variantA1 = DB::table('product_variants')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'product_id' => $this->productA,
            'name' => 'Regular',
            'sku' => 'KSGA-REG',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->variantA2 = DB::table('product_variants')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'product_id' => $this->productA,
            'name' => 'Large',
            'sku' => 'KSGA-LRG',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pvuA1 = DB::table('product_variant_units')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'product_variant_id' => $this->variantA1,
            'unit_id' => $unitId,
            'is_base' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Cash & Bank + Shift
        DB::table('cash_bank_accounts')->insert([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => null,
            'name' => 'Kas Utama',
            'opening_balance' => 5000000,
            'current_balance' => 5000000,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('cashier_shifts')->insert([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => $this->branchA1,
            'status' => 'open',
            'opened_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // F&B tables, QR, reservation
        DB::table('dining_tables')->insert([
            ['merchant_id' => $this->merchantA->id, 'branch_id' => $this->branchA1, 'code' => 'T1', 'name' => 'Meja 1', 'status' => 'occupied', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $this->merchantA->id, 'branch_id' => $this->branchA1, 'code' => 'T2', 'name' => 'Meja 2', 'status' => 'available', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('qr_order_requests')->insert([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => $this->branchA1,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('table_reservations')->insert([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => $this->branchA1,
            'reservation_code' => 'RSV-001',
            'guest_name' => 'Budi',
            'reserved_at' => Carbon::now('Asia/Jakarta')->setHour(12)->utc(),
            'ends_at' => Carbon::now('Asia/Jakarta')->setHour(14)->utc(),
            'status' => 'confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Sales Transactions (Merchant A + Merchant B)
        $nowUtc = Carbon::now('Asia/Jakarta')->utc();
        $txA1 = DB::table('sales_transactions')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => $this->branchA1,
            'warehouse_id' => $this->warehouseA1,
            'transaction_number' => 'INV-A-001',
            'status' => 'completed',
            'order_type' => 'dine_in',
            'grand_total' => 150000,
            'total_cogs' => 60000,
            'sold_at' => $nowUtc,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);
        $txA2 = DB::table('sales_transactions')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => $this->branchA2,
            'warehouse_id' => $this->warehouseA2,
            'transaction_number' => 'INV-A-002',
            'status' => 'completed',
            'order_type' => 'takeaway',
            'grand_total' => 200000,
            'total_cogs' => 80000,
            'sold_at' => $nowUtc,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);
        DB::table('sales_transactions')->insert([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => $this->branchA1,
            'warehouse_id' => $this->warehouseA1,
            'transaction_number' => 'INV-A-VOID',
            'status' => 'voided',
            'order_type' => 'dine_in',
            'grand_total' => 90000,
            'total_cogs' => 30000,
            'sold_at' => $nowUtc,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);
        // Merchant B sale (must never leak)
        DB::table('sales_transactions')->insert([
            'merchant_id' => $this->merchantB->id,
            'branch_id' => $this->branchB1,
            'warehouse_id' => $this->warehouseB1,
            'transaction_number' => 'INV-B-001',
            'status' => 'completed',
            'order_type' => 'retail',
            'grand_total' => 9999999,
            'total_cogs' => 1000000,
            'sold_at' => $nowUtc,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        // Sales Items & Payments & Return
        DB::table('sales_transaction_items')->insert([
            [
                'merchant_id' => $this->merchantA->id,
                'sales_transaction_id' => $txA1,
                'product_id' => $this->productA,
                'product_variant_id' => $this->variantA1,
                'product_variant_unit_id' => $pvuA1,
                'product_name' => 'Kopi Susu Gula Aren',
                'variant_name' => 'Regular',
                'sku' => 'KSGA-REG',
                'unit_name' => 'Cup',
                'quantity' => 5,
                'base_quantity' => 5,
                'unit_price' => 30000,
                'total_cogs' => 60000,
                'order_discount_allocated' => 0,
                'total' => 150000,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ],
            [
                'merchant_id' => $this->merchantA->id,
                'sales_transaction_id' => $txA2,
                'product_id' => $this->productA,
                'product_variant_id' => $this->variantA2,
                'product_variant_unit_id' => $pvuA1,
                'product_name' => 'Kopi Susu Gula Aren',
                'variant_name' => 'Large',
                'sku' => 'KSGA-LRG',
                'unit_name' => 'Cup',
                'quantity' => 5,
                'base_quantity' => 5,
                'unit_price' => 40000,
                'total_cogs' => 80000,
                'order_discount_allocated' => 0,
                'total' => 200000,
                'created_at' => $nowUtc,
                'updated_at' => $nowUtc,
            ],
        ]);
        DB::table('sales_payments')->insert([
            ['merchant_id' => $this->merchantA->id, 'sales_transaction_id' => $txA1, 'payment_method' => 'cash', 'amount' => 150000, 'paid_at' => $nowUtc, 'created_at' => $nowUtc, 'updated_at' => $nowUtc],
            ['merchant_id' => $this->merchantA->id, 'sales_transaction_id' => $txA2, 'payment_method' => 'qris', 'amount' => 200000, 'paid_at' => $nowUtc, 'created_at' => $nowUtc, 'updated_at' => $nowUtc],
        ]);
        DB::table('sales_returns')->insert([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => $this->branchA1,
            'sales_transaction_id' => $txA1,
            'status' => 'completed',
            'total_refund' => 50000,
            'exchange_total' => 0,
            'total_cogs_reversed' => 20000,
            'total_cogs_exchange' => 0,
            'returned_at' => $nowUtc,
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);

        // Inventory stocks, thresholds, batches, mutations, queues
        DB::table('warehouse_stocks')->insert([
            ['merchant_id' => $this->merchantA->id, 'warehouse_id' => $this->warehouseA1, 'product_variant_id' => $this->variantA1, 'quantity' => 4, 'avg_cost' => 10000, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $this->merchantA->id, 'warehouse_id' => $this->warehouseA2, 'product_variant_id' => $this->variantA2, 'quantity' => 0, 'avg_cost' => 15000, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('warehouse_stock_thresholds')->insert([
            ['merchant_id' => $this->merchantA->id, 'warehouse_id' => $this->warehouseA1, 'product_variant_id' => $this->variantA1, 'min_quantity' => 10, 'max_quantity' => 50, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $this->merchantA->id, 'warehouse_id' => $this->warehouseA2, 'product_variant_id' => $this->variantA2, 'min_quantity' => 5, 'max_quantity' => 30, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('stock_batches')->insert([
            'merchant_id' => $this->merchantA->id,
            'warehouse_id' => $this->warehouseA1,
            'product_variant_id' => $this->variantA1,
            'batch_number' => 'BCH-001',
            'expiry_date' => Carbon::now('Asia/Jakarta')->addDays(10)->toDateString(),
            'qty_received' => 10,
            'qty_remaining' => 4,
            'unit_cost' => 10000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_mutations')->insert([
            ['merchant_id' => $this->merchantA->id, 'warehouse_id' => $this->warehouseA1, 'product_variant_id' => $this->variantA1, 'mutation_type' => 'purchase_receipt', 'quantity' => 20, 'mutated_at' => $nowUtc, 'created_at' => $nowUtc],
            ['merchant_id' => $this->merchantA->id, 'warehouse_id' => $this->warehouseA1, 'product_variant_id' => $this->variantA1, 'mutation_type' => 'sales_out', 'quantity' => -16, 'mutated_at' => $nowUtc, 'created_at' => $nowUtc],
        ]);
        DB::table('stock_transfers')->insert([
            'merchant_id' => $this->merchantA->id,
            'document_number' => 'TRF-001',
            'from_warehouse_id' => $this->warehouseA2,
            'to_warehouse_id' => $this->warehouseA1,
            'status' => 'shipped',
            'transfer_date' => Carbon::now('Asia/Jakarta')->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_requests')->insert([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => $this->branchA1,
            'document_number' => 'SRQ-001',
            'source_warehouse_id' => $this->warehouseA2,
            'destination_warehouse_id' => $this->warehouseA1,
            'status' => 'submitted',
            'request_date' => Carbon::now('Asia/Jakarta')->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('stock_opnames')->insert([
            'merchant_id' => $this->merchantA->id,
            'warehouse_id' => $this->warehouseA1,
            'document_number' => 'OPN-001',
            'status' => 'in_progress',
            'opname_date' => Carbon::now('Asia/Jakarta')->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Suppliers, POs, PRs, Purchase Invoices
        $this->supplierA = DB::table('suppliers')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'name' => 'PT Kopi Sejahtera',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $todayStr = Carbon::now('Asia/Jakarta')->toDateString();
        DB::table('purchase_orders')->insert([
            [
                'merchant_id' => $this->merchantA->id,
                'branch_id' => $this->branchA1,
                'supplier_id' => $this->supplierA,
                'warehouse_id' => $this->warehouseA1,
                'document_number' => 'PO-001',
                'status' => 'approved',
                'order_date' => $todayStr,
                'expected_date' => Carbon::now('Asia/Jakarta')->addDays(3)->toDateString(),
                'grand_total' => 1200000,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'merchant_id' => $this->merchantA->id,
                'branch_id' => $this->branchA1,
                'supplier_id' => $this->supplierA,
                'warehouse_id' => $this->warehouseA1,
                'document_number' => 'PO-002',
                'status' => 'pending_approval',
                'order_date' => $todayStr,
                'expected_date' => null,
                'grand_total' => 500000,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('purchase_requests')->insert([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => $this->branchA1,
            'warehouse_id' => $this->warehouseA1,
            'document_number' => 'PR-001',
            'status' => 'submitted',
            'request_date' => $todayStr,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('purchase_invoices')->insert([
            'merchant_id' => $this->merchantA->id,
            'branch_id' => $this->branchA1,
            'supplier_id' => $this->supplierA,
            'document_number' => 'PINV-001',
            'status' => 'posted',
            'payment_status' => 'partial',
            'invoice_date' => Carbon::now('Asia/Jakarta')->subDays(15)->toDateString(),
            'due_date' => Carbon::now('Asia/Jakarta')->subDays(2)->toDateString(),
            'grand_total' => 1000000,
            'paid_amount' => 250000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createSchema(): void
    {
        $tables = [
            'purchase_invoices', 'purchase_requests', 'purchase_orders', 'suppliers',
            'stock_opnames', 'stock_requests', 'stock_transfers', 'stock_mutations',
            'stock_batches', 'warehouse_stock_thresholds', 'warehouse_stocks',
            'sales_returns', 'sales_payments', 'sales_transaction_items', 'sales_transactions',
            'table_reservations', 'qr_order_requests', 'dining_tables', 'cashier_shifts',
            'cash_bank_accounts', 'payment_methods', 'price_lists', 'customers',
            'product_variant_units', 'product_variants', 'products', 'units',
            'user_warehouses', 'user_branches', 'branch_warehouses', 'branches', 'warehouses',
            'merchant_modules', 'plan_modules', 'subscriptions', 'plans', 'modules',
            'role_has_permissions', 'model_has_roles', 'model_has_permissions', 'roles', 'permissions',
            'users', 'merchants',
        ];

        Schema::disableForeignKeyConstraints();
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('currency')->default('IDR');
            $table->string('timezone')->default('Asia/Jakarta');
            $table->string('industry_package_code')->nullable();
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email')->nullable();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_all_branches')->default(true);
            $table->string('active_session_id')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->string('group')->nullable();
            $table->string('display_name')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->string('guard_name');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('category')->default('core');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id');
            $table->string('status')->default('active');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamps();
        });

        Schema::create('plan_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
            $table->timestamps();
        });

        Schema::create('merchant_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('module_id');
            $table->boolean('is_active')->default(true);
            $table->string('granted_by')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_system_outlet')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('primary_warehouse_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branch_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
            $table->timestamps();
        });

        Schema::create('user_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->timestamps();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->boolean('is_base')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('price_lists', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('cash_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('name');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('current_balance', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('status')->default('open');
            $table->timestamp('opened_at')->nullable();
            $table->timestamps();
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->default('available');
            $table->unsignedBigInteger('active_transaction_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('qr_order_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        Schema::create('table_reservations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('reservation_code');
            $table->string('guest_name');
            $table->timestamp('reserved_at');
            $table->timestamp('ends_at');
            $table->string('status')->default('confirmed');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('transaction_number');
            $table->string('status')->default('completed');
            $table->string('order_type')->default('retail');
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
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->string('sku')->nullable();
            $table->string('unit_name')->nullable();
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('base_quantity', 15, 4)->default(0);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->decimal('order_discount_allocated', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('sales_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->string('payment_method');
            $table->decimal('amount', 15, 2)->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->string('status')->default('completed');
            $table->decimal('total_refund', 15, 2)->default(0);
            $table->decimal('exchange_total', 15, 2)->default(0);
            $table->decimal('total_cogs_reversed', 15, 2)->default(0);
            $table->decimal('total_cogs_exchange', 15, 2)->default(0);
            $table->timestamp('returned_at')->nullable();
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

        Schema::create('warehouse_stock_thresholds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('min_quantity', 15, 4)->default(0);
            $table->decimal('max_quantity', 15, 4)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('batch_number')->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('qty_received', 15, 4)->default(0);
            $table->decimal('qty_remaining', 15, 4)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type');
            $table->decimal('quantity', 18, 4);
            $table->timestamp('mutated_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number');
            $table->unsignedBigInteger('from_warehouse_id');
            $table->unsignedBigInteger('to_warehouse_id');
            $table->string('status')->default('draft');
            $table->date('transfer_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stock_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('document_number');
            $table->unsignedBigInteger('source_warehouse_id')->nullable();
            $table->unsignedBigInteger('destination_warehouse_id')->nullable();
            $table->string('status')->default('draft');
            $table->date('request_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('document_number');
            $table->string('status')->default('draft');
            $table->date('opname_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->string('document_number');
            $table->string('status')->default('draft');
            $table->date('order_date')->nullable();
            $table->date('expected_date')->nullable();
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->string('document_number');
            $table->string('status')->default('draft');
            $table->date('request_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->string('document_number');
            $table->string('status')->default('draft');
            $table->string('payment_status')->default('unpaid');
            $table->date('invoice_date')->nullable();
            $table->date('due_date')->nullable();
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('paid_amount', 18, 4)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
