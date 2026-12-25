<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Enums\MutationType;
use Modules\Inventory\Services\StockService;
use Modules\Merchant\Models\Merchant;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Product\Services\ProductRecipeService;
use Modules\Sales\Services\KitchenDisplayService;
use Modules\Sales\Services\PosCatalogService;
use Modules\Sales\Services\Pricing\PricingPipelineService;
use Modules\Sales\Services\SalesReturnService;
use Modules\Sales\Services\SalesTransactionService;
use Modules\User\Models\User;
use Tests\TestCase;

class ProductBundleComboTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private User $staffNoPermA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        Cache::flush();
        parent::tearDown();
    }

    public function test_bundle_crud_permissions_cross_merchant_isolation_and_anti_recursion(): void
    {
        // 401 unauthenticated
        $this->getJson('/api/bundles')->assertStatus(401);

        // 403 staff without product.create
        $this->actingAs($this->staffNoPermA, 'merchant')
            ->postJson('/api/bundles', [
                'name' => 'Paket Unauthorized',
                'sku' => 'PKT-NO',
                'bundle_type' => 'fixed',
                'pricing_mode' => 'fixed_price',
                'price' => 50000,
                'items' => [
                    ['product_variant_unit_id' => 101, 'quantity' => 1],
                ],
            ])
            ->assertStatus(403);

        // 422 missing items on fixed bundle
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/bundles', [
                'name' => 'Paket Kosong',
                'sku' => 'PKT-EMPTY',
                'bundle_type' => 'fixed',
                'pricing_mode' => 'fixed_price',
                'price' => 50000,
                'items' => [],
            ])
            ->assertStatus(422);

        // 201 Create Fixed Bundle (Paket Lebaran: 1 Botol Sirup + 2 Kg Gula + 1 Toples Kue)
        $fixedRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/bundles', [
                'name' => 'Paket Lebaran',
                'sku' => 'PKT-LEBARAN',
                'barcode' => '8999000111222',
                'description' => 'Hampers lebaran hemat',
                'bundle_type' => 'fixed',
                'pricing_mode' => 'fixed_price',
                'price' => 95000,
                'branch_ids' => [1],
                'items' => [
                    ['product_variant_unit_id' => 101, 'quantity' => 1], // Sirup (1 Botol)
                    ['product_variant_unit_id' => 102, 'quantity' => 2], // Gula (2 Kg)
                    ['product_variant_unit_id' => 103, 'quantity' => 1], // Kue (1 Toples)
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'Paket Lebaran')
            ->assertJsonPath('data.sku', 'PKT-LEBARAN')
            ->assertJsonPath('data.bundle_type', 'fixed')
            ->assertJsonPath('data.pricing_mode', 'fixed_price')
            ->assertJsonPath('data.price', 95000)
            ->assertJsonCount(3, 'data.fixed_items');

        $fixedBundleId = (int) $fixedRes->json('data.id');
        $fixedBundleProductId = (int) $fixedRes->json('data.product_id');
        $fixedBundleVariantUnitId = (int) $fixedRes->json('data.product_variant_unit_id');

        // Backing product must have track_stock = false & can_be_sold = true, and be active on branch 1
        $backingProduct = DB::table('products')->where('id', $fixedBundleProductId)->first();
        $this->assertNotNull($backingProduct);
        $this->assertFalse((bool) $backingProduct->track_stock);
        $this->assertTrue((bool) $backingProduct->can_be_sold);
        $this->assertTrue(
            DB::table('branch_active_products')
                ->where('merchant_id', 1)
                ->where('branch_id', 1)
                ->where('product_variant_id', (int) $fixedRes->json('data.product_variant_id'))
                ->exists()
        );

        // Component search MUST exclude bundle products (anti-recursion)
        $searchRes = $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/bundles/component-search?search=Lebaran')
            ->assertStatus(200);
        $this->assertCount(0, $searchRes->json('data'));

        // Anti-recursion: cannot include a bundle inside another bundle (422)
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/bundles', [
                'name' => 'Paket Rekursif',
                'sku' => 'PKT-REC',
                'bundle_type' => 'fixed',
                'pricing_mode' => 'fixed_price',
                'price' => 150000,
                'items' => [
                    ['product_variant_unit_id' => $fixedBundleVariantUnitId, 'quantity' => 1],
                ],
            ])
            ->assertStatus(422);

        // 201 Create Configurable Bundle (Combo Hemat with 2 groups & upcharge)
        $comboRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/bundles', [
                'name' => 'Combo Hemat',
                'sku' => 'CMB-HEMAT',
                'bundle_type' => 'configurable',
                'pricing_mode' => 'sum_minus_discount',
                'discount_type' => 'percentage',
                'discount_value' => 10,
                'branch_ids' => [1],
                'groups' => [
                    [
                        'name' => 'Pilih Makanan',
                        'min_select' => 1,
                        'max_select' => 1,
                        'options' => [
                            ['product_variant_unit_id' => 201, 'quantity' => 1, 'upcharge_amount' => 0, 'is_default' => true],
                            ['product_variant_unit_id' => 202, 'quantity' => 1, 'upcharge_amount' => 5000, 'is_default' => false],
                        ],
                    ],
                    [
                        'name' => 'Pilih Minuman',
                        'min_select' => 1,
                        'max_select' => 1,
                        'options' => [
                            ['product_variant_unit_id' => 203, 'quantity' => 1, 'upcharge_amount' => 0, 'is_default' => true],
                        ],
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.bundle_type', 'configurable')
            ->assertJsonPath('data.pricing_mode', 'sum_minus_discount')
            ->assertJsonCount(2, 'data.groups');

        $comboBundleId = (int) $comboRes->json('data.id');

        // List & filter bundles
        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/bundles?bundle_type=configurable')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $comboBundleId);

        // Show & Update bundle
        $this->actingAs($this->ownerA, 'merchant')
            ->patchJson("/api/bundles/{$fixedBundleId}", [
                'name' => 'Paket Lebaran Spesial',
                'price' => 99000,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Paket Lebaran Spesial')
            ->assertJsonPath('data.price', 99000);

        // Cross-merchant isolation -> 404
        $this->actingAs($this->ownerB, 'merchant')
            ->getJson("/api/bundles/{$fixedBundleId}")
            ->assertStatus(404);
        $this->actingAs($this->ownerB, 'merchant')
            ->patchJson("/api/bundles/{$fixedBundleId}", ['name' => 'Hacked'])
            ->assertStatus(404);
        $this->actingAs($this->ownerB, 'merchant')
            ->deleteJson("/api/bundles/{$fixedBundleId}")
            ->assertStatus(404);

        // Delete bundle -> soft deletes bundle & backing product
        $this->actingAs($this->ownerA, 'merchant')
            ->deleteJson("/api/bundles/{$comboBundleId}")
            ->assertStatus(200);

        $this->actingAs($this->ownerA, 'merchant')
            ->getJson("/api/bundles/{$comboBundleId}")
            ->assertStatus(404);
    }

    public function test_retail_fixed_bundle_available_stock_sales_out_multi_unit_insufficient_stock_void_and_return(): void
    {
        MerchantContext::set($this->merchantA);
        $this->actingAs($this->ownerA, 'merchant');

        // Tambahkan satuan Pack (1 Pack = 2 Kg) untuk Gula Pasir (variant 12) guna uji multi-satuan
        DB::table('units')->insert(['id' => 7, 'merchant_id' => 1, 'name' => 'Pack 2Kg', 'code' => 'PK2', 'is_active' => true]);
        DB::table('product_variant_units')->insert([
            'id' => 104,
            'merchant_id' => 1,
            'product_variant_id' => 12,
            'unit_id' => 7,
            'conversion_value' => 2,
            'is_base' => false,
            'cost' => 28000,
            'default_price' => 36000,
            'is_active' => true,
        ]);

        // Seed stok awal di Outlet Utama (warehouse_id = 1):
        // Sirup (var 11): 10 Botol @ Rp 18.000
        // Gula  (var 12): 5 Kg     @ Rp 14.000 (1 paket butuh 1 Pack 2Kg = 2 Kg base -> max 2 paket!)
        // Kue   (var 13): 8 Toples @ Rp 30.000
        $stockService = app(StockService::class);
        DB::transaction(function () use ($stockService) {
            $stockService->recordMutation(1, 11, 10, MutationType::PurchaseReceipt->value, 18000, 'gr', 1, 'GR-01');
            $stockService->recordMutation(1, 12, 5, MutationType::PurchaseReceipt->value, 14000, 'gr', 1, 'GR-01');
            $stockService->recordMutation(1, 13, 8, MutationType::PurchaseReceipt->value, 30000, 'gr', 1, 'GR-01');
        });

        // Buat Paket Lebaran (fixed, Rp 95.000): 1 Botol Sirup + 1 Pack (2 Kg) Gula + 1 Toples Kue
        $createRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/bundles', [
                'name' => 'Paket Lebaran',
                'sku' => 'PKT-LEB-RTL',
                'bundle_type' => 'fixed',
                'pricing_mode' => 'fixed_price',
                'price' => 95000,
                'branch_ids' => [1],
                'items' => [
                    ['product_variant_unit_id' => 101, 'quantity' => 1], // Sirup (1 * 1 = 1 Botol)
                    ['product_variant_unit_id' => 104, 'quantity' => 1], // Gula (1 Pack * 2 = 2 Kg)
                    ['product_variant_unit_id' => 103, 'quantity' => 1], // Kue (1 * 1 = 1 Toples)
                ],
            ])
            ->assertStatus(201);

        $bundleVariantUnitId = (int) $createRes->json('data.product_variant_unit_id');
        $bundleVariantId = (int) $createRes->json('data.product_variant_id');
        MerchantContext::set($this->merchantA);

        // 1. Cek POS Catalog -> Paket Lebaran harus muncul dengan available_stock = min(10/1, floor(5/2), 8/1) = 2
        $catalog = app(PosCatalogService::class)->catalog(['branch_id' => 1, 'search' => 'Paket Lebaran']);
        $bundleCatalogItem = collect($catalog['data'])->firstWhere('product_variant_id', $bundleVariantId);
        $this->assertNotNull($bundleCatalogItem);
        $this->assertNotNull($bundleCatalogItem['bundle']);
        $this->assertSame('fixed', $bundleCatalogItem['bundle']['bundle_type']);
        $this->assertSame(2.0, (float) $bundleCatalogItem['bundle']['available_stock']);
        $this->assertSame(2.0, (float) $bundleCatalogItem['available_stock']);

        // 2. Uji penolakan stok kurang (coba beli 3 paket, padahal Gula hanya cukup untuk 2 paket -> butuh 6 Kg > 5 Kg)
        $txService = app(SalesTransactionService::class);
        $rejected = false;
        try {
            $txService->create([
                'branch_id' => 1,
                'cashier_shift_id' => 1,
                'status' => 'completed',
                'order_type' => 'retail',
                'items' => [
                    ['product_variant_unit_id' => $bundleVariantUnitId, 'quantity' => 3],
                ],
                'payments' => [
                    ['payment_method' => 'cash', 'amount' => 285000],
                ],
            ]);
        } catch (ValidationException $e) {
            $rejected = true;
        }
        $this->assertTrue($rejected, 'Transaksi paket wajib ditolak bila stok salah satu komponen kurang.');

        // 3. Checkout sukses: beli 2 Paket Lebaran (@ Rp 95.000 = Rp 190.000)
        //    Potong stok: Sirup -2 (sisa 8), Gula -4 (sisa 1), Kue -2 (sisa 6)
        //    COGS per paket = 18.000 + (2 * 14.000) + 30.000 = 76.000 -> 2 paket = Rp 152.000
        $tx = $txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => 1,
            'status' => 'completed',
            'order_type' => 'retail',
            'items' => [
                ['product_variant_unit_id' => $bundleVariantUnitId, 'quantity' => 2],
            ],
            'payments' => [
                ['payment_method' => 'cash', 'amount' => 190000],
            ],
        ]);

        $this->assertSame(190000.0, (float) $tx->grand_total);
        $this->assertSame(152000.0, (float) $tx->total_cogs);
        $this->assertCount(3, $tx->items->first()->components);

        $this->assertSame(8.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 11)->value('quantity'));
        $this->assertSame(1.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 12)->value('quantity'));
        $this->assertSame(6.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 13)->value('quantity'));

        // 4. Retur Penjualan parsial: retur 1 dari 2 Paket Lebaran dengan restock = true
        //    Stok kembali proporsional: Sirup +1 (9), Gula +2 (3), Kue +1 (7)
        $returnService = app(SalesReturnService::class);
        $returnables = $returnService->returnableTransactions(['branch_id' => 1]);
        $returnableItem = $returnables[0]['items'][0];
        $this->assertTrue((bool) $returnableItem['track_stock']);

        $salesReturn = $returnService->create([
            'sales_transaction_id' => $tx->id,
            'return_type' => 'refund',
            'refund_method' => 'cash',
            'reason' => 'Pelanggan kurangi jumlah parcel',
            'items' => [
                [
                    'sales_transaction_item_id' => $returnableItem['sales_transaction_item_id'],
                    'quantity' => 1,
                    'restock' => true,
                ],
            ],
        ]);

        $this->assertSame(95000.0, (float) $salesReturn->total_refund);
        $this->assertSame(76000.0, (float) $salesReturn->total_cogs_reversed);
        $this->assertSame(9.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 11)->value('quantity'));
        $this->assertSame(3.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 12)->value('quantity'));
        $this->assertSame(7.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 13)->value('quantity'));

        // 5. Void Retur Penjualan -> stok komponen kembali ditarik (Sirup 8, Gula 1, Kue 6)
        $returnService->void($salesReturn->id, 'Batal retur');
        $this->assertSame(8.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 11)->value('quantity'));
        $this->assertSame(1.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 12)->value('quantity'));
        $this->assertSame(6.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 13)->value('quantity'));

        // 6. Void Transaksi Penjualan -> seluruh stok komponen pulih 100% ke awal (Sirup 10, Gula 5, Kue 8)
        $txService->void($tx->id, 'Transaksi dibatalkan');
        $this->assertSame(10.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 11)->value('quantity'));
        $this->assertSame(5.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 12)->value('quantity'));
        $this->assertSame(8.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 13)->value('quantity'));
    }

    public function test_fnb_configurable_combo_validation_upcharge_sum_minus_discount_bom_quick_86_and_kds_routing(): void
    {
        MerchantContext::set($this->merchantA);
        $this->actingAs($this->ownerA, 'merchant');

        // Setup bahan baku + resep BOM untuk Caffe Latte (var 23): 20g Biji Kopi (@Rp 200/g = Rp 4.000)
        DB::table('units')->insert(['id' => 8, 'merchant_id' => 1, 'name' => 'Gram', 'code' => 'GR', 'is_active' => true]);
        DB::table('products')->insert([
            'id' => 90, 'merchant_id' => 1, 'type' => 'raw_material', 'name' => 'Biji Kopi', 'slug' => 'biji-kopi', 'track_stock' => true, 'can_be_sold' => false, 'is_active' => true,
        ]);
        DB::table('product_variants')->insert([
            'id' => 91, 'merchant_id' => 1, 'product_id' => 90, 'name' => null, 'sku' => 'RM-BKP', 'is_default' => true, 'is_active' => true,
        ]);
        DB::table('product_variant_units')->insert([
            'id' => 901, 'merchant_id' => 1, 'product_variant_id' => 91, 'unit_id' => 8, 'conversion_value' => 1, 'is_base' => true, 'cost' => 200, 'default_price' => 0, 'is_active' => true,
        ]);

        $stockService = app(StockService::class);
        DB::transaction(function () use ($stockService) {
            $stockService->recordMutation(1, 91, 500, MutationType::PurchaseReceipt->value, 200, 'gr', 2, 'GR-02');
        });

        app(ProductRecipeService::class)->upsertForVariant(23, [
            'yield_qty' => 1,
            'items' => [
                ['ingredient_variant_unit_id' => 901, 'quantity' => 20, 'waste_percent' => 0],
            ],
        ]);

        // Setup 2 stasiun KDS: Kitchen (Makanan, cat 10) dan Bar (Minuman, cat 11)
        $kdsService = app(KitchenDisplayService::class);
        $kitchenStation = $kdsService->createStation([
            'branch_id' => 1, 'code' => 'KTC', 'name' => 'Kitchen', 'is_default' => true, 'category_ids' => [10],
        ]);
        $barStation = $kdsService->createStation([
            'branch_id' => 1, 'code' => 'BAR', 'name' => 'Bar', 'is_default' => false, 'category_ids' => [11],
        ]);

        // Buat Combo Hemat (configurable, sum_minus_discount 10%)
        // Grup 1: Pilih Makanan (min 1, max 1) -> Croissant (Rp 25.000, +0) | Beef Sandwich (Rp 35.000, upcharge +5.000)
        // Grup 2: Pilih Minuman (min 1, max 1) -> Caffe Latte (Rp 30.000, +0)
        $comboRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/bundles', [
                'name' => 'Combo Hemat',
                'sku' => 'CMB-FNB-01',
                'bundle_type' => 'configurable',
                'pricing_mode' => 'sum_minus_discount',
                'discount_type' => 'percentage',
                'discount_value' => 10,
                'branch_ids' => [1],
                'groups' => [
                    [
                        'name' => 'Pilih Makanan',
                        'min_select' => 1,
                        'max_select' => 1,
                        'options' => [
                            ['product_variant_unit_id' => 201, 'quantity' => 1, 'upcharge_amount' => 0, 'is_default' => true],
                            ['product_variant_unit_id' => 202, 'quantity' => 1, 'upcharge_amount' => 5000, 'is_default' => false],
                        ],
                    ],
                    [
                        'name' => 'Pilih Minuman',
                        'min_select' => 1,
                        'max_select' => 1,
                        'options' => [
                            ['product_variant_unit_id' => 203, 'quantity' => 1, 'upcharge_amount' => 0, 'is_default' => true],
                        ],
                    ],
                ],
            ])
            ->assertStatus(201);

        $comboUnitId = (int) $comboRes->json('data.product_variant_unit_id');
        $foodGroupId = (int) $comboRes->json('data.groups.0.id');
        $sandwichOptId = (int) $comboRes->json('data.groups.0.options.1.id');
        $drinkGroupId = (int) $comboRes->json('data.groups.1.id');
        $latteOptId = (int) $comboRes->json('data.groups.1.options.0.id');
        MerchantContext::set($this->merchantA);

        // 1. Validasi min_select: gagal jika hanya pilih 1 grup (tidak pilih minuman)
        $pipeline = app(PricingPipelineService::class);
        $failedMinSelect = false;
        try {
            $pipeline->evaluate([
                'merchant_id' => 1,
                'branch_id' => 1,
                'raw_items' => [
                    [
                        'product_variant_unit_id' => $comboUnitId,
                        'quantity' => 1,
                        'bundle_selections' => [
                            ['product_bundle_group_id' => $foodGroupId, 'product_bundle_item_id' => $sandwichOptId],
                        ],
                    ],
                ],
            ]);
        } catch (ValidationException $e) {
            $failedMinSelect = true;
        }
        $this->assertTrue($failedMinSelect, 'Combo wajib menolak pilihan yang melanggar min_select.');

        // 2. Uji perhitungan harga sum_minus_discount (10%) + upcharge:
        //    Beef Sandwich (35.000) + Caffe Latte (30.000) = 65.000
        //    Diskon paket 10% = 6.500 -> 58.500 + upcharge 5.000 = Rp 63.500
        $eval = $pipeline->evaluate([
            'merchant_id' => 1,
            'branch_id' => 1,
            'raw_items' => [
                [
                    'product_variant_unit_id' => $comboUnitId,
                    'quantity' => 1,
                    'bundle_selections' => [
                        ['product_bundle_group_id' => $foodGroupId, 'product_bundle_item_id' => $sandwichOptId],
                        ['product_bundle_group_id' => $drinkGroupId, 'product_bundle_item_id' => $latteOptId],
                    ],
                ],
            ],
        ]);
        $this->assertSame(63500.0, (float) $eval['grand_total']);
        $this->assertCount(2, $eval['lines'][0]['bundle_components']);

        // 3. Uji Quick 86 blocking pada komponen paket (tandai Caffe Latte var 23 habis hari ini)
        app(PosCatalogService::class)->toggleSoldOut(1, 23, true, 'Mesin espresso rusak');
        $blocked86 = false;
        try {
            $pipeline->evaluate([
                'merchant_id' => 1,
                'branch_id' => 1,
                'check_sold_out' => true,
                'raw_items' => [
                    [
                        'product_variant_unit_id' => $comboUnitId,
                        'quantity' => 1,
                        'bundle_selections' => [
                            ['product_bundle_group_id' => $foodGroupId, 'product_bundle_item_id' => $sandwichOptId],
                            ['product_bundle_group_id' => $drinkGroupId, 'product_bundle_item_id' => $latteOptId],
                        ],
                    ],
                ],
            ]);
        } catch (ValidationException $e) {
            $blocked86 = true;
        }
        $this->assertTrue($blocked86, 'Combo wajib ditolak jika salah satu komponen ditandai Quick 86.');

        // Kembalikan status Quick 86 agar transaksi bisa diproses
        app(PosCatalogService::class)->toggleSoldOut(1, 23, false);

        // 4. Checkout 2x Combo Hemat (dine_in):
        //    - Grand total = 2 * 63.500 = Rp 127.000
        //    - BOM RecipeOut Caffe Latte: 2 * 20g = 40g Biji Kopi (sisa 460g), COGS = 40 * 200 = Rp 8.000
        //    - KDS Routing: 1 tiket ke Kitchen (Beef Sandwich (Combo Hemat) qty 2) & 1 tiket ke Bar (Caffe Latte (Combo Hemat) qty 2)
        $txService = app(SalesTransactionService::class);
        $tx = $txService->create([
            'branch_id' => 1,
            'cashier_shift_id' => 1,
            'status' => 'completed',
            'order_type' => 'dine_in',
            'items' => [
                [
                    'product_variant_unit_id' => $comboUnitId,
                    'quantity' => 2,
                    'bundle_selections' => [
                        ['product_bundle_group_id' => $foodGroupId, 'product_bundle_item_id' => $sandwichOptId],
                        ['product_bundle_group_id' => $drinkGroupId, 'product_bundle_item_id' => $latteOptId],
                    ],
                ],
            ],
            'payments' => [
                ['payment_method' => 'cash', 'amount' => 127000],
            ],
        ]);

        $this->assertSame(127000.0, (float) $tx->grand_total);
        $this->assertSame(8000.0, (float) $tx->total_cogs);
        $this->assertSame(460.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 91)->value('quantity'));

        $kdsTickets = $kdsService->listTickets(1);
        $this->assertCount(2, $kdsTickets);
        $kitchenTicket = collect($kdsTickets)->firstWhere('kitchen_station_id', $kitchenStation['id']);
        $barTicket = collect($kdsTickets)->firstWhere('kitchen_station_id', $barStation['id']);
        $this->assertNotNull($kitchenTicket);
        $this->assertNotNull($barTicket);
        $this->assertSame('Beef Sandwich (Combo Hemat)', $kitchenTicket['items'][0]['item_name']);
        $this->assertSame(2.0, (float) $kitchenTicket['items'][0]['quantity']);
        $this->assertSame('Caffe Latte (Combo Hemat)', $barTicket['items'][0]['item_name']);
        $this->assertSame(2.0, (float) $barTicket['items'][0]['quantity']);

        // 5. Void transaksi -> bahan resep Biji Kopi kembali 500g dan tiket KDS di-void
        $txService->void($tx->id, 'Tamu batal');
        $this->assertSame(500.0, (float) DB::table('warehouse_stocks')->where('product_variant_id', 91)->value('quantity'));
        $this->assertCount(0, $kdsService->listTickets(1));
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('status')->default('active');
            $table->string('industry_code')->default('retail');
            $table->text('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('slug')->unique();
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
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('pos_pin_hash')->nullable();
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
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->unsignedBigInteger('primary_warehouse_id')->nullable();
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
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

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('type')->default('product');
            $table->string('name');
            $table->string('slug')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->boolean('track_stock')->default(true);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('can_be_purchased')->default(true);
            $table->boolean('is_taxable')->default(false);
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->decimal('min_stock', 15, 4)->default(0);
            $table->decimal('weight', 10, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('product_supplier', function (Blueprint $table) {
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->timestamps();
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('product_variant_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('product_unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(true);
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->boolean('is_default')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(true);
            $table->string('barcode')->nullable();
            $table->decimal('cost', 15, 2)->default(0);
            $table->decimal('default_price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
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

        Schema::create('assortment_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('assortment_group_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('assortment_group_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->timestamps();
        });

        Schema::create('branch_assortment_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('assortment_group_id');
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->timestamps();
        });

        Schema::create('branch_product_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('override_type');
            $table->string('reason')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'product_variant_id']);
        });

        Schema::create('branch_active_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('source')->default('override_include');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('avg_cost', 15, 4)->default(0);
            $table->decimal('total_value', 15, 2)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'warehouse_id', 'product_variant_id'], 'ws_merchant_wh_var_unique');
        });

        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('quantity_before', 15, 4)->default(0);
            $table->decimal('quantity_after', 15, 4)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cost', 15, 2)->default(0);
            $table->decimal('avg_cost_after', 15, 4)->default(0);
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('mutated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('branch_sold_out_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->date('sold_out_date')->nullable();
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('marked_by')->nullable();
            $table->timestamps();
        });

        $bundleMigration = base_path('Modules/Product/database/migrations/2026_12_25_130000_create_product_bundles_tables.php');
        if (file_exists($bundleMigration)) {
            (require $bundleMigration)->up();
        }

        (require base_path('Modules/Product/database/migrations/2026_11_28_030000_create_product_recipes_tables.php'))->up();

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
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
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('shift_number');
            $table->string('status')->default('open');
            $table->decimal('opening_cash', 15, 2)->default(0);
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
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
            $table->text('notes')->nullable();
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

        Schema::create('sales_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('return_number');
            $table->string('status')->default('completed');
            $table->string('return_type')->default('refund');
            $table->string('refund_method')->default('cash');
            $table->text('reason')->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('total_refund', 15, 2)->default(0);
            $table->decimal('exchange_total', 15, 2)->default(0);
            $table->decimal('return_fee', 15, 2)->default(0);
            $table->string('return_fee_bearer')->default('customer');
            $table->decimal('settlement_amount', 15, 2)->default(0);
            $table->decimal('total_cogs_reversed', 15, 2)->default(0);
            $table->decimal('total_cogs_exchange', 15, 2)->default(0);
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->text('void_reason')->nullable();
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
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('total_refund', 15, 2)->default(0);
            $table->boolean('restock')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_return_exchange_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_return_id');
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
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('kitchen_stations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('code', 20);
            $table->string('name', 100);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('kitchen_station_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('kitchen_station_id');
            $table->unsignedBigInteger('category_id');
            $table->timestamps();
        });

        Schema::create('kitchen_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('kitchen_station_id')->nullable();
            $table->string('ticket_number', 40);
            $table->string('order_type', 20)->default('dine_in');
            $table->unsignedTinyInteger('course_number')->default(1);
            $table->unsignedSmallInteger('batch_number')->default(1);
            $table->string('sales_channel', 60)->nullable();
            $table->string('channel_order_ref', 60)->nullable();
            $table->string('queue_number', 20)->nullable();
            $table->string('table_code', 30)->nullable();
            $table->string('table_name', 100)->nullable();
            $table->string('customer_name', 150)->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('notes')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('served_at')->nullable();
            $table->timestamps();
        });

        Schema::create('kitchen_ticket_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('kitchen_ticket_id');
            $table->unsignedBigInteger('sales_transaction_item_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->string('item_name');
            $table->string('variant_name')->nullable();
            $table->string('unit_name')->nullable();
            $table->decimal('quantity', 15, 4)->default(1);
            $table->text('modifiers_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();
        });

        $compMigration = base_path('Modules/Sales/database/migrations/2026_12_25_131000_create_sales_transaction_item_components_table.php');
        if (file_exists($compMigration)) {
            (require $compMigration)->up();
        }
    }

    private function seedFixtures(): void
    {
        $now = now();

        DB::table('merchants')->insert([
            [
                'id' => 1,
                'name' => 'Toko Retail & Cafe',
                'slug' => 'toko-retail-cafe',
                'status' => 'active',
                'industry_code' => 'retail',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 2,
                'name' => 'Merchant Lain',
                'slug' => 'merchant-lain',
                'status' => 'active',
                'industry_code' => 'retail',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('modules')->insert([
            ['id' => 1, 'code' => 'sales', 'slug' => 'sales', 'name' => 'Sales', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'code' => 'kitchen_display', 'slug' => 'kitchen_display', 'name' => 'KDS', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('merchant_modules')->insert([
            ['merchant_id' => 1, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['merchant_id' => 1, 'module_id' => 2, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['merchant_id' => 2, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner A', 'email' => 'owner-a@test.com', 'password' => Hash::make('password'), 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Staff No Perm', 'email' => 'staff-a@test.com', 'password' => Hash::make('password'), 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Owner B', 'email' => 'owner-b@test.com', 'password' => Hash::make('password'), 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
        $this->ownerA = User::query()->findOrFail(1);
        $this->staffNoPermA = User::query()->findOrFail(2);
        $this->ownerB = User::query()->findOrFail(3);

        setPermissionsTeamId(1);
        $ownerRoleA = Role::query()->create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $viewPerm = Permission::query()->create(['name' => 'product.view', 'guard_name' => 'merchant']);
        $this->ownerA->assignRole($ownerRoleA);
        $this->staffNoPermA->givePermissionTo($viewPerm);

        setPermissionsTeamId(2);
        $ownerRoleB = Role::query()->create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 2]);
        $this->ownerB->assignRole($ownerRoleB);
        setPermissionsTeamId(1);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Outlet Utama', 'is_active' => true],
        ]);
        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Utama', 'code' => 'MAIN', 'primary_warehouse_id' => 1, 'is_main' => true, 'is_active' => true],
        ]);
        DB::table('cashier_shifts')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'user_id' => 1, 'shift_number' => 'SHF-001', 'status' => 'open', 'opening_cash' => 100000, 'opened_at' => $now, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Botol', 'code' => 'BTL', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Kg', 'code' => 'KG', 'is_active' => true],
            ['id' => 4, 'merchant_id' => 1, 'name' => 'Toples', 'code' => 'TPL', 'is_active' => true],
            ['id' => 5, 'merchant_id' => 1, 'name' => 'Paket', 'code' => 'PKT', 'is_active' => true],
            ['id' => 6, 'merchant_id' => 1, 'name' => 'Cup', 'code' => 'CUP', 'is_active' => true],
        ]);

        DB::table('categories')->insert([
            ['id' => 10, 'merchant_id' => 1, 'name' => 'Makanan', 'is_active' => true],
            ['id' => 11, 'merchant_id' => 1, 'name' => 'Minuman', 'is_active' => true],
        ]);

        // Retail items: Sirup (1), Gula (2), Kue (3)
        // F&B items: Butter Croissant (4), Beef Sandwich (5), Caffe Latte (6)
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'type' => 'product', 'name' => 'Sirup Marjan', 'slug' => 'sirup-marjan', 'track_stock' => true, 'can_be_sold' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'type' => 'product', 'name' => 'Gula Pasir', 'slug' => 'gula-pasir', 'track_stock' => true, 'can_be_sold' => true, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'type' => 'product', 'name' => 'Kue Nastar', 'slug' => 'kue-nastar', 'track_stock' => true, 'can_be_sold' => true, 'is_active' => true],
            ['id' => 4, 'merchant_id' => 1, 'type' => 'product', 'name' => 'Butter Croissant', 'slug' => 'butter-croissant', 'track_stock' => false, 'can_be_sold' => true, 'is_active' => true],
            ['id' => 5, 'merchant_id' => 1, 'type' => 'product', 'name' => 'Beef Sandwich', 'slug' => 'beef-sandwich', 'track_stock' => false, 'can_be_sold' => true, 'is_active' => true],
            ['id' => 6, 'merchant_id' => 1, 'type' => 'product', 'name' => 'Caffe Latte', 'slug' => 'caffe-latte', 'track_stock' => false, 'can_be_sold' => true, 'is_active' => true],
        ]);

        DB::table('product_categories')->insert([
            ['product_id' => 4, 'category_id' => 10, 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now],
            ['product_id' => 5, 'category_id' => 10, 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now],
            ['product_id' => 6, 'category_id' => 11, 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 11, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Cocopandan', 'sku' => 'SRP-01', 'is_default' => true, 'is_active' => true],
            ['id' => 12, 'merchant_id' => 1, 'product_id' => 2, 'name' => 'Putih', 'sku' => 'GLA-01', 'is_default' => true, 'is_active' => true],
            ['id' => 13, 'merchant_id' => 1, 'product_id' => 3, 'name' => 'Premium', 'sku' => 'KUE-01', 'is_default' => true, 'is_active' => true],
            ['id' => 21, 'merchant_id' => 1, 'product_id' => 4, 'name' => null, 'sku' => 'CRS-01', 'is_default' => true, 'is_active' => true],
            ['id' => 22, 'merchant_id' => 1, 'product_id' => 5, 'name' => null, 'sku' => 'SND-01', 'is_default' => true, 'is_active' => true],
            ['id' => 23, 'merchant_id' => 1, 'product_id' => 6, 'name' => 'Hot', 'sku' => 'LAT-01', 'is_default' => true, 'is_active' => true],
        ]);

        DB::table('product_variant_units')->insert([
            ['id' => 101, 'merchant_id' => 1, 'product_variant_id' => 11, 'unit_id' => 2, 'conversion_value' => 1, 'is_base' => true, 'cost' => 18000, 'default_price' => 25000, 'is_active' => true],
            ['id' => 102, 'merchant_id' => 1, 'product_variant_id' => 12, 'unit_id' => 3, 'conversion_value' => 1, 'is_base' => true, 'cost' => 14000, 'default_price' => 18000, 'is_active' => true],
            ['id' => 103, 'merchant_id' => 1, 'product_variant_id' => 13, 'unit_id' => 4, 'conversion_value' => 1, 'is_base' => true, 'cost' => 30000, 'default_price' => 45000, 'is_active' => true],
            ['id' => 201, 'merchant_id' => 1, 'product_variant_id' => 21, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 10000, 'default_price' => 25000, 'is_active' => true],
            ['id' => 202, 'merchant_id' => 1, 'product_variant_id' => 22, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 15000, 'default_price' => 35000, 'is_active' => true],
            ['id' => 203, 'merchant_id' => 1, 'product_variant_id' => 23, 'unit_id' => 6, 'conversion_value' => 1, 'is_base' => true, 'cost' => 8000, 'default_price' => 30000, 'is_active' => true],
        ]);
    }
}
