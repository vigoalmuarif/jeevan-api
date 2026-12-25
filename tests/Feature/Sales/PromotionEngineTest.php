<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Enums\TransactionDiscountSource;
use Modules\Sales\Models\Promotion;
use Modules\Sales\Models\SalesTransactionDiscount;
use Modules\Sales\Services\CashierShiftService;
use Modules\Sales\Services\Pricing\PricingPipelineService;
use Modules\Sales\Services\PromotionService;
use Modules\Sales\Services\SalesTransactionService;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PromotionEngineTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private User $cashierA;

    private User $ownerB;

    private PromotionService $promotionService;

    private PricingPipelineService $pricingPipeline;

    private SalesTransactionService $txService;

    private CashierShiftService $shiftService;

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

        $this->promotionService = app(PromotionService::class);
        $this->pricingPipeline = app(PricingPipelineService::class);
        $this->txService = app(SalesTransactionService::class);
        $this->shiftService = app(CashierShiftService::class);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        Cache::flush();
        Auth::guard('merchant')->logout();
        parent::tearDown();
    }

    public function test_http_crud_enforces_auth_permissions_validation_tenant_isolation_and_module_entitlement(): void
    {
        // 401 unauthenticated
        $this->getJson('/api/sales/promotions')->assertStatus(401);

        // 403 cashier without sales.promotion.manage
        $this->actingAs($this->cashierA, 'merchant')
            ->postJson('/api/sales/promotions', [
                'code' => 'HAPPY20',
                'name' => 'Happy Hour 20%',
                'promo_type' => 'item_discount',
                'discount_type' => 'percentage',
                'discount_value' => 20,
            ])
            ->assertStatus(403);

        // 422 invalid BXGY rules
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/sales/promotions', [
                'code' => 'BADBXGY',
                'name' => 'Bad BXGY',
                'promo_type' => 'bxgy',
                'rules' => ['buy_qty' => 0, 'get_qty' => 1],
            ])
            ->assertStatus(422);

        // 201 owner creates promotion
        $res = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/sales/promotions', [
                'code' => 'happy20',
                'name' => 'Happy Hour Kopi 20%',
                'promo_type' => 'item_discount',
                'discount_type' => 'percentage',
                'discount_value' => 20,
                'active_days' => [1, 2, 3, 4, 5],
                'active_time_start' => '14:00',
                'active_time_end' => '17:00',
                'scopes' => [
                    ['scope_type' => 'price_list', 'scope_value' => '1', 'mode' => 'exclude'],
                ],
                'targets' => [
                    ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 1],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'HAPPY20');

        $promoId = (int) $res->json('data.id');

        // Options endpoint (lightweight: branches & price_lists) + lazy searchTargets endpoint
        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/sales/promotions/options')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.branches')
            ->assertJsonCount(1, 'data.price_lists');

        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/sales/promotions/targets/search?type=product&search=LAT-01')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Caffe Latte')
            ->assertJsonPath('data.0.subtitle', 'LAT-01');

        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/sales/promotions/targets/search?type=category&search=kopi')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Kopi');

        // Global category & global brand (merchant_id = NULL) must be searchable & selectable;
        // private category/brand belonging to another merchant must NOT leak.
        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/sales/promotions/targets/search?type=category')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data') // Kopi, Pastry (merchant 1) + Minuman Global (global) — NOT Private B
            ->assertJsonMissing(['name' => 'Private B']);

        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/sales/promotions/targets/search?type=brand')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data') // House Roast (merchant 1) + Brand Global (global) — NOT Brand B
            ->assertJsonMissing(['name' => 'Brand B']);

        // Owner A can create a promotion targeting a global category & global brand and target_name hydrates
        $globalPromoRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/sales/promotions', [
                'code' => 'GLOBAL10',
                'name' => 'Promo Kategori & Brand Global',
                'promo_type' => 'item_discount',
                'discount_type' => 'percentage',
                'discount_value' => 10,
                'targets' => [
                    ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 3],
                    ['role' => 'buy_condition', 'target_type' => 'brand', 'target_id' => 2],
                ],
            ])
            ->assertStatus(201);
        $globalTargetNames = collect($globalPromoRes->json('data.targets'))->pluck('target_name')->sort()->values()->all();
        $this->assertSame(['Brand Global', 'Minuman Global'], $globalTargetNames);

        // Owner A cannot target another merchant's private category -> 422
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/sales/promotions', [
                'code' => 'CROSSCAT',
                'name' => 'Cross Tenant Category',
                'promo_type' => 'item_discount',
                'discount_type' => 'percentage',
                'discount_value' => 10,
                'targets' => [
                    ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 4],
                ],
            ])
            ->assertStatus(422);

        // Verify target_name hydrated on show()
        $this->actingAs($this->ownerA, 'merchant')
            ->getJson("/api/sales/promotions/{$promoId}")
            ->assertStatus(200)
            ->assertJsonPath('data.targets.0.target_name', 'Kopi');

        // Cross-merchant isolation -> 404
        $this->actingAs($this->ownerB, 'merchant')
            ->getJson("/api/sales/promotions/{$promoId}")
            ->assertStatus(404);

        $this->actingAs($this->ownerB, 'merchant')
            ->deleteJson("/api/sales/promotions/{$promoId}")
            ->assertStatus(404);

        // Module disabled -> 403 MODULE_NOT_ENTITLED
        DB::table('merchant_modules')->where('merchant_id', 1)->where('module_id', 1)->update(['is_active' => false]);
        Cache::flush();

        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/sales/promotions')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    public function test_happy_hour_timezone_schedule_category_target_and_price_list_exclusion(): void
    {
        MerchantContext::set($this->merchantA);
        Auth::guard('merchant')->login($this->ownerA);

        // Happy Hour Senin-Jumat 14:00-17:00 WIB (Asia/Jakarta = UTC+7), khusus kategori Kopi (id=1),
        // mengecualikan Price List GoFood (id=1).
        $this->promotionService->create([
            'code' => 'HHKOPI',
            'name' => 'Happy Hour Kopi 20%',
            'promo_type' => 'item_discount',
            'discount_type' => 'percentage',
            'discount_value' => 20,
            'max_discount_amount' => 15000,
            'active_days' => [1, 2, 3, 4, 5],
            'active_time_start' => '14:00',
            'active_time_end' => '17:00',
            'scopes' => [
                ['scope_type' => 'price_list', 'scope_value' => '1', 'mode' => 'exclude'],
            ],
            'targets' => [
                ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 1],
            ],
        ]);

        // Rabu 08:00 UTC = Rabu 15:00 WIB -> AKTIF!
        $inWindowUtc = Carbon::parse('2026-12-23 08:00:00', 'UTC');
        // Rabu 11:00 UTC = Rabu 18:00 WIB -> DI LUAR JAM!
        $outOfWindowUtc = Carbon::parse('2026-12-23 11:00:00', 'UTC');
        // Sabtu 08:00 UTC = Sabtu 15:00 WIB -> DI LUAR HARI!
        $weekendUtc = Carbon::parse('2026-12-26 08:00:00', 'UTC');

        // 1. Inside Happy Hour, harga standar -> Kopi Rp30.000 diskon 20% = Rp6.000; Croissant (kat 2) tidak diskon
        $evalIn = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [
                ['product_variant_unit_id' => 1, 'quantity' => 1], // Latte Rp30.000 (Kat Kopi)
                ['product_variant_unit_id' => 3, 'quantity' => 1], // Croissant Rp20.000 (Kat Pastry)
            ],
            'order_type' => SalesOrderType::DineIn,
            'evaluated_at' => $inWindowUtc,
            'discount_policy' => ['max_cashier_discount_percent' => 5], // Promo otomatis TIDAK boleh memicu PIN kasir!
            'acting_user' => $this->cashierA,
        ]);

        $this->assertEquals(6000.0, $evalIn['promo_discount_amount']);
        $this->assertEquals(6000.0, $evalIn['lines'][0]['promo_discount_amount']);
        $this->assertEquals(0.0, $evalIn['lines'][1]['promo_discount_amount']);
        $this->assertEquals(44000.0, $evalIn['grand_total']);
        $this->assertFalse($evalIn['requires_supervisor_pin']);

        // 1b. Naive starts_at/ends_at dari DatePicker (tanpa offset) ditafsirkan pada timezone merchant (Asia/Jakarta),
        // sehingga promo mulai "2026-12-25T00:00:00" SUDAH aktif pukul 04:00 WIB (2026-12-24 21:00 UTC)!
        $this->promotionService->create([
            'code' => 'DAWN10',
            'name' => 'Promo Subuh 10%',
            'promo_type' => 'item_discount',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'starts_at' => '2026-12-25T00:00:00',
            'ends_at' => '2026-12-25T23:59:59',
            'targets' => [
                ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 2],
            ],
        ]);
        $earlyMorningWibUtc = Carbon::parse('2026-12-24 21:00:00', 'UTC'); // = 2026-12-25 04:00 WIB
        $evalDawn = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [
                ['product_variant_unit_id' => 3, 'quantity' => 1], // Croissant Rp20.000 (Kat 2)
            ],
            'evaluated_at' => $earlyMorningWibUtc,
        ]);
        $this->assertEquals(2000.0, $evalDawn['promo_discount_amount']);
        $this->assertEquals(18000.0, $evalDawn['grand_total']);

        // 2. Inside Happy Hour, tapi pakai Price List GoFood (id=1) -> DIKECUALIKAN!
        $evalGoFood = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'price_list_id' => 1,
            'raw_items' => [
                ['product_variant_unit_id' => 1, 'quantity' => 1],
            ],
            'order_type' => SalesOrderType::Delivery,
            'evaluated_at' => $inWindowUtc,
        ]);
        $this->assertEquals(0.0, $evalGoFood['promo_discount_amount']);

        // 3. Outside Happy Hour (18:00 WIB) & Weekend (Sabtu) -> TIDAK AKTIF!
        $evalOut = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
            'evaluated_at' => $outOfWindowUtc,
        ]);
        $this->assertEquals(0.0, $evalOut['promo_discount_amount']);

        $evalWeekend = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
            'evaluated_at' => $weekendUtc,
        ]);
        $this->assertEquals(0.0, $evalWeekend['promo_discount_amount']);
    }

    public function test_bxgy_same_pool_discounts_cheapest_item_and_cross_pool_rewards_target_item(): void
    {
        MerchantContext::set($this->merchantA);
        Auth::guard('merchant')->login($this->ownerA);

        // Same-pool: Beli 2 Kopi Gratis 1 Kopi Termurah
        $samePool = $this->promotionService->create([
            'code' => 'B2G1KOPI',
            'name' => 'Beli 2 Gratis 1 Kopi',
            'promo_type' => 'bxgy',
            'rules' => ['buy_qty' => 2, 'get_qty' => 1, 'get_discount_percent' => 100],
            'targets' => [
                ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 1],
            ],
        ]);

        // 2 Latte (@30.000) + 1 Americano (@22.000) -> 1 Americano (22.000, termurah) gratis!
        $eval = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [
                ['product_variant_unit_id' => 1, 'quantity' => 2], // Latte 30k x 2 = 60k
                ['product_variant_unit_id' => 2, 'quantity' => 1], // Americano 22k x 1 = 22k
            ],
        ]);

        $this->assertEquals(22000.0, $eval['promo_discount_amount']);
        $this->assertEquals(0.0, $eval['lines'][0]['promo_discount_amount']);
        $this->assertEquals(22000.0, $eval['lines'][1]['promo_discount_amount']);
        $this->assertEquals(60000.0, $eval['grand_total']);

        // Nonaktifkan same-pool, uji cross-pool: Beli 2 Kopi -> Croissant 50%
        $this->promotionService->update($samePool->id, ['is_active' => false]);
        $this->promotionService->create([
            'code' => 'KOPIPASTRY',
            'name' => 'Beli 2 Kopi Croissant 50%',
            'promo_type' => 'bxgy',
            'rules' => ['buy_qty' => 2, 'get_qty' => 1, 'get_discount_percent' => 50],
            'targets' => [
                ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 1],
                ['role' => 'get_reward', 'target_type' => 'product', 'target_id' => 3],
            ],
        ]);

        // 2 Latte + 1 Croissant (20.000) -> Croissant diskon 50% = 10.000
        $evalCross = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [
                ['product_variant_unit_id' => 1, 'quantity' => 2],
                ['product_variant_unit_id' => 3, 'quantity' => 1],
            ],
        ]);
        $this->assertEquals(10000.0, $evalCross['promo_discount_amount']);
        $this->assertEquals(10000.0, $evalCross['lines'][1]['promo_discount_amount']);
        $this->assertEquals(70000.0, $evalCross['grand_total']);
    }

    public function test_mix_match_bundle_price_and_best_deal_vs_stacking_resolution(): void
    {
        MerchantContext::set($this->merchantA);
        Auth::guard('merchant')->login($this->ownerA);

        // Mix & Match: 3 Pastry/Snack campur Rp45.000 (harga normal Croissant 20k x 3 = 60k -> hemat 15k)
        $this->promotionService->create([
            'code' => 'MIX3PASTRY',
            'name' => '3 Pastry Cuma 45rb',
            'promo_type' => 'mix_match',
            'stacking_mode' => 'exclusive',
            'rules' => ['bundle_qty' => 3, 'bundle_price' => 45000],
            'targets' => [
                ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 2],
            ],
        ]);

        // Promo exclusive lain lebih kecil (diskon 10% pastry = 6k) -> MIX3PASTRY (15k) harus menang!
        $this->promotionService->create([
            'code' => 'PASTRY10',
            'name' => 'Diskon Pastry 10%',
            'promo_type' => 'item_discount',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'stacking_mode' => 'exclusive',
            'targets' => [
                ['role' => 'buy_condition', 'target_type' => 'category', 'target_id' => 2],
            ],
        ]);

        // Order promo stackable + upsell hint test
        $this->promotionService->create([
            'code' => 'MIN100K',
            'name' => 'Hemat 15rb Min 100rb',
            'promo_type' => 'order_discount',
            'discount_type' => 'fixed',
            'discount_value' => 15000,
            'min_order_amount' => 100000,
            'stacking_mode' => 'exclusive',
        ]);

        // 3 Croissant (60k) -> MIX3PASTRY menang (hemat 15k -> net 45k), belum capai 100k
        $eval = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [
                ['product_variant_unit_id' => 3, 'quantity' => 3], // 60k
            ],
        ]);
        $this->assertEquals(15000.0, $eval['promo_discount_amount']);
        $this->assertEquals(45000.0, $eval['grand_total']);
        $this->assertSame('MIX3PASTRY', $eval['applied_discounts'][0]['source_code']);

        // Tambah 1 Latte (30k) -> total net 75k (>= 50% dari 100k) -> muncul upsell hint untuk MIN100K!
        $evalHint = $this->pricingPipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [
                ['product_variant_unit_id' => 3, 'quantity' => 3],
                ['product_variant_unit_id' => 1, 'quantity' => 1],
            ],
        ]);
        $this->assertNotEmpty($evalHint['promo_hints']);
        $this->assertStringContainsString('Hemat 15rb Min 100rb', $evalHint['promo_hints'][0]);
    }

    public function test_quota_increments_atomically_on_checkout_blocks_exhausted_and_restores_on_void(): void
    {
        MerchantContext::set($this->merchantA);
        Auth::guard('merchant')->login($this->ownerA);

        $promo = $this->promotionService->create([
            'code' => 'FLASH10K',
            'name' => 'Flash Sale 10rb (Kuota 1)',
            'promo_type' => 'order_discount',
            'discount_type' => 'fixed',
            'discount_value' => 10000,
            'min_order_amount' => 20000,
            'max_uses_total' => 1,
        ]);

        $shift = $this->shiftService->open(['branch_id' => 1, 'opening_cash' => 100000]);

        // Transaksi 1 -> mendapat promo Rp10.000, used_count menjadi 1
        $tx1 = $this->txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => $shift->id,
            'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]], // 30k
            'payments' => [['payment_method' => 'cash', 'amount' => 20000]],
        ]);
        $this->assertEquals(10000.0, (float) $tx1->discount_amount);
        $this->assertEquals(20000.0, (float) $tx1->grand_total);
        $this->assertSame(1, (int) Promotion::query()->findOrFail($promo->id)->used_count);

        $audit = SalesTransactionDiscount::query()->where('sales_transaction_id', $tx1->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame(TransactionDiscountSource::Promotion, $audit->source_type);
        $this->assertSame('FLASH10K', $audit->source_code);

        // Transaksi 2 -> kuota habis (1/1), tidak lagi mendapat promo
        $tx2 = $this->txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => $shift->id,
            'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]], // 30k
            'payments' => [['payment_method' => 'cash', 'amount' => 30000]],
        ]);
        $this->assertEquals(0.0, (float) $tx2->discount_amount);
        $this->assertEquals(30000.0, (float) $tx2->grand_total);

        // Void Transaksi 1 -> used_count kembali ke 0, promo tersedia lagi!
        $this->txService->void($tx1->id, 'Pelanggan batal pesan');
        $this->assertSame(0, (int) Promotion::query()->findOrFail($promo->id)->used_count);

        $tx3 = $this->txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => $shift->id,
            'items' => [['product_variant_unit_id' => 1, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => 20000]],
        ]);
        $this->assertEquals(10000.0, (float) $tx3->discount_amount);
        $this->assertSame(1, (int) Promotion::query()->findOrFail($promo->id)->used_count);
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

        foreach (['sales.pos.access', 'sales.view', 'sales.promotion.view', 'sales.promotion.manage', 'sales.shift.manage', 'sales.void'] as $permName) {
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
        DB::table('price_lists')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'GOFOOD', 'name' => 'GoFood', 'default_markup_percent' => 20, 'is_active' => true],
        ]);
        DB::table('categories')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Pastry', 'is_active' => true],
            ['id' => 3, 'merchant_id' => null, 'name' => 'Minuman Global', 'is_active' => true],
            ['id' => 4, 'merchant_id' => 2, 'name' => 'Private B', 'is_active' => true],
        ]);
        DB::table('brands')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'House Roast', 'is_active' => true],
            ['id' => 2, 'merchant_id' => null, 'name' => 'Brand Global', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Brand B', 'is_active' => true],
        ]);
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cup', 'code' => 'CUP'],
        ]);
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'brand_id' => 1, 'name' => 'Caffe Latte', 'track_stock' => false, 'can_be_sold' => true, 'is_taxable' => false, 'tax_rate' => 0, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'brand_id' => 1, 'name' => 'Americano', 'track_stock' => false, 'can_be_sold' => true, 'is_taxable' => false, 'tax_rate' => 0, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'brand_id' => null, 'name' => 'Butter Croissant', 'track_stock' => false, 'can_be_sold' => true, 'is_taxable' => false, 'tax_rate' => 0, 'is_active' => true],
        ]);
        DB::table('product_categories')->insert([
            ['product_id' => 1, 'category_id' => 1],
            ['product_id' => 2, 'category_id' => 1],
            ['product_id' => 3, 'category_id' => 2],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Regular', 'sku' => 'LAT-01', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'name' => 'Regular', 'sku' => 'AMR-01', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'product_id' => 3, 'name' => 'Regular', 'sku' => 'CRS-01', 'is_active' => true],
        ]);
        DB::table('product_variant_units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 10000, 'default_price' => 30000, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_variant_id' => 2, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 7000, 'default_price' => 22000, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'product_variant_id' => 3, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 8000, 'default_price' => 20000, 'is_active' => true],
        ]);
        DB::table('branch_active_products')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 1],
            ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 2],
            ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 3],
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

        Schema::create('price_lists', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->decimal('default_markup_percent', 8, 2)->nullable();
            $table->boolean('is_active')->default(true);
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

        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->string('mutation_type');
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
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
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->string('sales_channel')->nullable();
            $table->string('channel_order_ref')->nullable();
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

        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code', 50);
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('promo_type', 30);
            $table->string('trigger_mode', 20)->default('automatic');
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('max_discount_amount', 15, 2)->nullable();
            $table->decimal('min_order_amount', 15, 2)->nullable();
            $table->decimal('min_order_qty', 15, 4)->nullable();
            $table->json('rules')->nullable();
            $table->integer('priority')->default(10);
            $table->string('stacking_mode', 20)->default('exclusive');
            $table->boolean('allow_manual_discount_stacking')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->json('active_days')->nullable();
            $table->string('active_time_start', 5)->nullable();
            $table->string('active_time_end', 5)->nullable();
            $table->unsignedInteger('max_uses_total')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->unsignedInteger('max_uses_per_customer')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('promotion_scopes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('promotion_id');
            $table->string('scope_type', 30);
            $table->string('scope_value', 60);
            $table->string('mode', 10)->default('include');
            $table->timestamps();
        });

        Schema::create('promotion_targets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('promotion_id');
            $table->string('role', 20)->default('buy_condition');
            $table->string('target_type', 30);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->timestamps();
        });
    }
}
