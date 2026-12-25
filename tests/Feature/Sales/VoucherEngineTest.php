<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Sales\Enums\TransactionDiscountSource;
use Modules\Sales\Enums\VoucherCodeStatus;
use Modules\Sales\Enums\VoucherRedemptionStatus;
use Modules\Sales\Models\SalesTransactionDiscount;
use Modules\Sales\Models\Voucher;
use Modules\Sales\Models\VoucherCode;
use Modules\Sales\Models\VoucherRedemption;
use Modules\Sales\Services\CashierShiftService;
use Modules\Sales\Services\Pricing\PricingPipelineService;
use Modules\Sales\Services\PromotionService;
use Modules\Sales\Services\SalesTransactionService;
use Modules\Sales\Services\VoucherService;
use Modules\User\Models\User;
use Tests\TestCase;

class VoucherEngineTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private User $cashierA;

    private User $ownerB;

    private VoucherService $voucherService;

    private PromotionService $promotionService;

    private PricingPipelineService $pricingPipeline;

    private CashierShiftService $shiftService;

    private SalesTransactionService $txService;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
        $this->seedFixtures();

        $this->voucherService = app(VoucherService::class);
        $this->promotionService = app(PromotionService::class);
        $this->pricingPipeline = app(PricingPipelineService::class);
        $this->shiftService = app(CashierShiftService::class);
        $this->txService = app(SalesTransactionService::class);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_http_crud_permissions_isolation_module_entitlement_and_unique_batch_csv(): void
    {
        // 401 unauthenticated
        $this->getJson('/api/sales/vouchers')->assertStatus(401);

        // 403 cashier without sales.voucher.manage
        $this->actingAs($this->cashierA, 'merchant')
            ->postJson('/api/sales/vouchers', [
                'name' => 'Voucher Harian',
                'code_type' => 'public_single',
                'public_code' => 'HEMAT15',
                'promo_type' => 'order_discount',
                'discount_type' => 'percentage',
                'discount_value' => 15,
            ])
            ->assertStatus(403);

        // 422 missing public_code for public_single
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/sales/vouchers', [
                'name' => 'Tanpa Kode',
                'code_type' => 'public_single',
                'promo_type' => 'order_discount',
                'discount_type' => 'fixed',
                'discount_value' => 10000,
            ])
            ->assertStatus(422);

        // 201 owner creates public_single voucher
        $pubRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/sales/vouchers', [
                'name' => 'Voucher Hemat 20%',
                'code_type' => 'public_single',
                'public_code' => 'hemat20',
                'promo_type' => 'order_discount',
                'discount_type' => 'percentage',
                'discount_value' => 20,
                'max_discount_amount' => 50000,
                'min_order_amount' => 50000,
                'total_quota' => 100,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.public_code', 'HEMAT20');

        $pubId = (int) $pubRes->json('data.id');

        // Internal promotion (trigger_mode=voucher_only) MUST NOT clutter GET /api/sales/promotions
        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/sales/promotions')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // 201 owner creates unique_batch voucher with 5 codes
        $batchRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/sales/vouchers', [
                'name' => 'Voucher VIP Grand Opening',
                'code_type' => 'unique_batch',
                'code_prefix' => 'VIP',
                'generate_count' => 5,
                'promo_type' => 'order_discount',
                'discount_type' => 'fixed',
                'discount_value' => 15000,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.total_codes_count', 5)
            ->assertJsonPath('data.available_codes_count', 5);

        $batchId = (int) $batchRes->json('data.id');

        // List codes + generate +3 more + void 1 code + export CSV
        $codesRes = $this->actingAs($this->ownerA, 'merchant')
            ->getJson("/api/sales/vouchers/{$batchId}/codes")
            ->assertStatus(200)
            ->assertJsonCount(5, 'data');

        $firstCodeId = (int) $codesRes->json('data.0.id');

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson("/api/sales/vouchers/{$batchId}/codes/generate", ['count' => 3])
            ->assertStatus(201)
            ->assertJsonPath('data.generated_count', 3)
            ->assertJsonPath('data.total_codes_count', 8);

        $this->actingAs($this->ownerA, 'merchant')
            ->patchJson("/api/sales/vouchers/{$batchId}/codes/{$firstCodeId}/void")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'voided');

        $csvRes = $this->actingAs($this->ownerA, 'merchant')
            ->get("/api/sales/vouchers/{$batchId}/codes/export")
            ->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('Content-Type'));
        $this->assertStringContainsString('Kode Voucher,Status', (string) $csvRes->getContent());
        $this->assertStringContainsString('VIP-', (string) $csvRes->getContent());

        // Cross-merchant isolation -> 404
        $this->actingAs($this->ownerB, 'merchant')
            ->getJson("/api/sales/vouchers/{$pubId}")
            ->assertStatus(404);
        $this->actingAs($this->ownerB, 'merchant')
            ->getJson("/api/sales/vouchers/{$batchId}/codes")
            ->assertStatus(404);
        $this->actingAs($this->ownerB, 'merchant')
            ->deleteJson("/api/sales/vouchers/{$pubId}")
            ->assertStatus(404);

        // Module entitlement revoked -> 403 MODULE_NOT_ENTITLED
        DB::table('merchant_modules')
            ->where('merchant_id', 1)
            ->where('module_id', 1)
            ->update(['is_active' => false]);
        Cache::flush();

        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/sales/vouchers')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    public function test_voucher_preview_validation_stacking_and_pre_tax_pro_rata(): void
    {
        MerchantContext::set($this->merchantA);
        Auth::guard('merchant')->login($this->ownerA);

        // Promo otomatis 10% pada Kopi (Rp 30.000 -> Rp 3.000)
        $this->promotionService->create([
            'code' => 'AUTOKOPI10',
            'name' => 'Auto Kopi 10%',
            'promo_type' => 'item_discount',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'targets' => [
                ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 1],
            ],
        ]);

        // Voucher nota non-stacking Rp 20.000 min belanja Rp 50.000
        $this->voucherService->create([
            'name' => 'Voucher 20rb',
            'code_type' => 'public_single',
            'public_code' => 'V20K',
            'promo_type' => 'order_discount',
            'discount_type' => 'fixed',
            'discount_value' => 20000,
            'min_order_amount' => 50000,
            'allow_promo_stacking' => false,
        ]);

        // Voucher item stackable 50% pada Pastry (taxable 10%)
        $this->voucherService->create([
            'name' => 'Voucher Pastry 50%',
            'code_type' => 'public_single',
            'public_code' => 'PASTRY50',
            'promo_type' => 'item_discount',
            'discount_type' => 'percentage',
            'discount_value' => 50,
            'allow_promo_stacking' => true,
            'targets' => [
                ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 2],
            ],
        ]);

        // 1. Kode tidak dikenal pada preview -> 200 dengan voucher_feedback.valid = false
        $evalUnknown = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/sales/pricing/evaluate', [
                'branch_id' => 1,
                'voucher_code' => 'TIDAKADA',
                'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.voucher_feedback.valid', false);
        $this->assertStringContainsString('tidak ditemukan', (string) $evalUnknown->json('data.voucher_feedback.message'));

        // 2. Min belanja belum cukup (Latte Rp 30.000 < Rp 50.000) -> feedback invalid, TAPI promo otomatis 10% tetap aktif!
        MerchantContext::set($this->merchantA);
        $evalUnderMin = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'voucher_code' => 'V20K',
            'enforce_voucher' => false,
            'raw_items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
        ]);
        $this->assertFalse($evalUnderMin['voucher_feedback']['valid']);
        $this->assertEquals(3000.0, $evalUnderMin['promo_discount_amount']);
        $this->assertEquals(0.0, $evalUnderMin['voucher_discount_amount']);

        // 3. Min belanja tercapai (2x Croissant Taxable 10% = Rp 100.000) + Voucher Rp 20.000 ->
        //    DPP setelah voucher = Rp 80.000, Pajak 10% = Rp 8.000, Grand Total = Rp 88.000 (DEC-13 Pre-Tax Pro-Rata!)
        $evalTax = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'voucher_code' => 'V20K',
            'enforce_voucher' => true,
            'raw_items' => [['product_variant_unit_id' => 2, 'quantity' => 2]], // 2 x 50.000 = 100.000, tax 10%
        ]);
        $this->assertTrue($evalTax['voucher_feedback']['valid']);
        $this->assertEquals(20000.0, $evalTax['voucher_discount_amount']);
        $this->assertEquals(20000.0, $evalTax['lines'][0]['order_discount_allocated']);
        $this->assertEquals(8000.0, $evalTax['tax_amount']);
        $this->assertEquals(88000.0, $evalTax['grand_total']);

        // 4. Non-stacking voucher V20K menggantikan promo otomatis AUTOKOPI10 (Latte 2x = Rp 60.000 -> promo 6rb dilewati, voucher 20rb dipakai!)
        $evalNonStack = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'voucher_code' => 'V20K',
            'enforce_voucher' => true,
            'raw_items' => [['product_variant_unit_id' => 1, 'quantity' => 2]],
        ]);
        $this->assertEquals(0.0, $evalNonStack['promo_discount_amount']);
        $this->assertEquals(20000.0, $evalNonStack['voucher_discount_amount']);
        $this->assertEquals(40000.0, $evalNonStack['grand_total']);

        // 5. Stackable voucher PASTRY50 digabung dengan promo otomatis AUTOKOPI10
        $evalStack = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'voucher_code' => 'PASTRY50',
            'enforce_voucher' => true,
            'raw_items' => [
                ['product_variant_unit_id' => 1, 'quantity' => 1], // Latte 30k -> Auto 10% = 3k
                ['product_variant_unit_id' => 2, 'quantity' => 1], // Croissant 50k (tax 10%) -> Voucher 50% = 25k, tax 2.5k
            ],
        ]);
        $this->assertEquals(3000.0, $evalStack['promo_discount_amount']);
        $this->assertEquals(25000.0, $evalStack['voucher_discount_amount']);
        $this->assertEquals(2500.0, $evalStack['tax_amount']);
        $this->assertEquals(54500.0, $evalStack['grand_total']);
    }

    public function test_unique_code_atomic_redemption_anti_double_spend_customer_limit_and_void_reversal(): void
    {
        MerchantContext::set($this->merchantA);
        Auth::guard('merchant')->login($this->ownerA);

        $batchVoucher = $this->voucherService->create([
            'name' => 'Kupon Sekali Pakai 10rb',
            'code_type' => 'unique_batch',
            'code_prefix' => 'ONE',
            'generate_count' => 2,
            'promo_type' => 'order_discount',
            'discount_type' => 'fixed',
            'discount_value' => 10000,
        ]);

        /** @var VoucherCode $uniqueCode */
        $uniqueCode = VoucherCode::query()->where('voucher_id', $batchVoucher->id)->firstOrFail();
        $shift = $this->shiftService->open(['branch_id' => 1, 'opening_cash' => 100000]);

        // 1. Checkout memakai kode unik -> berhasil, used_count=1, status=redeemed
        $tx1 = $this->txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => $shift->id,
            'voucher_code' => strtolower($uniqueCode->code),
            'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]], // 30k - 10k = 20k
            'payments' => [['payment_method' => 'cash', 'amount' => 20000]],
        ]);
        $this->assertEquals(10000.0, (float) $tx1->discount_amount);
        $this->assertEquals(20000.0, (float) $tx1->grand_total);
        $this->assertSame(1, (int) Voucher::query()->findOrFail($batchVoucher->id)->used_count);
        $this->assertSame(VoucherCodeStatus::Redeemed, $uniqueCode->fresh()->status);

        $audit = SalesTransactionDiscount::query()->where('sales_transaction_id', $tx1->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame(TransactionDiscountSource::Voucher, $audit->source_type);
        $this->assertSame($uniqueCode->code, $audit->source_code);

        // 2. Memakai kode unik yang sama lagi -> DITOLAK (422)
        try {
            $this->txService->create([
                'branch_id' => 1,
                'cashier_shift_id' => $shift->id,
                'voucher_code' => $uniqueCode->code,
                'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
                'payments' => [['payment_method' => 'cash', 'amount' => 20000]],
            ]);
            $this->fail('Kode unik yang sudah dipakai harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('voucher_code', $e->errors());
        }

        // 3. Void Transaksi 1 -> kuota & status kode unik pulih ke available!
        $this->txService->void($tx1->id, 'Pelanggan batal');
        $this->assertSame(0, (int) Voucher::query()->findOrFail($batchVoucher->id)->used_count);
        $this->assertSame(VoucherCodeStatus::Available, $uniqueCode->fresh()->status);
        $redemption = VoucherRedemption::query()->where('sales_transaction_id', $tx1->id)->firstOrFail();
        $this->assertSame(VoucherRedemptionStatus::Restored, $redemption->status);

        // 4. Kode unik bisa dipakai lagi setelah void!
        $tx2 = $this->txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => $shift->id,
            'voucher_code' => $uniqueCode->code,
            'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 20000]],
        ]);
        $this->assertEquals(10000.0, (float) $tx2->discount_amount);
        $this->assertSame(VoucherCodeStatus::Redeemed, $uniqueCode->fresh()->status);

        // 5. Per-customer limit = 1 pada public_single voucher
        $this->voucherService->create([
            'name' => 'Member Baru 5rb',
            'code_type' => 'public_single',
            'public_code' => 'NEW5K',
            'promo_type' => 'order_discount',
            'discount_type' => 'fixed',
            'discount_value' => 5000,
            'per_customer_limit' => 1,
        ]);

        // Tanpa customer_id -> ditolak
        try {
            $this->txService->create([
                'branch_id' => 1,
                'cashier_shift_id' => $shift->id,
                'voucher_code' => 'NEW5K',
                'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
                'payments' => [['payment_method' => 'cash', 'amount' => 25000]],
            ]);
            $this->fail('Voucher per_customer_limit harus mewajibkan pelanggan.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('voucher_code', $e->errors());
        }

        // Customer 1 transaksi pertama -> berhasil
        $this->txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => $shift->id,
            'customer_id' => 1,
            'voucher_code' => 'NEW5K',
            'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 25000]],
        ]);

        // Customer 1 transaksi kedua -> ditolak
        try {
            $this->txService->create([
                'branch_id' => 1,
                'cashier_shift_id' => $shift->id,
                'customer_id' => 1,
                'voucher_code' => 'NEW5K',
                'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
                'payments' => [['payment_method' => 'cash', 'amount' => 25000]],
            ]);
            $this->fail('Customer 1 sudah melebihi batas per_customer_limit.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('voucher_code', $e->errors());
        }

        // Customer 2 -> berhasil!
        $txCust2 = $this->txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => $shift->id,
            'customer_id' => 2,
            'voucher_code' => 'NEW5K',
            'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 25000]],
        ]);
        $this->assertEquals(5000.0, (float) $txCust2->discount_amount);
    }

    private function seedFixtures(): void
    {
        $now = now();
        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Cafe A', 'status' => 'active', 'industry_code' => 'cafe', 'timezone' => 'Asia/Jakarta', 'metadata' => json_encode(['inventory' => ['allow_negative_stock' => true]]), 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Cafe B', 'status' => 'active', 'industry_code' => 'cafe', 'timezone' => 'Asia/Jakarta', 'metadata' => json_encode(['inventory' => ['allow_negative_stock' => true]]), 'created_at' => $now, 'updated_at' => $now],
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

        foreach (['sales.pos.access', 'sales.view', 'sales.promotion.view', 'sales.promotion.manage', 'sales.voucher.view', 'sales.voucher.manage', 'sales.shift.manage', 'sales.void'] as $permName) {
            Permission::query()->firstOrCreate(['name' => $permName, 'guard_name' => 'merchant'], ['group' => 'sales', 'display_name' => $permName]);
        }

        setPermissionsTeamId(1);
        $ownerRoleA = Role::query()->create(['merchant_id' => 1, 'name' => 'owner', 'guard_name' => 'merchant']);
        $cashierRoleA = Role::query()->create(['merchant_id' => 1, 'name' => 'cashier', 'guard_name' => 'merchant']);
        $cashierRoleA->givePermissionTo(['sales.pos.access', 'sales.view']);
        $this->ownerA->assignRole($ownerRoleA);
        $this->cashierA->assignRole($cashierRoleA);

        setPermissionsTeamId(2);
        $ownerRoleB = Role::query()->create(['merchant_id' => 2, 'name' => 'owner', 'guard_name' => 'merchant']);
        $this->ownerB->assignRole($ownerRoleB);
        setPermissionsTeamId(1);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Outlet A', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Outlet B', 'is_active' => true],
        ]);
        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang A', 'primary_warehouse_id' => 1, 'is_main' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Cabang B', 'primary_warehouse_id' => 2, 'is_main' => true, 'is_active' => true],
        ]);
        DB::table('customers')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'CUST-1', 'name' => 'Budi', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'code' => 'CUST-2', 'name' => 'Siti', 'is_active' => true],
        ]);
        DB::table('categories')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi', 'is_active' => true],
            ['id' => 2, 'merchant_id' => null, 'name' => 'Pastry', 'is_active' => true],
        ]);
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Pcs', 'code' => 'PCS'],
        ]);
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Caffe Latte', 'track_stock' => false, 'can_be_sold' => true, 'is_taxable' => false, 'tax_rate' => 0, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Butter Croissant', 'track_stock' => false, 'can_be_sold' => true, 'is_taxable' => true, 'tax_rate' => 10, 'is_active' => true],
        ]);
        DB::table('product_categories')->insert([
            ['product_id' => 1, 'category_id' => 1],
            ['product_id' => 2, 'category_id' => 2],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Regular', 'sku' => 'LAT-01', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'name' => 'Regular', 'sku' => 'CRS-01', 'is_active' => true],
        ]);
        DB::table('product_variant_units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 10000, 'default_price' => 30000, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_variant_id' => 2, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 20000, 'default_price' => 50000, 'is_active' => true],
        ]);
        DB::table('branch_active_products')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 1],
            ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 2],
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
            $table->string('timezone')->default('Asia/Jakarta');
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
            $table->string('status')->default('active');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email')->unique();
            $table->string('password');
            $table->string('pos_pin')->nullable();
            $table->boolean('pos_pin_enabled')->default(false);
            $table->unsignedSmallInteger('pos_pin_failed_attempts')->default(0);
            $table->timestamp('pos_pin_locked_until')->nullable();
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

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->string('name');
            $table->boolean('track_stock')->default(false);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('is_taxable')->default(false);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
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

        Schema::create('sales_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('doc_type', 20);
            $table->string('period', 20);
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();
            $table->unique(['merchant_id', 'doc_type', 'period']);
        });

        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('opened_by')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->string('shift_number');
            $table->string('status')->default('open');
            $table->decimal('opening_cash', 15, 2)->default(0);
            $table->decimal('expected_cash', 15, 2)->nullable();
            $table->decimal('actual_cash', 15, 2)->nullable();
            $table->decimal('cash_difference', 15, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cashier_shift_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('cashier_shift_id');
            $table->string('type')->default('cash_in');
            $table->decimal('amount', 15, 2)->default(0);
            $table->text('notes')->nullable();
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
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->string('sales_channel')->nullable();
            $table->string('channel_order_ref')->nullable();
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
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->text('void_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->string('product_name');
            $table->string('variant_name')->nullable();
            $table->string('sku')->nullable();
            $table->string('unit_name');
            $table->string('unit_code')->nullable();
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->decimal('quantity', 15, 4)->default(1);
            $table->decimal('base_quantity', 15, 4)->default(1);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('modifiers_total', 15, 2)->default(0);
            $table->decimal('unit_cost', 15, 2)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->string('discount_type')->default('none');
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('order_discount_allocated', 15, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('unit_cost', 15, 2)->default(0);
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->string('payment_method');
            $table->string('payment_method_name')->nullable();
            $table->unsignedBigInteger('cash_bank_account_id')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('mdr_rate', 5, 2)->default(0);
            $table->decimal('fee_amount', 15, 2)->default(0);
            $table->string('reference_number')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        (require base_path('Modules/Sales/database/migrations/2026_12_25_100000_create_sales_discounts_and_audit_tables.php'))->up();
        (require base_path('Modules/Sales/database/migrations/2026_12_25_110000_create_promotions_tables.php'))->up();
        (require base_path('Modules/Sales/database/migrations/2026_12_25_120000_create_vouchers_tables.php'))->up();
    }
}
