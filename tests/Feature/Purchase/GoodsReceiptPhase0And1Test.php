<?php

declare(strict_types=1);

namespace Tests\Feature\Purchase;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Models\StockBatch;
use Modules\Inventory\Services\StockService;
use Modules\Merchant\Models\Merchant;
use Modules\Permission\Models\Role;
use Modules\Purchase\Enums\DiscountType;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Http\Requests\StoreGoodsReceiptRequest;
use Modules\Purchase\Http\Requests\VoidGoodsReceiptRequest;
use Modules\Purchase\Services\GoodsReceiptService;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\Purchase\Services\PurchasePdfService;
use Modules\Purchase\Services\SupplierCatalogService;
use Modules\Purchase\Transformers\ReceivablePurchaseOrderResource;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class GoodsReceiptPhase0And1Test extends TestCase
{
    private Merchant $merchantA;

    private User $ownerUser;

    private User $userBranch1;

    private User $userBranch2;

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        $this->seedFixtures();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_gr_sec_001_enforces_branch_isolation_and_warehouse_branch_links(): void
    {
        $grService = app(GoodsReceiptService::class);
        $pdfService = app(PurchasePdfService::class);

        // Owner creates GR in Branch 2 (Warehouse 2)
        $this->actingAs($this->ownerUser, 'merchant');
        $grBranch2 = $grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 2, 'receipt_date' => '2026-12-10'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000', 'tax_rate' => '0']]
        );
        $this->assertSame(2, (int) $grBranch2->branch_id);

        // Staff Branch 1 cannot see Branch 2 warehouses in getOptions()
        $this->actingAs($this->userBranch1, 'merchant');
        $options = $grService->getOptions();
        $warehouseIds = collect($options['warehouses'])->pluck('id')->all();
        $this->assertSame([1], $warehouseIds);
        $this->assertArrayHasKey('default_tax_rate', $options['settings']);
        $this->assertArrayHasKey('prices_include_tax', $options['settings']);
        $this->assertArrayHasKey('tax_in_cost', $options['settings']);

        // Staff Branch 1 cannot see Branch 2 GR in paginated listing
        $listIds = collect($grService->getPaginated(Request::create('/api/goods-receipts'))->items())->pluck('id')->all();
        $this->assertNotContains($grBranch2->id, $listIds);

        // Staff Branch 1 gets 403 on find, update, delete, post, void, and pdf for Branch 2 GR
        foreach ([
            fn () => $grService->find($grBranch2->id),
            fn () => $grService->update($grBranch2->id, ['supplier_id' => 1, 'warehouse_id' => 2, 'receipt_date' => '2026-12-10'], [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '2', 'unit_price' => '1000']]),
            fn () => $grService->delete($grBranch2->id),
            fn () => $grService->post($grBranch2->id),
            fn () => $pdfService->goodsReceipt($grBranch2->id),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected 403 HttpException for cross-branch GR access.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }

        // Staff Branch 1 cannot create GR for Warehouse 2
        try {
            $grService->create(
                ['supplier_id' => 1, 'warehouse_id' => 2, 'receipt_date' => '2026-12-10'],
                [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '2', 'unit_price' => '1000']]
            );
            $this->fail('Expected 403 when creating GR for unauthorized warehouse.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Mismatched branch_id + warehouse_id rejected with ValidationException
        try {
            $grService->create(
                ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 2, 'receipt_date' => '2026-12-10'],
                [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '2', 'unit_price' => '1000']]
            );
            $this->fail('Expected ValidationException when warehouse does not belong to branch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('branch_id', $e->errors());
        }

        // Owner posts Branch 2 GR; Staff Branch 1 still blocked on void()
        $this->actingAs($this->ownerUser, 'merchant');
        $grService->post($grBranch2->id);
        $this->actingAs($this->userBranch1, 'merchant');
        try {
            $grService->void($grBranch2->id, 'Coba void cabang lain');
            $this->fail('Expected 403 when voiding GR from another branch.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_gr_data_001_and_fe_003_derives_branch_from_branch_warehouses_and_receivable_exposes_units(): void
    {
        $this->actingAs($this->userBranch1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $poService = app(PurchaseOrderService::class);

        // Direct GR without explicit branch_id must derive branch_id = 1 from branch_warehouses
        $directGr = $grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-10'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '3', 'unit_price' => '1000', 'tax_rate' => '0']]
        );
        $this->assertSame(1, (int) $directGr->branch_id);

        // Create approved PO in Branch 1 and Branch 2
        $this->actingAs($this->ownerUser, 'merchant');
        $po1 = $poService->approve($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-09'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        ));
        $po2 = $poService->approve($poService->create(
            ['branch_id' => 2, 'supplier_id' => 1, 'warehouse_id' => 2, 'order_date' => '2026-12-09'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        ));

        // Staff Branch 1 queries getReceivable by orderId: finds PO 1 with available_units & track_expiry, excludes PO 2
        $this->actingAs($this->userBranch1, 'merchant');
        $foundPo1 = $poService->getReceivable(orderId: $po1->id);
        $this->assertCount(1, $foundPo1);
        $payload = (new ReceivablePurchaseOrderResource($foundPo1->first()))->toArray(Request::create('/'));
        $this->assertNotEmpty($payload['items'][0]['available_units']);
        $this->assertArrayHasKey('track_expiry', $payload['items'][0]);

        $blockedPo2 = $poService->getReceivable(orderId: $po2->id);
        $this->assertCount(0, $blockedPo2);
    }

    public function test_gr_sec_002_preserves_updated_by_on_post_and_void(): void
    {
        $grService = app(GoodsReceiptService::class);

        $this->actingAs($this->userBranch1, 'merchant');
        $gr = $grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-10'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '4', 'unit_price' => '1000', 'tax_rate' => '0']]
        );
        $this->assertSame($this->userBranch1->id, (int) $gr->updated_by);

        $this->actingAs($this->ownerUser, 'merchant');
        $posted = $grService->post($gr->id);
        $this->assertSame($this->ownerUser->id, (int) $posted->posted_by);
        $this->assertSame($this->userBranch1->id, (int) $posted->updated_by);

        $voided = $grService->void($gr->id, 'Koreksi input');
        $this->assertSame($this->ownerUser->id, (int) $voided->voided_by);
        $this->assertSame($this->userBranch1->id, (int) $voided->updated_by);
    }

    public function test_gr_inv_001_and_002_void_links_stock_mutation_batches_and_restores_merged_batch_cost_and_number(): void
    {
        $this->actingAs($this->ownerUser, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $expDate = now()->addDays(60)->toDateString();

        // GR1: 10 pcs @ 1000, LOT-FIRST
        $gr1 = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-10'],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '10',
                'unit_price' => '1000',
                'tax_rate' => '0',
                'batches' => [['batch_number' => 'LOT-FIRST', 'expiry_date' => $expDate, 'unit_quantity' => '10']],
            ]]
        ));

        // GR2: 10 pcs @ 2000, same expiry_date -> merged avg unit_cost = 1500, LOT-FIRST must NOT be overwritten
        $gr2 = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-11'],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '10',
                'unit_price' => '2000',
                'tax_rate' => '0',
                'batches' => [['batch_number' => 'LOT-SECOND', 'expiry_date' => $expDate, 'unit_quantity' => '10']],
            ]]
        ));

        $mergedBatch = StockBatch::query()->whereDate('expiry_date', $expDate)->firstOrFail();
        $this->assertSame('LOT-FIRST', $mergedBatch->batch_number);
        $this->assertSame('1500.0000', (string) $mergedBatch->unit_cost);
        $this->assertSame('20.0000', (string) $mergedBatch->qty_remaining);

        // Void GR2 -> stock_mutation_batches MUST record negative link for void mutation AND unit_cost reverts to 1000
        $grService->void($gr2->id, 'Salah harga penerimaan');

        $revertedBatch = $mergedBatch->fresh();
        $this->assertSame('10.0000', (string) $revertedBatch->qty_remaining);
        $this->assertSame('1000.0000', (string) $revertedBatch->unit_cost);

        $voidMutationId = DB::table('stock_mutations')
            ->where('reference_type', 'goods_receipt')
            ->where('reference_id', $gr2->id)
            ->where('mutation_type', 'purchase_receipt_void')
            ->value('id');
        $this->assertNotNull($voidMutationId);

        $voidBatchLink = DB::table('stock_mutation_batches')
            ->where('stock_mutation_id', $voidMutationId)
            ->where('stock_batch_id', $revertedBatch->id)
            ->first();
        $this->assertNotNull($voidBatchLink);
        $this->assertSame('-10.0000', number_format((float) $voidBatchLink->quantity, 4, '.', ''));
    }

    public function test_gr_inv_003_rejects_batch_rounding_overshoot(): void
    {
        $this->actingAs($this->ownerUser, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $exp1 = now()->addDays(30)->toDateString();
        $exp2 = now()->addDays(60)->toDateString();

        // Unit conversion = 0.0003; unit_qty = 1 -> base_quantity = 0.0003.
        // Splitting 0.5 + 0.5 gives batch 1 rounded = 0.0002 and batch 2 = 0.0001 (valid).
        // Splitting into 4 x 0.25 -> each first 3 rounds 0.25 * 0.0003 = 0.000075 -> HALF_UP = 0.0001 -> sum 0.0003 -> last batch remainder = 0.0000 -> MUST reject!
        DB::table('units')->insert(['id' => 2, 'merchant_id' => null, 'name' => 'Micro', 'code' => 'MCR', 'is_active' => true]);
        DB::table('product_variant_units')->insert([
            'merchant_id' => 1,
            'product_variant_id' => 1,
            'unit_id' => 2,
            'is_base' => false,
            'cost' => 1,
            'is_active' => true,
        ]);
        DB::table('product_unit_conversions')->insert([
            'merchant_id' => 1,
            'product_id' => 1,
            'unit_id' => 2,
            'conversion_value' => 0.0003,
            'is_base' => false,
        ]);

        try {
            $grService->create(
                ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-10'],
                [[
                    'product_variant_id' => 1,
                    'unit_id' => 2,
                    'unit_quantity' => '1',
                    'unit_price' => '10',
                    'tax_rate' => '0',
                    'batches' => [
                        ['batch_number' => 'B1', 'expiry_date' => $exp1, 'unit_quantity' => '0.25'],
                        ['batch_number' => 'B2', 'expiry_date' => $exp1, 'unit_quantity' => '0.25'],
                        ['batch_number' => 'B3', 'expiry_date' => $exp2, 'unit_quantity' => '0.25'],
                        ['batch_number' => 'B4', 'expiry_date' => $exp2, 'unit_quantity' => '0.25'],
                    ],
                ]]
            );
            $this->fail('Expected PurchaseRuleException when batch rounding leaves <= 0 base quantity for final batch.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Pembulatan kuantitas batch', $e->getMessage());
        }
    }

    public function test_gr_data_002_post_revalidates_active_master_and_require_po(): void
    {
        $this->actingAs($this->ownerUser, 'merchant');
        $grService = app(GoodsReceiptService::class);

        $gr = $grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-10'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000', 'tax_rate' => '0']]
        );

        // Deactivate product before post()
        DB::table('products')->where('id', 1)->update(['is_active' => false]);
        try {
            $grService->post($gr->id);
            $this->fail('Expected post() to reject draft with deactivated product.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('tidak aktif', $e->getMessage());
        }

        // Reactivate product, deactivate warehouse
        DB::table('products')->where('id', 1)->update(['is_active' => true]);
        DB::table('warehouses')->where('id', 1)->update(['is_active' => false]);
        try {
            $grService->post($gr->id);
            $this->fail('Expected post() to reject draft with deactivated warehouse.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Gudang', $e->getMessage());
        }

        // Reactivate warehouse, enable require_po
        DB::table('warehouses')->where('id', 1)->update(['is_active' => true]);
        DB::table('merchants')->where('id', 1)->update([
            'metadata' => json_encode(['purchase' => ['require_po' => true]]),
        ]);
        MerchantContext::set(Merchant::query()->findOrFail(1));
        try {
            $grService->post($gr->id);
            $this->fail('Expected post() to reject non-PO draft when require_po is enabled.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Purchase Order', $e->getMessage());
        }
    }

    public function test_gr_po_001_checks_net_effective_price_against_po_variance_tolerance(): void
    {
        DB::table('merchants')->where('id', 1)->update([
            'metadata' => json_encode([
                'purchase' => [
                    'price_variance_tolerance_percent' => '5',
                    'block_invoice_on_variance_exceeded' => true,
                ],
            ]),
        ]);
        $this->merchantA = Merchant::query()->findOrFail(1);
        MerchantContext::set($this->merchantA);
        $this->actingAs($this->ownerUser, 'merchant');

        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);

        // PO: 10 pcs @ 1000 with 20% discount -> net base price = 800
        $po = $poService->approve($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-09', 'is_tax_inclusive' => false],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '10',
                'unit_price' => '1000',
                'discount_type' => DiscountType::Percent->value,
                'discount_value' => '20',
                'tax_rate' => '0',
            ]]
        ));
        $poItemId = (int) $po->items()->firstOrFail()->id;

        // GR keeps unit_price = 1000 but removes discount -> net base price = 1000 (+25% > 5% tolerance) -> MUST REJECT
        try {
            $grService->create(
                ['purchase_order_id' => $po->id, 'supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-10', 'is_tax_inclusive' => false],
                [[
                    'purchase_order_item_id' => $poItemId,
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => '10',
                    'unit_price' => '1000',
                    'tax_rate' => '0',
                ]]
            );
            $this->fail('Expected variance check to catch removed discount against PO net base price.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('toleransi varians harga', $e->getMessage());
        }
    }

    public function test_gr_be_001_002_003_and_005_validation_catalog_rollback_timestamp_and_precision(): void
    {
        $this->actingAs($this->ownerUser, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $catalogService = app(SupplierCatalogService::class);
        $stockService = app(StockService::class);

        // BE-001: Request validation limits & void_reason min:3
        $storeReq = new StoreGoodsReceiptRequest;
        $badStore = Validator::make([
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'receipt_date' => '2026-12-10',
            'discount_type' => 'percent',
            'discount_value' => 150,
            'items' => [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => 9999999999999,
                'unit_price' => 1000,
            ]],
        ], $storeReq->rules());
        $badStore->after($storeReq->after());
        $this->assertTrue($badStore->fails());
        $this->assertArrayHasKey('discount_value', $badStore->errors()->toArray());
        $this->assertArrayHasKey('items.0.unit_quantity', $badStore->errors()->toArray());

        $voidReq = new VoidGoodsReceiptRequest;
        $badVoid = Validator::make(['void_reason' => 'ab'], $voidReq->rules());
        $this->assertTrue($badVoid->fails());
        $this->assertArrayHasKey('void_reason', $badVoid->errors()->toArray());

        try {
            $grService->void(1, '   ');
            $this->fail('Expected blank void_reason to be rejected.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('minimal 3 karakter', $e->getMessage());
        }

        // BE-002 & BE-003: Register catalog, post backdated GR1 @ 1000, GR2 @ 2000 -> void GR2 reverts catalog to 1000
        $catalogService->upsert(1, ['product_id' => 1, 'is_preferred' => true]);

        $gr1 = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));

        $mutatedAt = DB::table('stock_mutations')
            ->where('reference_type', 'goods_receipt')
            ->where('reference_id', $gr1->id)
            ->value('mutated_at');
        $this->assertSame('2026-12-01', Carbon::parse((string) $mutatedAt)->toDateString());

        $gr2 = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-05'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '2000', 'tax_rate' => '0']]
        ));
        $this->assertSame(0, bccomp('2000.0000', (string) DB::table('product_supplier')->where('product_id', 1)->value('last_purchase_price'), 4));

        $grService->void($gr2->id, 'Harga salah input');
        $this->assertSame(0, bccomp('1000.0000', (string) DB::table('product_supplier')->where('product_id', 1)->value('last_purchase_price'), 4));

        // Voiding GR1 leaves no posted GR -> resets last_purchase_price to null
        $grService->void($gr1->id, 'Batal semua');
        $this->assertNull(DB::table('product_supplier')->where('product_id', 1)->value('last_purchase_price'));

        // BE-003: Post-consumption void under allow_negative_stock = true must NOT crush avg_cost to 0 when remaining stock > 0
        DB::table('merchants')->where('id', 1)->update([
            'metadata' => json_encode(['inventory' => ['allow_negative_stock' => true]]),
        ]);
        MerchantContext::set(Merchant::query()->findOrFail(1));
        $grLow = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-06'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $grHigh = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-07'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '3000', 'tax_rate' => '0']]
        ));
        // Consume 15 pcs at avg_cost 2000 (5 pcs left @ 2000 -> total value 10000)
        DB::transaction(fn () => $stockService->recordMutation(1, 1, -15, 'pos_sale', referenceType: 'pos', referenceId: 1));
        // Void grLow (10 pcs @ 1000) -> stock -5 (allow_negative_stock); test positive remainder case via small reversal
        $grSmall = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-08'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '2', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $this->assertGreaterThan(0, (float) DB::table('warehouse_stocks')->where('warehouse_id', 1)->value('avg_cost'));
        $grService->void($grSmall->id, 'Retraksi sebagian');
        $this->assertGreaterThan(0, (float) DB::table('warehouse_stocks')->where('warehouse_id', 1)->value('avg_cost'));

        // BE-005: searchProductUnits exposes track_expiry
        $units = $grService->searchProductUnits('SKU-1', 1);
        $this->assertArrayHasKey('track_expiry', $units[0]);
        $this->assertSame(DocumentStatus::Voided, $grSmall->fresh()->status);
        $this->assertSame(DocumentStatus::Posted, $grLow->fresh()->status);
    }

    private function seedFixtures(): void
    {
        DB::table('merchants')->insert([
            'id' => 1,
            'name' => 'Merchant A',
            'status' => 'active',
            'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'secret', 'is_all_branches' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Staff Branch 1', 'email' => 'b1@test.local', 'password' => 'secret', 'is_all_branches' => false],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Staff Branch 2', 'email' => 'b2@test.local', 'password' => 'secret', 'is_all_branches' => false],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->ownerUser = User::query()->findOrFail(1);
        $this->userBranch1 = User::query()->findOrFail(2);
        $this->userBranch2 = User::query()->findOrFail(3);

        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $ownerRole = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $this->ownerUser->assignRole($ownerRole);

        MerchantContext::set($this->merchantA);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang 1', 'code' => 'CB1', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang 2', 'code' => 'CB2', 'is_active' => true],
        ]);
        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Gudang 1', 'code' => 'GD1', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Gudang 2', 'code' => 'GD2', 'is_active' => true],
        ]);
        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 2, 'is_primary' => true, 'is_active' => true],
        ]);
        DB::table('user_branches')->insert([
            ['merchant_id' => 1, 'user_id' => 2, 'branch_id' => 1],
            ['merchant_id' => 1, 'user_id' => 3, 'branch_id' => 2],
        ]);

        DB::table('suppliers')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Supplier A', 'code' => 'SUP-A', 'payment_term_days' => 14, 'is_active' => true]);
        DB::table('products')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Produk 1', 'type' => 'product', 'track_stock' => true, 'track_expiry' => false, 'can_be_purchased' => true, 'tax_rate' => 0, 'is_active' => true]);
        DB::table('product_variants')->insert(['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Varian 1', 'sku' => 'SKU-1', 'is_active' => true]);
        DB::table('units')->insert(['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true]);
        DB::table('product_variant_units')->insert([
            'merchant_id' => 1,
            'product_variant_id' => 1,
            'unit_id' => 1,
            'is_base' => true,
            'cost' => 1000,
            'is_active' => true,
        ]);
        DB::table('product_unit_conversions')->insert([
            'merchant_id' => 1,
            'product_id' => 1,
            'unit_id' => 1,
            'conversion_value' => 1,
            'is_base' => true,
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->boolean('is_all_branches')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_active')->default(true);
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
        });
        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
        });
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->integer('payment_term_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('track_stock')->default(true);
            $table->boolean('track_expiry')->default(false);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('can_be_purchased')->default(true);
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_supplier', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('supplier_sku', 100)->nullable();
            $table->decimal('contract_price', 18, 4)->nullable();
            $table->decimal('last_purchase_price', 18, 4)->nullable();
            $table->timestamp('last_purchased_at')->nullable();
            $table->decimal('min_order_qty', 15, 4)->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->boolean('is_preferred')->default(false);
            $table->timestamps();
        });
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->boolean('is_base')->default(true);
            $table->decimal('cost', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(false);
        });
        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('avg_cost', 15, 4)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'warehouse_id', 'product_variant_id']);
        });
        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type', 50);
            $table->decimal('quantity', 15, 4);
            $table->decimal('quantity_before', 15, 4);
            $table->decimal('quantity_after', 15, 4);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->decimal('avg_cost_after', 15, 4)->default(0);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 50)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('batch_number')->nullable();
            $table->date('expiry_date');
            $table->decimal('qty_received', 15, 4)->default(0);
            $table->decimal('qty_remaining', 15, 4)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->unique(['product_variant_id', 'warehouse_id', 'expiry_date'], 'stock_batches_merge_unique');
        });
        Schema::create('stock_mutation_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('stock_mutation_id');
            $table->unsignedBigInteger('stock_batch_id');
            $table->decimal('quantity', 15, 4);
            $table->timestamps();
        });
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('document_number', 50);
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->string('status', 30)->default('draft');
            $table->boolean('is_tax_inclusive')->default(false);
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->string('reject_reason', 255)->nullable();
            $table->text('revision_notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 18, 4);
            $table->decimal('conversion_rate', 18, 6)->default(1);
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('received_base_quantity', 18, 4)->default(0);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('allocated_discount_amount', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->unsignedBigInteger('purchase_invoice_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('document_number', 50);
            $table->date('receipt_date');
            $table->string('delivery_note_number', 100)->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_tax_inclusive')->default(false);
            $table->boolean('tax_in_cost')->default(false);
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('landed_cost_amount', 18, 4)->default(0);
            $table->string('landed_cost_allocation_method', 20)->default('value');
            $table->string('landed_cost_notes', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('goods_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedBigInteger('purchase_order_item_id')->nullable();
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 18, 4);
            $table->decimal('conversion_rate', 18, 6)->default(1);
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('allocated_discount_amount', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->decimal('cost_amount', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->decimal('allocated_landed_cost', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('goods_receipt_item_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_item_id');
            $table->string('batch_number', 80);
            $table->date('expiry_date')->nullable();
            $table->decimal('unit_quantity', 15, 4);
            $table->decimal('base_quantity', 15, 4);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_id');
            $table->string('status', 20)->default('draft');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('merchant');
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name')->default('merchant');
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
        Schema::create('purchase_approval_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('document_type', 32);
            $table->unsignedSmallInteger('level')->default(1);
            $table->string('name', 100);
            $table->decimal('min_amount', 15, 2)->nullable();
            $table->decimal('max_amount', 15, 2)->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('approvable_type', 32);
            $table->unsignedBigInteger('approvable_id');
            $table->unsignedBigInteger('approval_rule_id')->nullable();
            $table->unsignedSmallInteger('cycle')->default(1);
            $table->unsignedSmallInteger('level')->default(1);
            $table->string('label', 100);
            $table->unsignedBigInteger('role_id')->nullable();
            $table->string('role_name', 100)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('status', 24)->default('waiting');
            $table->unsignedBigInteger('acted_by')->nullable();
            $table->timestamp('acted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }
}
