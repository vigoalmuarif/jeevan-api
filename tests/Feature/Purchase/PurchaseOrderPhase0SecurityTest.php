<?php

declare(strict_types=1);

namespace Tests\Feature\Purchase;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Helpers\MerchantContext;
use Modules\ExtPurchaseRequest\Enums\PurchaseRequestStatus;
use Modules\ExtPurchaseRequest\Services\PurchaseRequestService;
use Modules\Merchant\Models\Merchant;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Purchase\Enums\PurchaseOrderStatus;
use Modules\Purchase\Enums\ReturnReason;
use Modules\Purchase\Enums\SettlementMethod;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\PurchaseApprovalRule;
use Modules\Purchase\Services\GoodsReceiptService;
use Modules\Purchase\Services\PurchaseApprovalService;
use Modules\Purchase\Services\PurchaseAttachmentService;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\Purchase\Services\PurchasePdfService;
use Modules\Purchase\Services\PurchaseReturnService;
use Modules\Purchase\Transformers\PurchaseOrderResource;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PurchaseOrderPhase0SecurityTest extends TestCase
{
    private Merchant $merchantA;

    private User $ownerUser;

    private User $userBranch1;

    private User $userBranch1Approver;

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

    public function test_po_sec_001_attachments_enforce_per_document_rbac_branch_isolation_and_immutability(): void
    {
        Storage::fake('local');

        $prOnlyPermView = Permission::create(['name' => 'purchase.request.view', 'guard_name' => 'merchant']);
        $prOnlyPermCreate = Permission::create(['name' => 'purchase.request.create', 'guard_name' => 'merchant']);
        $poPermView = Permission::create(['name' => 'purchase.order.view', 'guard_name' => 'merchant']);
        $poPermUpdate = Permission::create(['name' => 'purchase.order.update', 'guard_name' => 'merchant']);
        $poPermDelete = Permission::create(['name' => 'purchase.order.delete', 'guard_name' => 'merchant']);

        $prRole = Role::create(['name' => 'pr_requester', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $prRole->givePermissionTo([$prOnlyPermView, $prOnlyPermCreate]);

        $poRole = Role::create(['name' => 'po_staff', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $poRole->givePermissionTo([$poPermView, $poPermUpdate, $poPermDelete]);

        // Owner creates PO in Branch 1 and Branch 2
        $this->actingAs($this->ownerUser, 'merchant');
        $poService = app(PurchaseOrderService::class);
        $attachService = app(PurchaseAttachmentService::class);

        $poBranch1 = $poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );
        $poBranch2 = $poService->create(
            ['branch_id' => 2, 'supplier_id' => 1, 'warehouse_id' => 2, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );

        // 1. User with ONLY PR permissions CANNOT list or upload PO attachments (403)
        $this->userBranch1->assignRole($prRole);
        $this->actingAs($this->userBranch1->fresh(), 'merchant');

        try {
            $attachService->list('purchase_order', $poBranch1->id);
            $this->fail('User with only PR permissions must get 403 listing PO attachments.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        try {
            $attachService->upload(
                'purchase_order',
                $poBranch1->id,
                UploadedFile::fake()->create('hijack.pdf', 10, 'application/pdf')
            );
            $this->fail('User with only PR permissions must get 403 uploading PO attachments.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // 2. Grant PO role to userBranch1: can upload/list on Branch 1 Draft PO, blocked (403) on Branch 2 PO
        $this->userBranch1->syncRoles([$poRole]);
        $this->actingAs($this->userBranch1->fresh(), 'merchant');

        $uploaded = $attachService->upload(
            'purchase_order',
            $poBranch1->id,
            UploadedFile::fake()->create('quote.pdf', 10, 'application/pdf'),
            'Quotation'
        );
        $this->assertCount(1, $attachService->list('purchase_order', $poBranch1->id));

        try {
            $attachService->list('purchase_order', $poBranch2->id);
            $this->fail('User scoped to Branch 1 must get 403 on Branch 2 PO attachments.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // 3. Approve PO Branch 1 -> upload allowed while open, delete blocked (immutable after approval)
        $this->actingAs($this->ownerUser, 'merchant');
        $poService->approve($poBranch1);

        $this->actingAs($this->userBranch1->fresh(), 'merchant');
        try {
            $attachService->delete((int) $uploaded->id);
            $this->fail('Deleting attachment on Approved PO must throw PurchaseRuleException.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('disetujui', $e->getMessage());
        }

        // 4. Close PO Branch 1 -> upload also blocked
        $this->actingAs($this->ownerUser, 'merchant');
        $poService->close($poBranch1);

        $this->actingAs($this->userBranch1->fresh(), 'merchant');
        try {
            $attachService->upload(
                'purchase_order',
                $poBranch1->id,
                UploadedFile::fake()->create('late.pdf', 10, 'application/pdf')
            );
            $this->fail('Uploading attachment to Closed PO must throw PurchaseRuleException.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('ditutup', $e->getMessage());
        }
    }

    public function test_po_sec_002_multi_level_approval_blocks_same_user_approving_two_levels_when_separate_approver_enabled(): void
    {
        $this->enableSeparateApprover();

        $roleLv1 = Role::create(['name' => 'supervisor', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $roleLv2 = Role::create(['name' => 'finance_mgr', 'guard_name' => 'merchant', 'merchant_id' => 1]);

        $approvals = app(PurchaseApprovalService::class);
        $poService = app(PurchaseOrderService::class);

        $approvals->createRule([
            'document_type' => PurchaseApprovalRule::DOC_PURCHASE_ORDER,
            'level' => 1,
            'name' => 'Level 1 Supervisor',
            'role_id' => $roleLv1->id,
            'is_active' => true,
        ]);
        $approvals->createRule([
            'document_type' => PurchaseApprovalRule::DOC_PURCHASE_ORDER,
            'level' => 2,
            'name' => 'Level 2 Finance',
            'role_id' => $roleLv2->id,
            'is_active' => true,
        ]);

        // userBranch1Approver holds BOTH roles
        $this->userBranch1Approver->assignRole([$roleLv1, $roleLv2]);

        // userBranch2 holds Level 2 role (acting as independent final approver via owner or all-branch approver)
        $userFinal = User::create([
            'merchant_id' => 1,
            'name' => 'Final Approver',
            'email' => 'final@test.local',
            'password' => 'secret',
            'is_all_branches' => true,
        ]);
        $userFinal->assignRole($roleLv2);

        $this->actingAs($this->userBranch1, 'merchant');
        $po = $poService->submit($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000']]
        ));
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $po->status);

        // Same user approves Level 1 -> succeeds, moves to Level 2
        $this->actingAs($this->userBranch1Approver->fresh(), 'merchant');
        $afterLv1 = $poService->approve($po, 'OK Lv1');
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $afterLv1->status);

        // Same user attempts to approve Level 2 -> MUST BE BLOCKED by distinct approver SoD
        try {
            $poService->approve($afterLv1, 'Self-approve Lv2');
            $this->fail('Same user must NOT approve two levels in the same PO cycle when separate_approver=true.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Pemisahan tugas', $e->getMessage());
        }

        // Different user with Level 2 role approves -> Approved
        $this->actingAs($userFinal->fresh(), 'merchant');
        $final = $poService->approve($afterLv1, 'OK Lv2');
        $this->assertSame(PurchaseOrderStatus::Approved, $final->status);
    }

    public function test_po_sec_003_branch_scoping_blocks_cross_branch_po_access_and_mutations(): void
    {
        $poService = app(PurchaseOrderService::class);
        $pdfService = app(PurchasePdfService::class);

        // Owner creates PO in Branch 1 and PO in Branch 2
        $this->actingAs($this->ownerUser, 'merchant');
        $poB1 = $poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );
        $poB2 = $poService->create(
            ['branch_id' => 2, 'supplier_id' => 1, 'warehouse_id' => 2, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );
        $poService->approve($poService->create(
            ['branch_id' => 2, 'supplier_id' => 1, 'warehouse_id' => 2, 'order_date' => '2026-12-02'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        ));

        // Switch to non-owner Branch 1 user
        $this->actingAs($this->userBranch1, 'merchant');

        // List & Receivable & Options ONLY show Branch 1
        $paginated = $poService->getPaginated(Request::create('/api/purchase/orders', 'GET'));
        $this->assertSame([$poB1->id], $paginated->getCollection()->pluck('id')->all());

        $receivable = $poService->getReceivable();
        $this->assertCount(0, $receivable);

        $options = $poService->getOptions();
        $this->assertSame([1], collect($options['branches'])->pluck('id')->all());
        $this->assertSame([1], collect($options['warehouses'])->pluck('id')->all());

        // Cross-branch read, PDF, update, delete, submit, approve, cancel all fail with 403
        foreach ([
            fn () => $poService->find($poB2->id),
            fn () => $pdfService->purchaseOrder($poB2->id),
            fn () => $poService->create(['branch_id' => 2, 'supplier_id' => 1, 'warehouse_id' => 2, 'order_date' => '2026-12-01'], [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '1', 'unit_price' => '1000']]),
            fn () => $poService->update($poB2, ['branch_id' => 2, 'supplier_id' => 1, 'warehouse_id' => 2, 'order_date' => '2026-12-01'], [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '2', 'unit_price' => '1000']]),
            fn () => $poService->delete($poB2),
            fn () => $poService->submit($poB2),
            fn () => $poService->approve($poB2),
            fn () => $poService->cancel($poB2, 'Cancel cross branch'),
        ] as $call) {
            try {
                $call();
                $this->fail('Cross-branch PO operation must be denied with 403.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_po_sec_004_auto_derives_branch_id_from_warehouse_and_prevents_approval_rule_bypass(): void
    {
        $approvals = app(PurchaseApprovalService::class);
        $poService = app(PurchaseOrderService::class);

        // Rule configured ONLY for Branch 1
        $approvals->createRule([
            'document_type' => PurchaseApprovalRule::DOC_PURCHASE_ORDER,
            'branch_id' => 1,
            'level' => 1,
            'name' => 'Branch 1 Manager Approval',
            'user_id' => $this->userBranch1Approver->id,
            'is_active' => true,
        ]);

        // Create PO omitting branch_id while targeting Warehouse 1 (linked to Branch 1)
        $this->actingAs($this->userBranch1, 'merchant');
        $po = $poService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );

        $this->assertSame(1, (int) $po->branch_id);

        $submitted = $poService->submit($po);
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $submitted->status);

        // Even if a legacy row has branch_id = NULL in DB, submit() resolves branch from warehouse_id and enforces Branch 1 rule
        $legacyPo = $poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );
        DB::table('purchase_orders')->where('id', $legacyPo->id)->update(['branch_id' => null]);

        $this->actingAs($this->ownerUser, 'merchant');
        $submittedLegacy = $poService->submit($legacyPo->fresh());
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $submittedLegacy->status);
    }

    public function test_po_sec_005_sod_on_reject_revision_preserves_updated_by_and_blocks_direct_approve_on_draft_with_matrix(): void
    {
        $this->enableSeparateApprover();
        $poService = app(PurchaseOrderService::class);

        // 1. Without matrix: maker submits own PO -> PendingApproval
        $this->actingAs($this->userBranch1, 'merchant');
        $po = $poService->submit($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        ));
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $po->status);

        // Maker CANNOT reject or requestRevision on own PO
        foreach ([
            fn () => $poService->reject($po, 'Self reject'),
            fn () => $poService->requestRevision($po, 'Self revision'),
        ] as $selfDecision) {
            try {
                $selfDecision();
                $this->fail('Maker must not decide (reject/requestRevision) own PO when separate_approver=true.');
            } catch (PurchaseRuleException $e) {
                $this->assertStringContainsString('Pemisahan tugas', $e->getMessage());
            }
        }

        // 2. Approver requests revision -> updated_by MUST remain maker (userBranch1), NOT approver!
        $this->actingAs($this->userBranch1Approver, 'merchant');
        $revPo = $poService->requestRevision($po, 'Periksa harga lagi');
        $this->assertSame(PurchaseOrderStatus::RevisionRequested, $revPo->status);
        $this->assertSame($this->userBranch1->id, (int) $revPo->fresh()->updated_by);

        // Maker resubmits without editing -> Approver CAN still approve cleanly
        $this->actingAs($this->userBranch1, 'merchant');
        $resubmitted = $poService->submit($revPo);
        $this->assertSame(PurchaseOrderStatus::PendingApproval, $resubmitted->status);

        $this->actingAs($this->userBranch1Approver, 'merchant');
        $approved = $poService->approve($resubmitted);
        $this->assertSame(PurchaseOrderStatus::Approved, $approved->status);

        // 3. With matrix active, calling approve() directly on Draft PO must be rejected (must submit first)
        app(PurchaseApprovalService::class)->createRule([
            'document_type' => PurchaseApprovalRule::DOC_PURCHASE_ORDER,
            'branch_id' => 1,
            'level' => 1,
            'name' => 'Matrix Rule',
            'user_id' => $this->userBranch1Approver->id,
            'is_active' => true,
        ]);

        $this->actingAs($this->userBranch1, 'merchant');
        $draftPo = $poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );

        $this->actingAs($this->userBranch1Approver, 'merchant');
        try {
            $poService->approve($draftPo);
            $this->fail('Direct approve() on Draft PO with approval matrix must require submit() first.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('submit', $e->getMessage());
        }
    }

    public function test_po_be_001_purchase_order_resource_converts_return_quantity_when_gr_unit_differs_from_po_unit(): void
    {
        // Add Box unit (unit_id = 2, conversion_value = 12 Pcs)
        DB::table('units')->insert(['id' => 2, 'merchant_id' => null, 'name' => 'Box', 'code' => 'BOX', 'is_active' => true]);
        DB::table('product_variant_units')->insert([
            'merchant_id' => 1,
            'product_variant_id' => 1,
            'unit_id' => 2,
            'is_base' => false,
            'cost' => 12000,
            'is_active' => true,
        ]);
        DB::table('product_unit_conversions')->insert([
            'merchant_id' => 1,
            'product_id' => 1,
            'unit_id' => 2,
            'conversion_value' => 12,
            'is_base' => false,
        ]);

        $this->actingAs($this->ownerUser, 'merchant');
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);
        $retService = app(PurchaseReturnService::class);

        // PO orders 10 Box (= 120 Pcs base)
        $po = $poService->approve($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 2, 'unit_quantity' => '10', 'unit_price' => '12000', 'tax_rate' => '0']]
        ));
        $poItemId = (int) $po->items()->firstOrFail()->id;

        // GR receives 60 Pcs (= 5 Box)
        $gr = $grService->post($grService->create(
            ['branch_id' => 1, 'purchase_order_id' => $po->id, 'supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-02'],
            [['purchase_order_item_id' => $poItemId, 'product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '60', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $grItemId = (int) $gr->items()->firstOrFail()->id;

        // Return 12 Pcs (= 1 Box)
        $retService->post($retService->create(
            [
                'goods_receipt_id' => $gr->id,
                'branch_id' => 1,
                'return_date' => '2026-12-03',
                'settlement_method' => SettlementMethod::CreditBalance->value,
                'reason_code' => ReturnReason::Damaged->value,
            ],
            [['goods_receipt_item_id' => $grItemId, 'unit_quantity' => '12']]
        ));

        $payload = (new PurchaseOrderResource($poService->find($po->id)))->resolve();
        $itemPayload = $payload['items'][0];

        $this->assertSame(5.0, $itemPayload['received_unit_quantity']);
        $this->assertSame(12.0, $itemPayload['returned_base_quantity']);
        $this->assertSame(1.0, $itemPayload['returned_unit_quantity']);
        $this->assertSame(4.0, $itemPayload['net_received_unit_quantity']);
        $this->assertSame(1.0, $payload['total_returned_items']);
    }

    public function test_po_be_002_partial_close_releases_unreceived_pr_qty_and_void_gr_on_closed_po_releases_remaining(): void
    {
        $this->enablePurchaseRequests();

        $this->actingAs($this->ownerUser, 'merchant');
        $prService = app(PurchaseRequestService::class);
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);

        $pr = $prService->create(
            ['branch_id' => 1, 'warehouse_id' => 1, 'request_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '100', 'estimated_unit_price' => '1000']]
        );
        $pr = $prService->approve($prService->submit($pr));
        $prItemId = (int) $pr->items()->firstOrFail()->id;

        // Convert full 100 pcs to PO
        $po = $prService->convertToOrders([[
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'branch_id' => 1,
            'order_date' => '2026-12-01',
            'items' => [[
                'purchase_request_item_id' => $prItemId,
                'unit_id' => 1,
                'unit_quantity' => '100',
                'unit_price' => '1000',
            ]],
        ]])->first();

        $this->assertSame(PurchaseRequestStatus::Ordered, $pr->fresh()->status);
        $po = $poService->approve($po);
        $poItemId = (int) $po->items()->firstOrFail()->id;

        // Receive 40 pcs -> PartiallyReceived
        $gr = $grService->post($grService->create(
            ['branch_id' => 1, 'purchase_order_id' => $po->id, 'supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-02'],
            [['purchase_order_item_id' => $poItemId, 'product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '40', 'unit_price' => '1000']]
        ));
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po->fresh()->status);

        // Close PO -> unreceived 60 pcs MUST be released back to PR
        $closedPo = $poService->close($po);
        $this->assertSame(PurchaseOrderStatus::Closed, $closedPo->status);
        $this->assertSame('40.0000', (string) $pr->items()->firstOrFail()->ordered_base_quantity);
        $this->assertSame(PurchaseRequestStatus::PartiallyOrdered, $pr->fresh()->status);

        // Remaining 60 pcs can now be converted into a second PO!
        $po2 = $prService->convertToOrders([[
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'branch_id' => 1,
            'order_date' => '2026-12-03',
            'items' => [[
                'purchase_request_item_id' => $prItemId,
                'unit_id' => 1,
                'unit_quantity' => '60',
                'unit_price' => '1000',
            ]],
        ]])->first();
        $this->assertSame('100.0000', (string) $pr->items()->firstOrFail()->ordered_base_quantity);
        $this->assertSame(PurchaseRequestStatus::Ordered, $pr->fresh()->status);

        // Voiding the 40-pcs GR on the closed PO releases those 40 pcs back to PR as well
        $grService->void($gr, 'Barang dikembalikan penuh');
        $this->assertSame('60.0000', (string) $pr->items()->firstOrFail()->ordered_base_quantity);
        $this->assertSame(PurchaseRequestStatus::PartiallyOrdered, $pr->fresh()->status);
        $this->assertNotNull($po2->id);
    }

    public function test_po_be_003_delete_rejects_revision_requested_po_but_allows_draft(): void
    {
        $this->enableSeparateApprover();
        $poService = app(PurchaseOrderService::class);

        $this->actingAs($this->userBranch1, 'merchant');
        $po = $poService->submit($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        ));

        $this->actingAs($this->userBranch1Approver, 'merchant');
        $revPo = $poService->requestRevision($po, 'Revisi catatan');
        $this->assertSame(PurchaseOrderStatus::RevisionRequested, $revPo->status);

        $this->actingAs($this->userBranch1, 'merchant');
        try {
            $poService->delete($revPo);
            $this->fail('Deleting a RevisionRequested PO must be rejected.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('draft', $e->getMessage());
        }

        // Draft PO delete still succeeds
        $draft = $poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );
        $poService->delete($draft);
        $this->assertSoftDeleted('purchase_orders', ['id' => $draft->id]);
    }

    private function enableSeparateApprover(): void
    {
        $meta = $this->merchantA->metadata ?? [];
        $meta['purchase']['separate_approver'] = true;
        $this->merchantA->update(['metadata' => $meta]);
        $this->merchantA = $this->merchantA->fresh();
        MerchantContext::set($this->merchantA);
    }

    private function enablePurchaseRequests(): void
    {
        $meta = $this->merchantA->metadata ?? [];
        $meta['purchase']['request_enabled'] = true;
        $this->merchantA->update(['metadata' => $meta]);
        $this->merchantA = $this->merchantA->fresh();
        MerchantContext::set($this->merchantA);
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
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Approver Branch 1', 'email' => 'b1app@test.local', 'password' => 'secret', 'is_all_branches' => false],
            ['id' => 4, 'merchant_id' => 1, 'name' => 'Staff Branch 2', 'email' => 'b2@test.local', 'password' => 'secret', 'is_all_branches' => false],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->ownerUser = User::query()->findOrFail(1);
        $this->userBranch1 = User::query()->findOrFail(2);
        $this->userBranch1Approver = User::query()->findOrFail(3);
        $this->userBranch2 = User::query()->findOrFail(4);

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
            ['merchant_id' => 1, 'user_id' => 3, 'branch_id' => 1],
            ['merchant_id' => 1, 'user_id' => 4, 'branch_id' => 2],
        ]);

        DB::table('suppliers')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Supplier A', 'code' => 'SUP-A', 'payment_term_days' => 14, 'is_active' => true]);
        DB::table('products')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Produk 1', 'type' => 'product', 'track_stock' => true, 'tax_rate' => 0, 'is_active' => true]);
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
        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('stock_request_id')->nullable();
            $table->string('document_number', 50);
            $table->string('source', 30)->default('manual');
            $table->date('request_date');
            $table->date('required_date')->nullable();
            $table->string('status', 30)->default('draft');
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
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_request_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_request_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 18, 4);
            $table->decimal('conversion_rate', 18, 6)->default(1);
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('ordered_base_quantity', 18, 4)->default(0);
            $table->decimal('on_hand_base_quantity', 18, 4)->default(0);
            $table->unsignedBigInteger('suggested_supplier_id')->nullable();
            $table->decimal('estimated_unit_price', 18, 4)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('purchase_request_order_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_request_item_id');
            $table->unsignedBigInteger('purchase_order_item_id');
            $table->decimal('base_quantity', 18, 4);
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
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedBigInteger('purchase_invoice_id')->nullable();
            $table->unsignedBigInteger('purchase_payment_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('document_number', 50);
            $table->date('return_date');
            $table->string('settlement_method', 30);
            $table->string('refund_method', 30)->nullable();
            $table->string('refund_account_name', 120)->nullable();
            $table->string('refund_reference_number', 100)->nullable();
            $table->date('refund_received_at')->nullable();
            $table->decimal('refund_amount', 18, 4)->nullable()->default(0);
            $table->string('reason_code', 30);
            $table->string('status', 20)->default('draft');
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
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
        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_return_id');
            $table->unsignedBigInteger('goods_receipt_item_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 15, 4);
            $table->decimal('conversion_rate', 15, 4)->default(1);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
        Schema::create('supplier_credit_balances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('supplier_id');
            $table->decimal('balance', 18, 4)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'supplier_id']);
        });
        Schema::create('supplier_credit_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('mutation_type', 40);
            $table->decimal('amount', 18, 4);
            $table->decimal('balance_before', 18, 4);
            $table->decimal('balance_after', 18, 4);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 50)->nullable();
            $table->string('payment_method', 30)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('purchase_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_type', 30);
            $table->unsignedBigInteger('document_id');
            $table->string('label', 120)->nullable();
            $table->string('original_name', 255);
            $table->string('disk', 30)->default('local');
            $table->string('path', 500);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedBigInteger('uploaded_by')->nullable();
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
    }
}
