<?php

declare(strict_types=1);

namespace Tests\Feature\Purchase;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\ExtPurchaseRequest\Services\PurchaseRequestOrderLinker;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Services\ModuleEntitlementService;
use Modules\Purchase\Contracts\PurchaseOrderRequestLinkResolver;
use Modules\Purchase\Enums\PurchaseOrderStatus;
use Modules\Purchase\Models\PurchaseApprovalRule;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Services\NullPurchaseOrderRequestLinkResolver;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\User\Models\User;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PurchaseOrderPhase2ArchitectureAndUXTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private User $staffB1;

    private User $approverA;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        config()->set('permission.teams', true);
        config()->set('permission.column_names.team_foreign_key', 'merchant_id');

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
        $this->seedFixtures();

        $mockEntitlement = $this->createMock(ModuleEntitlementService::class);
        $mockEntitlement->method('isEntitled')->willReturnCallback(
            fn (Merchant $m, string $code): bool => $code === 'purchase' && in_array((int) $m->id, [1, 2], true)
        );
        $this->app->instance(ModuleEntitlementService::class, $mockEntitlement);

        MerchantContext::set($this->merchantA);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->merchantA->id);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_po_be_005_no_circular_ext_purchase_request_dependency_in_purchase_module(): void
    {
        $purchaseAppDir = base_path('Modules/Purchase/app');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($purchaseAppDir));
        $offendingFiles = [];

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            if ($contents !== false && str_contains($contents, 'Modules\\ExtPurchaseRequest')) {
                $offendingFiles[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offendingFiles, 'Modules/Purchase/app should not reference Modules\\ExtPurchaseRequest directly.');

        $resolved = app(PurchaseOrderRequestLinkResolver::class);
        $this->assertInstanceOf(PurchaseRequestOrderLinker::class, $resolved);

        $nullResolver = new NullPurchaseOrderRequestLinkResolver;
        $dummyOrder = new PurchaseOrder;
        $this->assertFalse($nullResolver->hasLinks($dummyOrder));
        $this->assertSame([], $nullResolver->getLinkedRequestsForOrder($dummyOrder));
    }

    public function test_po_be_006_error_envelope_and_form_request_validation(): void
    {
        $this->actingAs($this->ownerA, 'merchant');

        // Create & submit PO that enters pending_approval via approval rule
        DB::table('purchase_approval_rules')->insert([
            'merchant_id' => 1,
            'document_type' => PurchaseApprovalRule::DOC_PURCHASE_ORDER,
            'name' => 'Approval Rule B1',
            'level' => 1,
            'min_amount' => 0,
            'role_id' => 1,
            'is_active' => true,
        ]);

        $poId = (int) $this->postJson('/api/purchase/orders', $this->validPayload())->assertStatus(201)->json('data.id');
        $this->actingAs($this->staffB1, 'merchant');
        $this->postJson("/api/purchase/orders/{$poId}/submit")->assertStatus(200);

        // Reject & request-revision require min:3 characters
        $this->actingAs($this->approverA, 'merchant');
        $this->postJson("/api/purchase/orders/{$poId}/reject", ['reason' => 'ab'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->postJson("/api/purchase/orders/{$poId}/request-revision", ['reason' => 'ok'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        // Domain rule violation includes standardized API_SPEC error envelope alongside message/errors
        $this->postJson("/api/purchase/orders/{$poId}/close")
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['success', 'message', 'errors', 'error' => ['code', 'message', 'details']]);

        // Show detail includes product_id and closure audit keys without DB errors
        $this->getJson("/api/purchase/orders/{$poId}")
            ->assertStatus(200)
            ->assertJsonPath('data.items.0.product_id', 1)
            ->assertJsonStructure([
                'data' => ['closed_at', 'closed_by_name', 'close_reason'],
            ]);
    }

    public function test_po_be_007_duplicate_variant_rejected_close_audit_and_pdf_watermark(): void
    {
        $this->actingAs($this->ownerA, 'merchant');

        // Duplicate product_variant_id is rejected at FormRequest layer
        $dupPayload = $this->validPayload([
            'items' => [
                [
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => 2,
                    'unit_price' => 1000,
                    'tax_rate' => 0,
                ],
                [
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => 3,
                    'unit_price' => 1000,
                    'tax_rate' => 0,
                ],
            ],
        ]);

        $this->postJson('/api/purchase/orders', $dupPayload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.product_variant_id', 'items.1.product_variant_id']);

        // Create Draft PO and check PDF watermark + supplier address + creator name
        $poId = (int) $this->postJson('/api/purchase/orders', $this->validPayload())->assertStatus(201)->json('data.id');
        MerchantContext::set($this->merchantA);
        $draftOrder = app(PurchaseOrderService::class)->find($poId);

        $draftHtml = view('purchase::pdf.purchase-order', [
            'documentTitle' => 'PURCHASE ORDER',
            'documentNumber' => $draftOrder->document_number,
            'status' => $draftOrder->status->value,
            'statusLabel' => $draftOrder->status->label(),
            'order' => $draftOrder,
            'company' => [
                'name' => 'Merchant A',
                'address' => 'Jakarta',
                'phone' => '0812',
                'email' => 'a@test.local',
                'tax_number' => null,
                'footer_note' => 'Dokumen diterbitkan secara elektronik.',
            ],
            'printedAt' => now()->format('d/m/Y H:i'),
        ])->render();

        $this->assertStringContainsString('DRAFT — BELUM DISETUJUI', $draftHtml);
        $this->assertStringContainsString('Jl. Sudirman No. 10', $draftHtml);
        $this->assertStringContainsString('Tempo 14 Hari', $draftHtml);
        $this->assertStringContainsString('Owner A', $draftHtml);

        // Submit as maker enters pending_approval under separate_approver=true; another approver approves, then Owner A closes
        $this->postJson("/api/purchase/orders/{$poId}/submit")
            ->assertStatus(200)
            ->assertJsonPath('data.status', PurchaseOrderStatus::PendingApproval->value);

        $this->actingAs($this->approverA, 'merchant');
        $this->postJson("/api/purchase/orders/{$poId}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', PurchaseOrderStatus::Approved->value);

        $this->actingAs($this->ownerA, 'merchant');

        $this->postJson("/api/purchase/orders/{$poId}/close", ['reason' => 'Supplier menghentikan pengiriman sisa'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', PurchaseOrderStatus::Closed->value)
            ->assertJsonPath('data.closed_by_name', 'Owner A')
            ->assertJsonPath('data.close_reason', 'Supplier menghentikan pengiriman sisa');

        $closed = PurchaseOrder::withoutGlobalScopes()->findOrFail($poId);
        $this->assertNotNull($closed->closed_at);
        $this->assertSame($this->ownerA->id, $closed->closed_by);
        $this->assertSame('Supplier menghentikan pengiriman sisa', $closed->close_reason);
    }

    public function test_kpi_summary_paginated_filters_and_supplier_search(): void
    {
        // PO 1: Draft in Branch 1, Supplier Alfa (ID 1), 10,000
        DB::table('purchase_orders')->insert([
            'id' => 101,
            'merchant_id' => 1,
            'branch_id' => 1,
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'document_number' => 'PO-20261201-0001',
            'order_date' => '2026-12-01',
            'expected_date' => '2026-12-10',
            'status' => PurchaseOrderStatus::Draft->value,
            'grand_total' => 10000,
            'created_by' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // PO 2: Pending Approval in Branch 1, Supplier Beta (ID 2), 25,000 (created by staffB1, approvable by approverA)
        DB::table('purchase_orders')->insert([
            'id' => 102,
            'merchant_id' => 1,
            'branch_id' => 1,
            'supplier_id' => 2,
            'warehouse_id' => 1,
            'document_number' => 'PO-20261205-0002',
            'order_date' => '2026-12-05',
            'expected_date' => '2026-12-15',
            'status' => PurchaseOrderStatus::PendingApproval->value,
            'grand_total' => 25000,
            'created_by' => 2,
            'submitted_by' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // PO 3: Partially received (50%) & OVERDUE in Branch 1, Supplier Alfa (ID 1), 40,000
        DB::table('purchase_orders')->insert([
            'id' => 103,
            'merchant_id' => 1,
            'branch_id' => 1,
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'document_number' => 'PO-20261206-0003',
            'order_date' => '2026-12-06',
            'expected_date' => today()->subDays(2)->toDateString(),
            'status' => PurchaseOrderStatus::PartiallyReceived->value,
            'grand_total' => 40000,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('purchase_order_items')->insert([
            'merchant_id' => 1,
            'purchase_order_id' => 103,
            'product_variant_id' => 1,
            'unit_id' => 1,
            'unit_quantity' => 10,
            'conversion_rate' => 1,
            'base_quantity' => 10,
            'received_base_quantity' => 5,
            'unit_price' => 4000,
            'line_total' => 40000,
            'subtotal' => 40000,
        ]);
        // PO 4: Cancelled in Branch 2, 99,000 (excluded from active_amount & excluded from staffB1 scope)
        DB::table('purchase_orders')->insert([
            'id' => 104,
            'merchant_id' => 1,
            'branch_id' => 2,
            'supplier_id' => 1,
            'warehouse_id' => 2,
            'document_number' => 'PO-20261207-0004',
            'order_date' => '2026-12-07',
            'expected_date' => '2026-12-10',
            'status' => PurchaseOrderStatus::Cancelled->value,
            'grand_total' => 99000,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Owner sees all 4 POs in summary
        $this->actingAs($this->ownerA, 'merchant');
        $this->getJson('/api/purchase/orders/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 4)
            ->assertJsonPath('data.draft_count', 1)
            ->assertJsonPath('data.pending_approval_count', 1)
            ->assertJsonPath('data.open_receiving_count', 1)
            ->assertJsonPath('data.overdue_count', 1)
            ->assertJsonPath('data.closed_cancelled_count', 1)
            ->assertJsonPath('data.active_amount', '75000.00');

        // Summary respects date_from/date_to filter
        $this->getJson('/api/purchase/orders/summary?date_from=2026-12-05&date_to=2026-12-06')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 2)
            ->assertJsonPath('data.active_amount', '65000.00');

        // Staff Branch 1 summary excludes Branch 2 PO (#104)
        $this->actingAs($this->staffB1, 'merchant');
        $this->getJson('/api/purchase/orders/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 3)
            ->assertJsonPath('data.closed_cancelled_count', 0);

        // Supplier name search + list metadata hydration (received_percentage & is_overdue)
        $listRes = $this->getJson('/api/purchase/orders?filter[search]=Alfa')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        $po103 = collect($listRes->json('data'))->firstWhere('id', 103);
        $this->assertSame(50, $po103['received_percentage']);
        $this->assertTrue($po103['is_overdue']);

        // pending_my_approval as approverA returns PO 102 and sets can_current_user_approve=true
        $this->actingAs($this->approverA, 'merchant');
        $this->getJson('/api/purchase/orders?filter[pending_my_approval]=1')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 102)
            ->assertJsonPath('data.0.can_current_user_approve', true);

        // Server-side supplier search isolates merchant and active suppliers
        $this->getJson('/api/purchase/orders/suppliers?search=Beta')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Supplier Beta');
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'branch_id' => 1,
            'order_date' => '2026-12-10',
            'expected_date' => '2026-12-15',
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
                'metadata' => json_encode(['purchase' => ['separate_approver' => true]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Merchant B',
                'status' => 'active',
                'metadata' => json_encode(['purchase' => ['separate_approver' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner A', 'email' => 'ownera@test.local', 'password' => 'secret', 'is_all_branches' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Staff B1', 'email' => 'staffb1@test.local', 'password' => 'secret', 'is_all_branches' => false],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Approver A', 'email' => 'approver@test.local', 'password' => 'secret', 'is_all_branches' => true],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
        $this->ownerA = User::query()->findOrFail(1);
        $this->staffB1 = User::query()->findOrFail(2);
        $this->approverA = User::query()->findOrFail(3);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $perms = [];
        foreach ([
            'purchase.order.view',
            'purchase.order.create',
            'purchase.order.update',
            'purchase.order.delete',
            'purchase.order.approve',
            'purchase.order.cancel',
            'purchase.order.close',
        ] as $permName) {
            $perms[$permName] = Permission::create(['name' => $permName, 'guard_name' => 'merchant']);
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $ownerRole = Role::create(['id' => 1, 'name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $this->ownerA->assignRole($ownerRole);

        $staffRole = Role::create(['id' => 2, 'name' => 'purchasing_b1', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $staffRole->givePermissionTo([
            $perms['purchase.order.view'],
            $perms['purchase.order.create'],
            $perms['purchase.order.update'],
            $perms['purchase.order.delete'],
            $perms['purchase.order.cancel'],
        ]);
        $this->staffB1->assignRole($staffRole);

        $approverRole = Role::create(['id' => 3, 'name' => 'approver', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $approverRole->givePermissionTo([
            $perms['purchase.order.view'],
            $perms['purchase.order.approve'],
            $perms['purchase.order.close'],
        ]);
        $this->approverA->assignRole($approverRole);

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
        ]);
        DB::table('suppliers')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Supplier Alfa', 'code' => 'ALF', 'address' => 'Jl. Sudirman No. 10', 'payment_term_days' => 14, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Supplier Beta', 'code' => 'BET', 'address' => 'Jl. Thamrin No. 5', 'payment_term_days' => 7, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Supplier Beta Other', 'code' => 'OBT', 'address' => null, 'payment_term_days' => 0, 'is_active' => true],
        ]);
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Produk 1', 'type' => 'product', 'track_stock' => true, 'tax_rate' => 0, 'is_active' => true],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Varian 1', 'sku' => 'SKU-1', 'is_active' => true],
        ]);
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true],
        ]);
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
            $table->text('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_owner')->default(false);
            $table->boolean('is_all_branches')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('merchant_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('module_id');
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });
        Schema::create('plan_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
            $table->timestamps();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_system_outlet')->default(false);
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
            $table->timestamps();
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
            $table->string('address')->nullable();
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
            $table->decimal('contract_price', 15, 2)->nullable();
            $table->decimal('last_purchase_price', 15, 2)->nullable();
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
            $table->string('code');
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
            $table->decimal('conversion_value', 18, 6)->default(1);
            $table->boolean('is_base')->default(true);
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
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
        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number', 50);
            $table->date('request_date');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_request_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_request_id');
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
        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->string('document_number', 50);
            $table->string('status', 20)->default('draft');
            $table->date('receipt_date');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('goods_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedBigInteger('purchase_order_item_id')->nullable();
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
        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_return_id');
            $table->unsignedBigInteger('goods_receipt_item_id');
            $table->decimal('unit_quantity', 15, 4)->default(0);
            $table->decimal('base_quantity', 15, 4)->default(0);
            $table->timestamps();
        });
        Schema::create('purchase_approval_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_type', 40);
            $table->string('name', 120);
            $table->unsignedInteger('level')->default(1);
            $table->decimal('min_amount', 18, 4)->default(0);
            $table->decimal('max_amount', 18, 4)->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('approvable_type', 40);
            $table->unsignedBigInteger('approvable_id');
            $table->unsignedBigInteger('approval_rule_id')->nullable();
            $table->unsignedInteger('cycle')->default(1);
            $table->unsignedInteger('level');
            $table->string('label', 120);
            $table->unsignedBigInteger('role_id')->nullable();
            $table->string('role_name', 100)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('status', 30);
            $table->unsignedBigInteger('acted_by')->nullable();
            $table->timestamp('acted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }
}
