<?php

declare(strict_types=1);

namespace Tests\Feature\Purchase;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Enums\MutationType;
use Modules\Inventory\Services\StockService;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Services\ModuleEntitlementService;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Enums\PurchaseOrderStatus;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Services\PurchaseAnalyticsService;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class GoodsReceiptHttpFeatureTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private User $staffB1;

    private User $noPermUser;

    private User $ownerB;

    /** @var list<int> */
    private array $entitledMerchantIds = [1, 2];

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        $this->seedFixtures();

        $mockEntitlement = $this->createMock(ModuleEntitlementService::class);
        $mockEntitlement->method('isEntitled')->willReturnCallback(
            fn (Merchant $m, string $code): bool => $code === 'purchase' && in_array((int) $m->id, $this->entitledMerchantIds, true)
        );
        $this->app->instance(ModuleEntitlementService::class, $mockEntitlement);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_unauthenticated_requests_return_401(): void
    {
        $this->getJson('/api/goods-receipts')->assertStatus(401);
        $this->getJson('/api/goods-receipts/summary')->assertStatus(401);
        $this->postJson('/api/goods-receipts', [])->assertStatus(401);
        $this->postJson('/api/goods-receipts/1/post')->assertStatus(401);
        $this->postJson('/api/goods-receipts/1/void', ['void_reason' => 'Test'])->assertStatus(401);
    }

    public function test_module_not_entitled_returns_403_module_not_entitled(): void
    {
        $this->entitledMerchantIds = [2];

        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/goods-receipts')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/goods-receipts/summary')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    public function test_missing_spatie_permissions_returns_403_across_all_gr_endpoints(): void
    {
        $this->actingAs($this->ownerA, 'merchant');
        $grId = (int) $this->postJson('/api/goods-receipts', $this->validPayload())
            ->assertStatus(201)
            ->json('data.id');

        $this->actingAs($this->noPermUser, 'merchant');
        $this->getJson('/api/goods-receipts')->assertStatus(403);
        $this->getJson('/api/goods-receipts/summary')->assertStatus(403);
        $this->getJson('/api/goods-receipts/options')->assertStatus(403);
        $this->getJson('/api/goods-receipts/product-units')->assertStatus(403);
        $this->getJson("/api/goods-receipts/{$grId}")->assertStatus(403);
        $this->postJson('/api/goods-receipts', $this->validPayload())->assertStatus(403);
        $this->patchJson("/api/goods-receipts/{$grId}", $this->validPayload())->assertStatus(403);
        $this->deleteJson("/api/goods-receipts/{$grId}")->assertStatus(403);
        $this->postJson("/api/goods-receipts/{$grId}/post")->assertStatus(403);
        $this->postJson("/api/goods-receipts/{$grId}/void", ['void_reason' => 'No access'])->assertStatus(403);
        $this->get("/api/goods-receipts/{$grId}/pdf")->assertStatus(403);

        // Staff Branch 1 has ONLY GR permissions (no purchase.order.view) and CAN access suppliers & receivable POs
        $this->actingAs($this->staffB1, 'merchant');
        $this->getJson('/api/purchase/orders/suppliers')->assertStatus(200);
        $this->getJson('/api/purchase/orders/receivable')->assertStatus(200);
    }

    public function test_cross_merchant_and_cross_branch_isolation_via_http(): void
    {
        $this->actingAs($this->ownerA, 'merchant');
        $grBranch2Id = (int) $this->postJson('/api/goods-receipts', $this->validPayload([
            'warehouse_id' => 2,
            'branch_id' => 2,
        ]))->assertStatus(201)->json('data.id');

        // Branch 1 staff gets 403 on Branch 2 GR across all item routes
        $this->actingAs($this->staffB1, 'merchant');
        $this->getJson("/api/goods-receipts/{$grBranch2Id}")->assertStatus(403);
        $this->patchJson("/api/goods-receipts/{$grBranch2Id}", $this->validPayload([
            'warehouse_id' => 2,
            'branch_id' => 2,
        ]))->assertStatus(403);
        $this->deleteJson("/api/goods-receipts/{$grBranch2Id}")->assertStatus(403);
        $this->postJson("/api/goods-receipts/{$grBranch2Id}/post")->assertStatus(403);
        $this->postJson("/api/goods-receipts/{$grBranch2Id}/void", ['void_reason' => 'Cross branch'])->assertStatus(403);
        $this->get("/api/goods-receipts/{$grBranch2Id}/pdf")->assertStatus(403);

        // Merchant B owner gets 0 rows on index and 404 on Merchant A GR
        $this->actingAs($this->ownerB, 'merchant');
        $this->getJson('/api/goods-receipts')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0);

        $merchantBPayload = $this->validPayload([
            'supplier_id' => 2,
            'warehouse_id' => 3,
            'branch_id' => 3,
            'items' => [
                [
                    'product_variant_id' => 2,
                    'unit_id' => 1,
                    'unit_quantity' => 5,
                    'unit_price' => 1000,
                    'tax_rate' => 0,
                ],
            ],
        ]);
        $this->getJson("/api/goods-receipts/{$grBranch2Id}")->assertStatus(404);
        $this->patchJson("/api/goods-receipts/{$grBranch2Id}", $merchantBPayload)->assertStatus(404);
        $this->deleteJson("/api/goods-receipts/{$grBranch2Id}")->assertStatus(404);
        $this->postJson("/api/goods-receipts/{$grBranch2Id}/post")->assertStatus(404);
        $this->postJson("/api/goods-receipts/{$grBranch2Id}/void", ['void_reason' => 'Cross merchant'])->assertStatus(404);
        $this->get("/api/goods-receipts/{$grBranch2Id}/pdf")->assertStatus(404);

        $this->assertInstanceOf(GoodsReceipt::class, GoodsReceipt::withoutGlobalScopes()->find($grBranch2Id));
    }

    public function test_validation_cross_unit_receiving_over_receiving_and_post_sale_void_guards(): void
    {
        $this->actingAs($this->ownerA, 'merchant');

        // 1. Missing items & percent discount > 100 rejected (422)
        $this->postJson('/api/goods-receipts', [
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'receipt_date' => '2026-12-10',
            'discount_type' => 'percent',
            'discount_value' => 120,
            'items' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['discount_value', 'items']);

        // Create approved PO for 1 Box (= 12 Pcs)
        MerchantContext::set($this->merchantA);
        $poService = app(PurchaseOrderService::class);
        $po = $poService->approve($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-10', 'expected_date' => '2026-12-12'],
            [['product_variant_id' => 1, 'unit_id' => 2, 'unit_quantity' => '1', 'unit_price' => '12000']]
        ));
        $poItem = $po->items->firstOrFail();

        // 2. receipt_date < PO.order_date rejected (422)
        $this->actingAs($this->staffB1, 'merchant');
        $this->postJson('/api/goods-receipts', [
            'purchase_order_id' => $po->id,
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'receipt_date' => '2026-12-09',
            'items' => [[
                'purchase_order_item_id' => $poItem->id,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => 5,
                'unit_price' => 1000,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(422);

        // 3. Cross-unit partial GR 1: 5 Pcs of 1 Box (12 Pcs)
        $gr1Id = (int) $this->postJson('/api/goods-receipts', [
            'purchase_order_id' => $po->id,
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'receipt_date' => '2026-12-11',
            'items' => [[
                'purchase_order_item_id' => $poItem->id,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => 5,
                'unit_price' => 1000,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(201)->json('data.id');
        $this->postJson("/api/goods-receipts/{$gr1Id}/post")->assertStatus(200);

        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po->fresh()->status);
        $this->assertSame(0, bccomp('5.0000', (string) $poItem->fresh()->received_base_quantity, 4));

        // 4. Over-receiving (8 Pcs when only 7 Pcs remain) rejected (422)
        $this->postJson('/api/goods-receipts', [
            'purchase_order_id' => $po->id,
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'receipt_date' => '2026-12-12',
            'items' => [[
                'purchase_order_item_id' => $poItem->id,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => 8,
                'unit_price' => 1000,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(422);

        // 5. Partial GR 2 completes PO (7 Pcs -> total 12 Pcs)
        $gr2Id = (int) $this->postJson('/api/goods-receipts', [
            'purchase_order_id' => $po->id,
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'receipt_date' => '2026-12-12',
            'items' => [[
                'purchase_order_item_id' => $poItem->id,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => 7,
                'unit_price' => 1000,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(201)->json('data.id');
        $this->postJson("/api/goods-receipts/{$gr2Id}/post")->assertStatus(200);

        $this->assertSame(PurchaseOrderStatus::Received, $po->fresh()->status);
        $this->assertSame(0, bccomp('12.0000', (string) $poItem->fresh()->received_base_quantity, 4));

        // 6. Void reason < 3 chars rejected (422)
        $this->postJson("/api/goods-receipts/{$gr2Id}/void", ['void_reason' => 'ab'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['void_reason']);

        // 7. Deduct 10 Pcs via outbound mutation -> remaining 2 Pcs -> void GR 2 (7 Pcs) blocked (422)
        MerchantContext::set($this->merchantA);
        DB::transaction(function (): void {
            app(StockService::class)->recordMutation(
                warehouseId: 1,
                productVariantId: 1,
                baseQuantity: -10.0,
                mutationType: MutationType::SalesOut->value,
                referenceType: 'sales',
                referenceId: 99,
                referenceNumber: 'INV-SALE-99',
            );
        });
        $this->postJson("/api/goods-receipts/{$gr2Id}/void", ['void_reason' => 'Stok sudah terjual'])
            ->assertStatus(422);
    }

    public function test_full_http_lifecycle_invoiceable_pagination_sql_analytics_and_phase3_indexes(): void
    {
        $this->actingAs($this->ownerA, 'merchant');

        // 1. Options & Product Units
        $this->getJson('/api/goods-receipts/options')
            ->assertStatus(200)
            ->assertJsonPath('data.suppliers_has_more', false);
        $this->getJson('/api/goods-receipts/product-units?search=SKU-1')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Create approved PO for analytics OTIF & lead time testing (order 2026-12-01, expected 2026-12-05)
        MerchantContext::set($this->merchantA);
        $poService = app(PurchaseOrderService::class);
        $po = $poService->approve($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01', 'expected_date' => '2026-12-05'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000']]
        ));
        $poItem = $po->items->firstOrFail();

        // 2. Create -> Update -> Post -> Show -> PDF
        $this->actingAs($this->staffB1, 'merchant');
        $gr1Res = $this->postJson('/api/goods-receipts', $this->validPayload([
            'purchase_order_id' => $po->id,
            'receipt_date' => '2026-12-04',
            'delivery_note_number' => 'SJ-ALPHA-01',
            'items' => [[
                'purchase_order_item_id' => $poItem->id,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => 5,
                'unit_price' => 1000,
                'tax_rate' => 0,
            ]],
        ]))->assertStatus(201);
        $gr1Id = (int) $gr1Res->json('data.id');
        $gr1Num = (string) $gr1Res->json('data.document_number');

        $this->patchJson("/api/goods-receipts/{$gr1Id}", $this->validPayload([
            'purchase_order_id' => $po->id,
            'receipt_date' => '2026-12-04',
            'delivery_note_number' => 'SJ-ALPHA-02',
            'notes' => 'Revisi surat jalan',
            'items' => [[
                'purchase_order_item_id' => $poItem->id,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => 5,
                'unit_price' => 1000,
                'tax_rate' => 0,
            ]],
        ]))->assertStatus(200)->assertJsonPath('data.notes', 'Revisi surat jalan');

        $this->postJson("/api/goods-receipts/{$gr1Id}/post")
            ->assertStatus(200)
            ->assertJsonPath('data.status', DocumentStatus::Posted->value);

        $this->getJson("/api/goods-receipts/{$gr1Id}")
            ->assertStatus(200)
            ->assertJsonPath('data.branch_name', 'Cabang 1')
            ->assertJsonPath('data.is_invoiced', false);

        $pdfRes = $this->get("/api/goods-receipts/{$gr1Id}/pdf?download=1")->assertStatus(200);
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        // Second posted GR (for invoiceable pagination + search)
        $gr2Res = $this->postJson('/api/goods-receipts', $this->validPayload([
            'receipt_date' => '2026-12-06',
            'delivery_note_number' => 'SJ-BETA-99',
        ]))->assertStatus(201);
        $gr2Id = (int) $gr2Res->json('data.id');
        $this->postJson("/api/goods-receipts/{$gr2Id}/post")->assertStatus(200);

        // 3. Invoiceable pagination + search (requires purchase.invoice.create via Owner A)
        $this->actingAs($this->ownerA, 'merchant');
        $this->getJson('/api/purchase/goods-receipts/invoiceable?supplier_id=1&per_page=1&page=1')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.id', $gr1Id);

        $this->getJson("/api/purchase/goods-receipts/invoiceable?supplier_id=1&search={$gr1Num}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $gr1Id);

        $this->getJson('/api/purchase/goods-receipts/invoiceable?supplier_id=1&search=SJ-BETA-99')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $gr2Id);

        // 4. SQL Analytics aggregation (OTIF 100%, Lead Time 3.0 days for GR1; GR2 direct has null PO dates)
        MerchantContext::set($this->merchantA);
        $overview = app(PurchaseAnalyticsService::class)->overview('2026-12-01', '2026-12-31', 1);
        $vendor = collect($overview['vendors'])->firstWhere('supplier_id', 1);
        $this->assertNotNull($vendor);
        $this->assertSame(2, $vendor['receipt_count']);
        $this->assertSame(100.0, $vendor['on_time_delivery_rate']);
        $this->assertSame(3.0, $vendor['avg_lead_time_days']);

        // 5. Void GR 2 & Delete Draft GR 3 via HTTP
        $this->actingAs($this->staffB1, 'merchant');
        $this->postJson("/api/goods-receipts/{$gr2Id}/void", ['void_reason' => 'Salah kirim'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', DocumentStatus::Voided->value);

        $gr3Id = (int) $this->postJson('/api/goods-receipts', $this->validPayload())->assertStatus(201)->json('data.id');
        $this->deleteJson("/api/goods-receipts/{$gr3Id}")->assertStatus(204);
        $this->assertSoftDeleted('goods_receipts', ['id' => $gr3Id]);

        // 6. Phase 3 index migration up() and down() execute cleanly on SQLite
        $migration = require base_path('Modules/Purchase/database/migrations/2026_12_13_210000_add_phase3_query_indexes_to_goods_receipts_table.php');
        $migration->up();
        $this->assertTrue(Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_branch_index'));
        $this->assertTrue(Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_grand_total_index'));
        $this->assertTrue(Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_created_at_index'));
        $this->assertTrue(Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_uninvoiced_supplier_index'));
        $migration->down();
        $this->assertFalse(Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_branch_index'));
    }

    public function test_summary_endpoint_aggregates_counts_amounts_filters_and_branch_scope(): void
    {
        // Owner A creates 1 posted unbilled (5000), 1 posted invoiced (3000), 1 draft (2000) in Branch 1,
        // and 1 posted unbilled (9000) in Branch 2.
        $this->actingAs($this->ownerA, 'merchant');

        $b1PostedUnbilled = (int) $this->postJson('/api/goods-receipts', $this->validPayload())
            ->assertStatus(201)->json('data.id');
        $this->postJson("/api/goods-receipts/{$b1PostedUnbilled}/post")->assertStatus(200);

        $b1PostedInvoiced = (int) $this->postJson('/api/goods-receipts', $this->validPayload([
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 3, 'unit_price' => 1000, 'tax_rate' => 0]],
        ]))->assertStatus(201)->json('data.id');
        $this->postJson("/api/goods-receipts/{$b1PostedInvoiced}/post")->assertStatus(200);
        DB::table('goods_receipts')->where('id', $b1PostedInvoiced)->update(['purchase_invoice_id' => 999]);

        $this->postJson('/api/goods-receipts', $this->validPayload([
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 2, 'unit_price' => 1000, 'tax_rate' => 0]],
        ]))->assertStatus(201);

        $b2Posted = (int) $this->postJson('/api/goods-receipts', $this->validPayload([
            'warehouse_id' => 2,
            'branch_id' => 2,
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 9, 'unit_price' => 1000, 'tax_rate' => 0]],
        ]))->assertStatus(201)->json('data.id');
        $this->postJson("/api/goods-receipts/{$b2Posted}/post")->assertStatus(200);

        // Owner A sees both branches
        $this->getJson('/api/goods-receipts/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 4)
            ->assertJsonPath('data.draft_count', 1)
            ->assertJsonPath('data.posted_count', 3)
            ->assertJsonPath('data.voided_count', 0)
            ->assertJsonPath('data.unbilled_count', 2)
            ->assertJsonPath('data.invoiced_count', 1)
            ->assertJsonPath('data.posted_amount', '17000.00')
            ->assertJsonPath('data.unbilled_amount', '14000.00');

        // Filter invoiced=0 matches purchase_invoice_id IS NULL (2 posted unbilled + 1 draft)
        $this->getJson('/api/goods-receipts/summary?invoiced=0')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 3)
            ->assertJsonPath('data.draft_count', 1)
            ->assertJsonPath('data.unbilled_count', 2)
            ->assertJsonPath('data.unbilled_amount', '14000.00');

        // Staff Branch 1 sees ONLY Branch 1 documents
        $this->actingAs($this->staffB1, 'merchant')
            ->getJson('/api/goods-receipts/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 3)
            ->assertJsonPath('data.draft_count', 1)
            ->assertJsonPath('data.posted_count', 2)
            ->assertJsonPath('data.unbilled_count', 1)
            ->assertJsonPath('data.invoiced_count', 1)
            ->assertJsonPath('data.posted_amount', '8000.00')
            ->assertJsonPath('data.unbilled_amount', '5000.00');
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'branch_id' => 1,
            'receipt_date' => '2026-12-10',
            'is_tax_inclusive' => false,
            'items' => [
                [
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => 5,
                    'unit_price' => 1000,
                    'tax_rate' => 0,
                ],
            ],
        ], $overrides);
    }

    private function seedFixtures(): void
    {
        DB::table('merchants')->insert([
            [
                'id' => 1,
                'name' => 'Merchant A',
                'status' => 'active',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Merchant B',
                'status' => 'active',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner A', 'email' => 'ownera@test.local', 'password' => 'secret', 'is_all_branches' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Warehouse Staff B1', 'email' => 'staffb1@test.local', 'password' => 'secret', 'is_all_branches' => false],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'No Perm', 'email' => 'noperm@test.local', 'password' => 'secret', 'is_all_branches' => true],
            ['id' => 4, 'merchant_id' => 2, 'name' => 'Owner B', 'email' => 'ownerb@test.local', 'password' => 'secret', 'is_all_branches' => true],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
        $this->ownerA = User::query()->findOrFail(1);
        $this->staffB1 = User::query()->findOrFail(2);
        $this->noPermUser = User::query()->findOrFail(3);
        $this->ownerB = User::query()->findOrFail(4);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $perms = [];
        foreach ([
            'purchase.receipt.view',
            'purchase.receipt.create',
            'purchase.receipt.update',
            'purchase.receipt.delete',
            'purchase.receipt.post',
            'purchase.receipt.void',
        ] as $permName) {
            $perms[$permName] = Permission::create(['name' => $permName, 'guard_name' => 'merchant']);
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $ownerRoleA = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $this->ownerA->assignRole($ownerRoleA);

        $staffRoleB1 = Role::create(['name' => 'warehouse_b1', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $staffRoleB1->givePermissionTo(array_values($perms));
        $this->staffB1->assignRole($staffRoleB1);

        app(PermissionRegistrar::class)->setPermissionsTeamId(2);
        $ownerRoleB = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 2]);
        $this->ownerB->assignRole($ownerRoleB);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang 1', 'code' => 'CB1', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang 2', 'code' => 'CB2', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Cabang B', 'code' => 'CBB', 'is_active' => true],
        ]);
        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Gudang 1', 'code' => 'GD1', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Gudang 2', 'code' => 'GD2', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Gudang B', 'code' => 'GDB', 'is_active' => true],
        ]);
        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 2, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 2, 'branch_id' => 3, 'warehouse_id' => 3, 'is_primary' => true, 'is_active' => true],
        ]);
        DB::table('user_branches')->insert([
            ['merchant_id' => 1, 'user_id' => 2, 'branch_id' => 1],
        ]);
        DB::table('suppliers')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Supplier A', 'code' => 'SUP-A', 'payment_term_days' => 14, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Supplier B', 'code' => 'SUP-B', 'payment_term_days' => 14, 'is_active' => true],
        ]);
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Produk 1', 'type' => 'product', 'track_stock' => true, 'track_expiry' => false, 'can_be_purchased' => true, 'tax_rate' => 0, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Produk B', 'type' => 'product', 'track_stock' => true, 'track_expiry' => false, 'can_be_purchased' => true, 'tax_rate' => 0, 'is_active' => true],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Varian 1', 'sku' => 'SKU-1', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'product_id' => 2, 'name' => 'Varian B', 'sku' => 'SKU-B', 'is_active' => true],
        ]);
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true],
            ['id' => 2, 'merchant_id' => null, 'name' => 'Box', 'code' => 'BOX', 'is_active' => true],
        ]);
        DB::table('product_variant_units')->insert([
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'is_base' => true, 'cost' => 1000, 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 2, 'is_base' => false, 'cost' => 12000, 'is_active' => true],
            ['merchant_id' => 2, 'product_variant_id' => 2, 'unit_id' => 1, 'is_base' => true, 'cost' => 1000, 'is_active' => true],
        ]);
        DB::table('product_unit_conversions')->insert([
            ['merchant_id' => 1, 'product_id' => 1, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true],
            ['merchant_id' => 1, 'product_id' => 1, 'unit_id' => 2, 'conversion_value' => 12, 'is_base' => false],
            ['merchant_id' => 2, 'product_id' => 2, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true],
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('ulid')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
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
            $table->unsignedInteger('payment_term_days')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_supplier', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('supplier_sku')->nullable();
            $table->decimal('contract_price', 15, 4)->nullable();
            $table->decimal('last_purchase_price', 15, 4)->nullable();
            $table->timestamp('last_purchased_at')->nullable();
            $table->decimal('min_order_qty', 15, 4)->nullable();
            $table->unsignedInteger('lead_time_days')->nullable();
            $table->boolean('is_preferred')->default(false);
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('track_stock')->default(true);
            $table->boolean('track_expiry')->default(false);
            $table->boolean('can_be_purchased')->default(true);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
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
            $table->decimal('cost', 15, 4)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 6)->default(1);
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
        Schema::create('stock_batch_deductions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('stock_mutation_id')->nullable();
            $table->unsignedBigInteger('stock_batch_id');
            $table->decimal('quantity', 15, 4);
            $table->timestamps();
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
        Schema::create('purchase_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_type', 32);
            $table->string('period_key', 16);
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->timestamps();
            $table->unique(['merchant_id', 'document_type', 'period_key'], 'purchase_doc_sequences_unique');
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
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->string('close_reason', 255)->nullable();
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
        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->string('document_number', 50);
            $table->date('invoice_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('payment_status', 20)->default('unpaid');
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('balance_amount', 18, 4)->default(0);
            $table->decimal('price_variance_total', 18, 4)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('document_number', 50)->nullable();
            $table->date('return_date')->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('settlement_method', 30)->nullable();
            $table->string('reason_code', 30)->nullable();
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_return_id');
            $table->unsignedBigInteger('goods_receipt_item_id');
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->decimal('unit_quantity', 15, 4)->default(0);
            $table->decimal('base_quantity', 15, 4)->default(0);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->string('reason')->nullable();
            $table->timestamps();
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
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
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
