<?php

declare(strict_types=1);

namespace Tests\Feature\Purchase;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Services\ModuleEntitlementService;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Purchase\Enums\PurchaseOrderStatus;
use Modules\Purchase\Models\PurchaseApprovalRule;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Services\PurchaseApprovalService;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PurchaseOrderHttpFeatureTest extends TestCase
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
        $this->getJson('/api/purchase/orders')->assertStatus(401);
        $this->postJson('/api/purchase/orders', [])->assertStatus(401);
        $this->postJson('/api/purchase/orders/1/submit')->assertStatus(401);
    }

    public function test_module_not_entitled_returns_403_module_not_entitled(): void
    {
        $this->entitledMerchantIds = [2]; // disable purchase module for Merchant A

        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/purchase/orders')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    public function test_missing_spatie_permissions_returns_403_across_po_endpoints(): void
    {
        $this->actingAs($this->ownerA, 'merchant');
        $created = $this->postJson('/api/purchase/orders', $this->validPayload())->assertStatus(201)->json('data');
        $poId = (int) $created['id'];

        $this->actingAs($this->noPermUser, 'merchant');
        $this->getJson('/api/purchase/orders')->assertStatus(403);
        $this->getJson('/api/purchase/orders/options')->assertStatus(403);
        $this->getJson('/api/purchase/orders/receivable')->assertStatus(403);
        $this->getJson("/api/purchase/orders/{$poId}")->assertStatus(403);
        $this->postJson('/api/purchase/orders', $this->validPayload())->assertStatus(403);
        $this->putJson("/api/purchase/orders/{$poId}", $this->validPayload())->assertStatus(403);
        $this->deleteJson("/api/purchase/orders/{$poId}")->assertStatus(403);
        $this->postJson("/api/purchase/orders/{$poId}/submit")->assertStatus(403);
        $this->postJson("/api/purchase/orders/{$poId}/approve")->assertStatus(403);
        $this->postJson("/api/purchase/orders/{$poId}/reject", ['reason' => 'No access'])->assertStatus(403);
        $this->postJson("/api/purchase/orders/{$poId}/request-revision", ['reason' => 'No access'])->assertStatus(403);
        $this->postJson("/api/purchase/orders/{$poId}/cancel", ['reason' => 'No access'])->assertStatus(403);
        $this->postJson("/api/purchase/orders/{$poId}/close")->assertStatus(403);
        $this->get("/api/purchase/orders/{$poId}/pdf")->assertStatus(403);
    }

    public function test_store_and_cancel_validation_errors_return_422(): void
    {
        $this->actingAs($this->ownerA, 'merchant');

        // Missing items, expected_date before order_date, cross-merchant supplier
        $this->postJson('/api/purchase/orders', [
            'supplier_id' => 999,
            'warehouse_id' => 1,
            'order_date' => '2026-12-10',
            'expected_date' => '2026-12-01',
            'items' => [],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['supplier_id', 'expected_date', 'items']);

        $poId = (int) $this->postJson('/api/purchase/orders', $this->validPayload())
            ->assertStatus(201)
            ->json('data.id');

        // Cancel reason < 3 chars rejected (422)
        $this->postJson("/api/purchase/orders/{$poId}/cancel", ['reason' => 'ab'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        // Reject & requestRevision missing reason rejected (422)
        $this->postJson("/api/purchase/orders/{$poId}/reject", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
        $this->postJson("/api/purchase/orders/{$poId}/request-revision", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
    }

    public function test_full_http_lifecycle_matrix_revision_approve_receivable_pdf_close_cancel_delete(): void
    {
        $this->actingAs($this->ownerA, 'merchant');
        MerchantContext::set($this->merchantA);

        app(PurchaseApprovalService::class)->createRule([
            'document_type' => PurchaseApprovalRule::DOC_PURCHASE_ORDER,
            'branch_id' => 1,
            'level' => 1,
            'name' => 'Manager Review',
            'user_id' => $this->ownerA->id,
            'is_active' => true,
        ]);

        // Options
        $this->getJson('/api/purchase/orders/options')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.suppliers');

        // Create Draft PO (as Branch 1 staff)
        $this->actingAs($this->staffB1, 'merchant');
        $createRes = $this->postJson('/api/purchase/orders', $this->validPayload())->assertStatus(201);
        $poId = (int) $createRes->json('data.id');
        $docNumber = (string) $createRes->json('data.document_number');
        $this->assertSame(PurchaseOrderStatus::Draft->value, $createRes->json('data.status'));

        // List & Show
        $this->getJson('/api/purchase/orders')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1);
        $this->getJson("/api/purchase/orders/{$poId}")
            ->assertStatus(200)
            ->assertJsonPath('data.document_number', $docNumber);

        // Update Draft
        $this->putJson("/api/purchase/orders/{$poId}", $this->validPayload(['notes' => 'Updated draft note']))
            ->assertStatus(200)
            ->assertJsonPath('data.notes', 'Updated draft note');

        // Submit -> PendingApproval
        $this->postJson("/api/purchase/orders/{$poId}/submit")
            ->assertStatus(200)
            ->assertJsonPath('data.status', PurchaseOrderStatus::PendingApproval->value);

        // Owner requests revision -> RevisionRequested
        $this->actingAs($this->ownerA, 'merchant');
        $this->postJson("/api/purchase/orders/{$poId}/request-revision", ['reason' => 'Sesuaikan tanggal tiba'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', PurchaseOrderStatus::RevisionRequested->value);

        // Staff resubmits -> PendingApproval
        $this->actingAs($this->staffB1, 'merchant');
        $this->postJson("/api/purchase/orders/{$poId}/submit")
            ->assertStatus(200)
            ->assertJsonPath('data.status', PurchaseOrderStatus::PendingApproval->value);

        // Owner approves -> Approved
        $this->actingAs($this->ownerA, 'merchant');
        $this->postJson("/api/purchase/orders/{$poId}/approve", ['notes' => 'Disetujui penuh'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', PurchaseOrderStatus::Approved->value);

        // Receivable search finds PO
        $this->getJson("/api/purchase/orders/receivable?search={$docNumber}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $poId);

        // PDF render returns %PDF-
        $pdfRes = $this->get("/api/purchase/orders/{$poId}/pdf?download=1")->assertStatus(200);
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        // Close -> Closed
        $this->postJson("/api/purchase/orders/{$poId}/close")
            ->assertStatus(200)
            ->assertJsonPath('data.status', PurchaseOrderStatus::Closed->value);

        // Second PO: Reject flow
        $this->actingAs($this->staffB1, 'merchant');
        $po2Id = (int) $this->postJson('/api/purchase/orders', $this->validPayload())->assertStatus(201)->json('data.id');
        $this->postJson("/api/purchase/orders/{$po2Id}/submit")->assertStatus(200);
        $this->actingAs($this->ownerA, 'merchant');
        $this->postJson("/api/purchase/orders/{$po2Id}/reject", ['reason' => 'Ditunda kuartal depan'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', PurchaseOrderStatus::Rejected->value);

        // Third PO: Cancel & Delete Draft flows
        $this->actingAs($this->staffB1, 'merchant');
        $po3Id = (int) $this->postJson('/api/purchase/orders', $this->validPayload())->assertStatus(201)->json('data.id');
        $this->postJson("/api/purchase/orders/{$po3Id}/cancel", ['reason' => 'Salah pilih vendor'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', PurchaseOrderStatus::Cancelled->value);

        $po4Id = (int) $this->postJson('/api/purchase/orders', $this->validPayload())->assertStatus(201)->json('data.id');
        $this->deleteJson("/api/purchase/orders/{$po4Id}")->assertStatus(204);
        $this->assertSoftDeleted('purchase_orders', ['id' => $po4Id]);
    }

    public function test_http_cross_merchant_returns_404_and_cross_branch_returns_403(): void
    {
        // Owner A creates PO in Branch 2
        $this->actingAs($this->ownerA, 'merchant');
        $poBranch2Id = (int) $this->postJson('/api/purchase/orders', $this->validPayload([
            'branch_id' => 2,
            'warehouse_id' => 2,
        ]))->assertStatus(201)->json('data.id');

        // Non-owner Staff in Branch 1 gets 403 on Branch 2 PO via HTTP
        $this->actingAs($this->staffB1, 'merchant');
        $this->getJson("/api/purchase/orders/{$poBranch2Id}")->assertStatus(403);
        $this->putJson("/api/purchase/orders/{$poBranch2Id}", $this->validPayload(['branch_id' => 2, 'warehouse_id' => 2]))->assertStatus(403);
        $this->postJson("/api/purchase/orders/{$poBranch2Id}/submit")->assertStatus(403);
        $this->postJson("/api/purchase/orders/{$poBranch2Id}/cancel", ['reason' => 'Cross branch'])->assertStatus(403);
        $this->get("/api/purchase/orders/{$poBranch2Id}/pdf")->assertStatus(403);

        // Merchant B owner gets 404 on Merchant A PO via HTTP (MerchantScope fail-closed)
        $this->actingAs($this->ownerB, 'merchant');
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
        $this->getJson("/api/purchase/orders/{$poBranch2Id}")->assertStatus(404);
        $this->putJson("/api/purchase/orders/{$poBranch2Id}", $merchantBPayload)->assertStatus(404);
        $this->deleteJson("/api/purchase/orders/{$poBranch2Id}")->assertStatus(404);
        $this->postJson("/api/purchase/orders/{$poBranch2Id}/submit")->assertStatus(404);
        $this->postJson("/api/purchase/orders/{$poBranch2Id}/approve")->assertStatus(404);
        $this->postJson("/api/purchase/orders/{$poBranch2Id}/cancel", ['reason' => 'Cross merchant'])->assertStatus(404);
        $this->get("/api/purchase/orders/{$poBranch2Id}/pdf")->assertStatus(404);

        $this->assertInstanceOf(PurchaseOrder::class, PurchaseOrder::withoutGlobalScopes()->find($poBranch2Id));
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
                'metadata' => json_encode(['purchase' => ['separate_approver' => false]]),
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
        $ownerRoleA = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $this->ownerA->assignRole($ownerRoleA);

        $staffRoleB1 = Role::create(['name' => 'purchasing_b1', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $staffRoleB1->givePermissionTo([
            $perms['purchase.order.view'],
            $perms['purchase.order.create'],
            $perms['purchase.order.update'],
            $perms['purchase.order.delete'],
            $perms['purchase.order.cancel'],
        ]);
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
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Produk 1', 'type' => 'product', 'track_stock' => true, 'tax_rate' => 0, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Produk B', 'type' => 'product', 'track_stock' => true, 'tax_rate' => 0, 'is_active' => true],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Varian 1', 'sku' => 'SKU-1', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'product_id' => 2, 'name' => 'Varian B', 'sku' => 'SKU-B', 'is_active' => true],
        ]);
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true],
        ]);
        DB::table('product_variant_units')->insert([
            [
                'merchant_id' => 1,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'is_base' => true,
                'cost' => 1000,
                'is_active' => true,
            ],
            [
                'merchant_id' => 2,
                'product_variant_id' => 2,
                'unit_id' => 1,
                'is_base' => true,
                'cost' => 1000,
                'is_active' => true,
            ],
        ]);
        DB::table('product_unit_conversions')->insert([
            [
                'merchant_id' => 1,
                'product_id' => 1,
                'unit_id' => 1,
                'conversion_value' => 1,
                'is_base' => true,
            ],
            [
                'merchant_id' => 2,
                'product_id' => 2,
                'unit_id' => 1,
                'conversion_value' => 1,
                'is_base' => true,
            ],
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
