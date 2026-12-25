<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Enums\ReasonCategory;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Enums\TransactionDiscountSource;
use Modules\Sales\Models\SalesTransactionDiscount;
use Modules\Sales\Services\CashierShiftService;
use Modules\Sales\Services\PosConfigResolver;
use Modules\Sales\Services\Pricing\PricingPipelineService;
use Modules\Sales\Services\SalesDiscountService;
use Modules\Sales\Services\SalesReturnService;
use Modules\Sales\Services\SalesTransactionService;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SalesDiscountAndPricingPipelineTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private User $cashierA;

    private User $ownerB;

    private SalesDiscountService $discountService;

    private PricingPipelineService $pricingPipeline;

    private SalesTransactionService $txService;

    private CashierShiftService $shiftService;

    private PosConfigResolver $configResolver;

    private SalesReturnService $returnService;

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();
        Cache::flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        $this->seedFixtures();

        $this->discountService = app(SalesDiscountService::class);
        $this->pricingPipeline = app(PricingPipelineService::class);
        $this->txService = app(SalesTransactionService::class);
        $this->shiftService = app(CashierShiftService::class);
        $this->configResolver = app(PosConfigResolver::class);
        $this->returnService = app(SalesReturnService::class);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        Cache::flush();
        Auth::guard('merchant')->logout();
        parent::tearDown();
    }

    public function test_crud_sales_discount_with_validation_and_cross_merchant_isolation(): void
    {
        MerchantContext::set($this->merchantA);
        Auth::guard('merchant')->login($this->ownerA);

        $created = $this->discountService->create([
            'code' => 'emp20',
            'name' => 'Diskon Karyawan 20%',
            'scope' => 'order',
            'discount_type' => 'percentage',
            'discount_value' => 20,
            'max_discount_amount' => 25000,
            'min_order_amount' => 50000,
            'requires_pin' => true,
            'requires_reason' => true,
            'branch_ids' => [1],
            'order_types' => ['dine_in', 'takeaway'],
        ]);

        $this->assertSame('EMP20', $created->code);
        $this->assertTrue($created->requires_pin);
        $this->assertSame([1], $created->branch_ids);

        // Duplicate code rejected
        try {
            $this->discountService->create([
                'code' => 'EMP20',
                'name' => 'Duplikat',
                'scope' => 'both',
                'discount_type' => 'percentage',
                'discount_value' => 10,
            ]);
            $this->fail('Expected duplicate code validation error.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('code', $e->errors());
        }

        // Foreign branch rejected
        try {
            $this->discountService->create([
                'code' => 'BADBR',
                'name' => 'Cabang Lain',
                'scope' => 'both',
                'discount_type' => 'fixed',
                'discount_value' => 5000,
                'branch_ids' => [2],
            ]);
            $this->fail('Expected foreign branch validation error.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('branch_ids', $e->errors());
        }

        // Percentage > 100 rejected
        try {
            $this->discountService->create([
                'code' => 'OVER100',
                'name' => 'Lebih 100%',
                'scope' => 'both',
                'discount_type' => 'percentage',
                'discount_value' => 150,
            ]);
            $this->fail('Expected percentage > 100 validation error.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('discount_value', $e->errors());
        }

        // Update works
        $updated = $this->discountService->update($created->id, [
            'name' => 'Diskon Staff 15%',
            'discount_value' => 15,
        ]);
        $this->assertSame('Diskon Staff 15%', $updated->name);
        $this->assertEquals(15.0, (float) $updated->discount_value);

        // Cross-merchant isolation: Merchant B cannot view, update, or delete Merchant A's discount
        MerchantContext::set($this->merchantB);
        Auth::guard('merchant')->login($this->ownerB);

        $this->expectException(ModelNotFoundException::class);
        $this->discountService->show($created->id);
    }

    public function test_http_endpoints_enforce_auth_permissions_tenant_isolation_and_module_entitlement(): void
    {
        // 1. Unauthenticated -> 401
        $this->getJson('/api/sales/discounts')->assertStatus(401);

        // 2. Cashier without sales.discount.manage -> 403 on POST
        $this->actingAs($this->cashierA, 'merchant')
            ->postJson('/api/sales/discounts', [
                'code' => 'VIP10',
                'name' => 'Diskon VIP',
                'scope' => 'both',
                'discount_type' => 'percentage',
                'discount_value' => 10,
            ])
            ->assertStatus(403);

        // 3. Owner creates discount -> 201
        $createRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/sales/discounts', [
                'code' => 'VIP10',
                'name' => 'Diskon VIP 10%',
                'scope' => 'both',
                'discount_type' => 'percentage',
                'discount_value' => 10,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'VIP10');

        $discountId = (int) $createRes->json('data.id');

        // 3b. POS options & live pricing evaluate over HTTP
        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/sales/discounts/pos-options?branch_id=1&order_type=retail')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.discounts')
            ->assertJsonCount(1, 'data.reasons');

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/sales/pricing/evaluate', [
                'branch_id' => 1,
                'order_type' => 'retail',
                'order_discount_id' => $discountId,
                'items' => [
                    ['product_variant_unit_id' => 1, 'quantity' => 1],
                ],
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.order_discount_amount', 7000)
            ->assertJsonPath('data.tax_amount', 6930)
            ->assertJsonPath('data.grand_total', 69930);

        // 4. Cross-merchant HTTP GET & PATCH -> 404
        $this->actingAs($this->ownerB, 'merchant')
            ->getJson("/api/sales/discounts/{$discountId}")
            ->assertStatus(404);

        $this->actingAs($this->ownerB, 'merchant')
            ->patchJson("/api/sales/discounts/{$discountId}", ['name' => 'Hacked'])
            ->assertStatus(404);

        // 5. Module disabled -> 403 MODULE_NOT_ENTITLED
        DB::table('merchant_modules')
            ->where('merchant_id', 1)
            ->where('module_id', 1)
            ->update(['is_active' => false]);
        Cache::flush();

        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/sales/discounts')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    public function test_pro_rata_order_discount_allocates_before_exclusive_tax_and_handles_rounding_exact(): void
    {
        MerchantContext::set($this->merchantA);
        Auth::guard('merchant')->login($this->ownerA);

        // Case 1: 2 item kena PPN 11% exclusive (70.000 + 30.000 = 100.000), diskon nota 10% = 10.000
        // Pro-rata: 7.000 & 3.000 -> DPP 63.000 & 27.000 -> PPN 6.930 + 2.970 = 9.900 -> Grand Total 99.900
        $eval = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [
                ['product_variant_unit_id' => 1, 'quantity' => 1], // Rp70.000, tax 11% exclusive
                ['product_variant_unit_id' => 2, 'quantity' => 1], // Rp30.000, tax 11% exclusive
            ],
            'order_discount_type' => SalesDiscountType::Percentage->value,
            'order_discount_value' => 10,
            'order_type' => SalesOrderType::Retail,
            'service_charge_rate' => 0,
            'acting_user' => $this->ownerA,
        ]);

        $this->assertEquals(100000.0, $eval['subtotal']);
        $this->assertEquals(10000.0, $eval['order_discount_amount']);
        $this->assertEquals(7000.0, $eval['lines'][0]['order_discount_allocated']);
        $this->assertEquals(3000.0, $eval['lines'][1]['order_discount_allocated']);
        $this->assertEquals(6930.0, $eval['lines'][0]['tax_amount']);
        $this->assertEquals(2970.0, $eval['lines'][1]['tax_amount']);
        $this->assertEquals(9900.0, $eval['tax_amount']);
        $this->assertEquals(99900.0, $eval['grand_total']);

        // Case 2: Non-divisible rounding (3 item @ Rp10.000 = Rp30.000, fixed diskon nota Rp10.000)
        // Sum of allocated shares MUST equal 10000.00 exactly!
        $evalRound = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [
                ['product_variant_unit_id' => 3, 'quantity' => 1],
                ['product_variant_unit_id' => 3, 'quantity' => 1],
                ['product_variant_unit_id' => 3, 'quantity' => 1],
            ],
            'order_discount_type' => SalesDiscountType::Fixed->value,
            'order_discount_value' => 10000,
            'order_type' => SalesOrderType::Retail,
            'service_charge_rate' => 0,
            'acting_user' => $this->ownerA,
        ]);

        $sumAllocated = round(array_sum(array_column($evalRound['lines'], 'order_discount_allocated')), 2);
        $this->assertEquals(10000.0, $sumAllocated);
        $this->assertEquals(20000.0, $evalRound['grand_total']);
    }

    public function test_preset_discount_caps_max_amount_and_guardrail_enforces_supervisor_pin_and_reason(): void
    {
        MerchantContext::set($this->merchantA);
        Auth::guard('merchant')->login($this->cashierA);

        // Configure branch discount policy: max cashier discount 10%, require reason for manual discount
        $this->configResolver->updateBranchSetting(1, [
            'discount_policy' => [
                'allow_manual_ad_hoc_discount' => true,
                'max_cashier_discount_percent' => 10,
                'max_cashier_discount_amount' => 15000,
                'require_reason_for_manual_discount' => true,
            ],
        ]);

        // Create preset 20% capped at Rp12.000, requires PIN & reason
        $preset = $this->discountService->create([
            'code' => 'STAFF20',
            'name' => 'Diskon Staff 20%',
            'scope' => 'order',
            'discount_type' => 'percentage',
            'discount_value' => 20,
            'max_discount_amount' => 12000,
            'min_order_amount' => 50000,
            'requires_pin' => true,
            'requires_reason' => true,
        ]);

        // Open cashier shift
        $shift = $this->shiftService->open(['branch_id' => 1, 'opening_cash' => 100000]);

        // Preview shows capped discount (20% of 70.000 = 14.000 -> capped 12.000) + flags PIN & reason required
        $preview = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [
                ['product_variant_unit_id' => 1, 'quantity' => 1], // Rp70.000 (tax 11% exclusive)
            ],
            'order_discount_id' => $preset->id,
            'order_type' => SalesOrderType::Retail,
            'discount_policy' => $this->configResolver->resolveForBranch(1)['discount_policy'],
            'acting_user' => $this->cashierA,
            'enforce_guardrails' => false,
        ]);

        $this->assertEquals(12000.0, $preview['order_discount_amount']);
        $this->assertTrue($preview['requires_supervisor_pin']);
        $this->assertTrue($preview['requires_discount_reason']);

        // Checkout without reason -> 422
        try {
            $this->txService->create([
                'branch_id' => 1,
                'cashier_shift_id' => $shift->id,
                'order_discount_id' => $preset->id,
                'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
                'payments' => [['payment_method' => 'cash', 'amount' => 100000]],
            ]);
            $this->fail('Expected missing reason validation error.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('discount_reason_note', $e->errors());
        }

        // Checkout with reason but missing PIN -> 422
        try {
            $this->txService->create([
                'branch_id' => 1,
                'cashier_shift_id' => $shift->id,
                'order_discount_id' => $preset->id,
                'discount_reason_code_id' => 1,
                'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
                'payments' => [['payment_method' => 'cash', 'amount' => 100000]],
            ]);
            $this->fail('Expected missing supervisor PIN validation error.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('supervisor_pin', $e->errors());
        }

        // Checkout with valid reason + valid Owner Supervisor PIN ('654321') -> succeeds & records audit trail
        $tx = $this->txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => $shift->id,
            'order_discount_id' => $preset->id,
            'discount_reason_code_id' => 1,
            'discount_reason_note' => 'Staff jaga shift pagi',
            'supervisor_pin' => '654321',
            'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 100000]],
        ]);

        // DPP = 70.000 - 12.000 = 58.000; Tax 11% = 6.380; Grand Total = 64.380
        $this->assertEquals(12000.0, (float) $tx->discount_amount);
        $this->assertEquals(6380.0, (float) $tx->tax_amount);
        $this->assertEquals(64380.0, (float) $tx->grand_total);
        $this->assertEquals(12000.0, (float) $tx->items->first()->order_discount_allocated);

        $audits = SalesTransactionDiscount::query()->where('sales_transaction_id', $tx->id)->get();
        $this->assertCount(1, $audits);
        $this->assertSame(TransactionDiscountSource::ManualPreset, $audits[0]->source_type);
        $this->assertSame('STAFF20', $audits[0]->source_code);
        $this->assertSame(1, (int) $audits[0]->reason_code_id);
        $this->assertSame($this->ownerA->id, (int) $audits[0]->authorized_by);
    }

    public function test_partial_sales_return_uses_exact_pro_rata_net_without_double_discounting(): void
    {
        MerchantContext::set($this->merchantA);
        Auth::guard('merchant')->login($this->ownerA);

        $shift = $this->shiftService->open(['branch_id' => 1, 'opening_cash' => 100000]);

        // 2 pcs of Rp10.000 non-taxable item = Rp20.000, fixed order discount Rp4.000 -> net paid Rp16.000 (Rp8.000/pcs)
        $tx = $this->txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => $shift->id,
            'discount_type' => 'fixed',
            'discount_value' => 4000,
            'items' => [['product_variant_unit_id' => 3, 'quantity' => 2]],
            'payments' => [['payment_method' => 'cash', 'amount' => 16000]],
        ]);

        $this->assertEquals(16000.0, (float) $tx->grand_total);
        $txItem = $tx->items->first();
        $this->assertEquals(4000.0, (float) $txItem->order_discount_allocated);
        $this->assertEquals(16000.0, (float) $txItem->total);

        // Return 1 pcs -> refund MUST be exactly Rp8.000 (not 8.000 * 0.8 = 6.400!)
        $ret = $this->returnService->create([
            'sales_transaction_id' => $tx->id,
            'cashier_shift_id' => $shift->id,
            'return_type' => 'refund',
            'refund_method' => 'cash',
            'reason' => 'Barang cacat',
            'items' => [
                ['sales_transaction_item_id' => $txItem->id, 'quantity' => 1, 'restock' => false],
            ],
        ]);

        $this->assertEquals(8000.0, (float) $ret->total_refund);
        $this->assertEquals(2000.0, (float) $ret->items->first()->discount_amount);
    }

    private function seedFixtures(): void
    {
        $now = now();
        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Merchant A', 'status' => 'active', 'industry_code' => 'cafe', 'metadata' => json_encode(['inventory' => ['allow_negative_stock' => true]]), 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Merchant B', 'status' => 'active', 'industry_code' => 'retail', 'metadata' => json_encode(['inventory' => ['allow_negative_stock' => true]]), 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);

        DB::table('modules')->insert([
            ['id' => 1, 'code' => 'sales', 'name' => 'Sales', 'category' => 'core', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('merchant_modules')->insert([
            ['merchant_id' => 1, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['merchant_id' => 2, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner A', 'username' => 'owner_a', 'email' => 'owner-a@test.id', 'password' => Hash::make('secret'), 'pos_pin' => Hash::make('654321'), 'pos_pin_enabled' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Kasir A', 'username' => 'kasir_a', 'email' => 'kasir-a@test.id', 'password' => Hash::make('secret'), 'pos_pin' => null, 'pos_pin_enabled' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Owner B', 'username' => 'owner_b', 'email' => 'owner-b@test.id', 'password' => Hash::make('secret'), 'pos_pin' => Hash::make('999999'), 'pos_pin_enabled' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->ownerA = User::withoutGlobalScopes()->findOrFail(1);
        $this->cashierA = User::withoutGlobalScopes()->findOrFail(2);
        $this->ownerB = User::withoutGlobalScopes()->findOrFail(3);

        // Setup Spatie roles & permissions per merchant team
        foreach (['sales.pos.access', 'sales.view', 'sales.discount', 'sales.discount.override', 'sales.discount.manage', 'sales.shift.manage', 'sales.void'] as $permName) {
            Permission::query()->firstOrCreate(['name' => $permName, 'guard_name' => 'merchant'], ['group' => 'sales', 'display_name' => $permName]);
        }

        setPermissionsTeamId(1);
        $ownerRoleA = Role::query()->create(['merchant_id' => 1, 'name' => 'owner', 'guard_name' => 'merchant']);
        $cashierRoleA = Role::query()->create(['merchant_id' => 1, 'name' => 'cashier', 'guard_name' => 'merchant']);
        $cashierRoleA->givePermissionTo(['sales.pos.access', 'sales.view', 'sales.discount']);
        $this->ownerA->assignRole($ownerRoleA);
        $this->cashierA->assignRole($cashierRoleA);

        setPermissionsTeamId(2);
        $ownerRoleB = Role::query()->create(['merchant_id' => 2, 'name' => 'owner', 'guard_name' => 'merchant']);
        $this->ownerB->assignRole($ownerRoleB);

        setPermissionsTeamId(1);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Outlet Pusat A', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Outlet Pusat B', 'is_active' => true],
        ]);
        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang A', 'primary_warehouse_id' => 1, 'is_main' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Cabang B', 'primary_warehouse_id' => 2, 'is_main' => true, 'is_active' => true],
        ]);
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Pcs', 'code' => 'PCS'],
        ]);
        DB::table('taxes')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'PPN 11%', 'type' => 'exclusive', 'rate' => 11.0, 'is_active' => true],
        ]);
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Steak Wagyu', 'track_stock' => false, 'can_be_sold' => true, 'is_taxable' => true, 'tax_id' => 1, 'tax_rate' => 11, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Pasta Carbonara', 'track_stock' => false, 'can_be_sold' => true, 'is_taxable' => true, 'tax_id' => 1, 'tax_rate' => 11, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Air Mineral', 'track_stock' => false, 'can_be_sold' => true, 'is_taxable' => false, 'tax_id' => null, 'tax_rate' => 0, 'is_active' => true],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Regular', 'sku' => 'STK-01', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'name' => 'Regular', 'sku' => 'PST-01', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'product_id' => 3, 'name' => 'Botol', 'sku' => 'AIR-01', 'is_active' => true],
        ]);
        DB::table('product_variant_units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 30000, 'default_price' => 70000, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_variant_id' => 2, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 12000, 'default_price' => 30000, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'product_variant_id' => 3, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 4000, 'default_price' => 10000, 'is_active' => true],
        ]);
        DB::table('branch_active_products')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 1],
            ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 2],
            ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 3],
        ]);
        DB::table('reason_codes')->insert([
            ['id' => 1, 'merchant_id' => 1, 'category' => ReasonCategory::DiscountOverride->value, 'code' => 'STAFF_MEAL', 'name' => 'Diskon Staff', 'requires_note' => false, 'requires_approval' => false, 'is_active' => true, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('status')->default('active');
            $table->string('industry_code')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('category')->default('core');
            $table->text('description')->nullable();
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
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email');
            $table->string('password');
            $table->string('pos_pin')->nullable();
            $table->boolean('pos_pin_enabled')->default(false);
            $table->timestamp('pos_pin_updated_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->string('group')->nullable();
            $table->string('display_name')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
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
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->unsignedBigInteger('primary_warehouse_id')->nullable();
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('branch_pos_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('default_ui_mode')->nullable();
            $table->string('print_template')->nullable();
            $table->decimal('service_charge_rate', 5, 2)->nullable();
            $table->boolean('allow_decimal_qty')->nullable();
            $table->boolean('enable_item_notes')->nullable();
            $table->boolean('barcode_fast_scan')->nullable();
            $table->boolean('require_customer')->nullable();
            $table->json('extra_config')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
        });

        Schema::create('taxes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type')->default('exclusive');
            $table->decimal('rate', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('track_stock')->default(true);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('is_taxable')->default(false);
            $table->unsignedBigInteger('tax_id')->nullable();
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(true);
            $table->decimal('cost', 15, 2)->default(0);
            $table->decimal('default_price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->decimal('min_qty', 15, 4)->default(1);
            $table->string('pricing_mode')->default('fixed');
            $table->decimal('price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('branch_active_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
        });

        Schema::create('reason_codes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('category');
            $table->string('code');
            $table->string('name');
            $table->boolean('requires_note')->default(false);
            $table->boolean('requires_approval')->default(false);
            $table->boolean('affects_inventory')->default(false);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->softDeletes();
        });

        Schema::create('sales_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('doc_type', 30);
            $table->string('period', 20);
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();
            $table->unique(['merchant_id', 'doc_type', 'period']);
        });

        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->string('shift_number');
            $table->string('status')->default('open');
            $table->decimal('opening_cash', 15, 2)->default(0);
            $table->decimal('expected_cash', 15, 2)->default(0);
            $table->decimal('actual_cash', 15, 2)->nullable();
            $table->decimal('variance_amount', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamps();
        });

        Schema::create('cashier_shift_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('cashier_shift_id');
            $table->string('type');
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('transaction_number');
            $table->string('idempotency_key')->nullable();
            $table->string('status')->default('completed');
            $table->string('order_type')->default('retail');
            $table->string('queue_number')->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->string('discount_type')->default('none');
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('service_charge_rate', 5, 2)->default(0);
            $table->decimal('service_charge_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->decimal('change_amount', 15, 2)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->string('hold_label')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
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
            $table->string('unit_name')->default('Pcs');
            $table->string('unit_code')->nullable();
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->decimal('quantity', 15, 4)->default(1);
            $table->decimal('base_quantity', 15, 4)->default(1);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('modifiers_total', 15, 2)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->string('discount_type')->default('none');
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('order_discount_allocated', 15, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->unsignedBigInteger('cash_bank_account_id')->nullable();
            $table->string('payment_method');
            $table->string('payment_method_name')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('mdr_rate', 5, 2)->default(0);
            $table->decimal('fee_amount', 15, 2)->default(0);
            $table->string('reference_number')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('return_number');
            $table->string('return_type')->default('refund');
            $table->string('status')->default('completed');
            $table->string('refund_method')->default('cash');
            $table->string('refund_reference')->nullable();
            $table->string('reason')->nullable();
            $table->text('notes')->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('total_refund', 15, 2)->default(0);
            $table->decimal('exchange_subtotal', 15, 2)->default(0);
            $table->decimal('exchange_tax_amount', 15, 2)->default(0);
            $table->decimal('exchange_total', 15, 2)->default(0);
            $table->decimal('restocking_fee', 15, 2)->default(0);
            $table->decimal('shipping_fee', 15, 2)->default(0);
            $table->string('return_fee_bearer')->default('customer');
            $table->string('shipping_fee_bearer')->default('merchant');
            $table->decimal('settlement_amount', 15, 2)->default(0);
            $table->decimal('total_cogs_reversed', 15, 2)->default(0);
            $table->decimal('exchange_cogs', 15, 2)->default(0);
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_return_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_return_id');
            $table->unsignedBigInteger('sales_transaction_item_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->string('sku')->nullable();
            $table->string('unit_name')->default('Pcs');
            $table->string('unit_code')->nullable();
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->decimal('quantity', 15, 4)->default(1);
            $table->decimal('base_quantity', 15, 4)->default(1);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('total_refund', 15, 2)->default(0);
            $table->boolean('restock')->default(true);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_return_exchange_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_return_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->string('sku')->nullable();
            $table->string('unit_name')->default('Pcs');
            $table->string('unit_code')->nullable();
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->decimal('quantity', 15, 4)->default(1);
            $table->decimal('base_quantity', 15, 4)->default(1);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('sales_discounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code', 50);
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('scope', 20)->default('both');
            $table->string('discount_type', 20)->default('percentage');
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('max_discount_amount', 15, 2)->nullable();
            $table->decimal('min_order_amount', 15, 2)->nullable();
            $table->boolean('requires_pin')->default(false);
            $table->boolean('requires_reason')->default(false);
            $table->json('branch_ids')->nullable();
            $table->json('order_types')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_transaction_discounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('sales_transaction_item_id')->nullable();
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_code', 80)->nullable();
            $table->string('name', 150);
            $table->string('scope', 20);
            $table->string('discount_type', 20);
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->unsignedBigInteger('reason_code_id')->nullable();
            $table->string('reason_note', 255)->nullable();
            $table->unsignedBigInteger('authorized_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }
}
