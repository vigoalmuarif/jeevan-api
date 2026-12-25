<?php

namespace Tests\Feature\Inventory;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Enums\StockRequestStatus;
use Modules\Inventory\Http\Controllers\InventorySettingsController;
use Modules\Inventory\Http\Requests\UpdateInventorySettingsRequest;
use Modules\Inventory\Services\InventorySettingsResolver;
use Modules\Inventory\Services\StockRequestService;
use Modules\Inventory\Services\StockService;
use Modules\Inventory\Services\StockTransferService;
use Modules\Inventory\Transformers\StockRequestResource;
use Modules\Inventory\Transformers\StockTransferResource;
use Modules\Merchant\Models\Merchant;
use Modules\Permission\Services\RoleService;
use Modules\User\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class InventoryWorkflowGovernanceTest extends TestCase
{
    private Merchant $merchant;

    private StockRequestService $requestService;

    private StockTransferService $transferService;

    protected function setUp(): void
    {
        parent::setUp();
        StockService::resetSchemaCache();
        MerchantContext::clear();
        auth('merchant')->logout();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();

        DB::table('merchants')->insert([
            'id' => 1,
            'name' => 'Merchant Governance',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
            'metadata' => json_encode([
                'inventory' => ['allow_negative_stock' => false],
                'purchase' => ['request_enabled' => true],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->merchant = Merchant::query()->findOrFail(1);
        MerchantContext::set($this->merchant);

        $this->seedData();
        $this->requestService = app(StockRequestService::class);
        $this->transferService = app(StockTransferService::class);
    }

    protected function tearDown(): void
    {
        StockService::resetSchemaCache();
        auth('merchant')->logout();
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_inventory_settings_resolver_defaults_and_controller_persistence(): void
    {
        $resolver = app(InventorySettingsResolver::class);
        $defaults = $resolver->get();

        $this->assertFalse($defaults->allowNegativeStock);
        $this->assertFalse($defaults->blockExpiredSale);
        $this->assertSame(7, $defaults->expiryCriticalDays);
        $this->assertSame(30, $defaults->expiryWarningDays);
        $this->assertFalse($defaults->requestSeparateApprover);
        $this->assertFalse($defaults->transferRequireRequestFromDc);

        $controller = app(InventorySettingsController::class);
        $updatePayload = [
            'allow_negative_stock' => true,
            'block_expired_sale' => true,
            'expiry_critical_days' => 5,
            'expiry_warning_days' => 21,
            'request_separate_approver' => true,
            'transfer_require_request_from_dc' => true,
        ];

        $formRequest = UpdateInventorySettingsRequest::create('/api/inventory/settings', 'PUT', $updatePayload);
        $formRequest->setContainer(app())->setRedirector(app('redirect'));
        $formRequest->validateResolved();

        $res = $controller->update($formRequest)->getData(true);
        $this->assertTrue($res['success']);
        $this->assertTrue($res['data']['request_separate_approver']);
        $this->assertTrue($res['data']['transfer_require_request_from_dc']);
        $this->assertSame(5, $res['data']['expiry_critical_days']);
        $this->assertSame(21, $res['data']['expiry_warning_days']);

        $after = $resolver->get();
        $this->assertTrue($after->requestSeparateApprover);
        $this->assertTrue($after->transferRequireRequestFromDc);
    }

    public function test_request_separate_approver_policy_blocks_self_approval_when_enabled(): void
    {
        $stafOutlet = $this->makeFakeUser(2, 1, false, [], [
            'inventory.request.view',
            'inventory.request.create',
            'inventory.request.approve',
        ]);
        $stafDc = $this->makeFakeUser(3, 1, false, [], [
            'inventory.request.view',
            'inventory.request.approve',
        ]);

        // Default false: pembuat bisa approve sendiri
        $this->actingAsMerchantUser($stafOutlet);
        $reqDefault = $this->requestService->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-14',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 5],
        ]);
        $this->requestService->submit($reqDefault->id);
        $approvedDefault = $this->requestService->approve($reqDefault->id);
        $this->assertSame(StockRequestStatus::Approved, $approvedDefault->status);

        // Aktifkan Maker-Checker
        $this->setInventoryMetadata(['request_separate_approver' => true]);

        $reqStrict = $this->requestService->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-14',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 5],
        ]);
        $submittedStrict = $this->requestService->submit($reqStrict->id);
        $submittedRes = (new StockRequestResource($submittedStrict))->toArray(Request::create('/'));
        $this->assertFalse($submittedRes['can_approve']);

        try {
            $this->requestService->approve($reqStrict->id);
            $this->fail('Seharusnya menolak approval oleh pembuat/pengaju sendiri.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        // Staf DC (user id 3) boleh approve
        $this->actingAsMerchantUser($stafDc);
        $loadedForDc = $this->requestService->findForCurrentMerchant($reqStrict->id);
        $dcRes = (new StockRequestResource($loadedForDc))->toArray(Request::create('/'));
        $this->assertTrue($dcRes['can_approve']);

        $approvedByDc = $this->requestService->approve($reqStrict->id);
        $this->assertSame(StockRequestStatus::Approved, $approvedByDc->status);
    }

    public function test_transfer_require_request_from_dc_blocks_manual_dc_only_and_allows_pull_conversion(): void
    {
        $this->setInventoryMetadata(['transfer_require_request_from_dc' => true]);
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        // Manual transfer dari DC (id=3) wajib ditolak
        try {
            $this->transferService->create([
                'from_warehouse_id' => 3,
                'to_warehouse_id' => 1,
                'transfer_date' => '2026-12-14',
            ], [
                ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 5],
            ]);
            $this->fail('Seharusnya menolak transfer manual dari DC.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('from_warehouse_id', $e->errors());
        }

        // Manual transfer dari non-DC (gudang cabang id=2) tetap diizinkan
        $nonDcTransfer = $this->transferService->create([
            'from_warehouse_id' => 2,
            'to_warehouse_id' => 1,
            'transfer_date' => '2026-12-14',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 2],
        ]);
        $this->assertSame(2, (int) $nonDcTransfer->from_warehouse_id);

        // Transfer dari DC via Permintaan Stok (convertToTransfer) tetap diizinkan
        $req = $this->requestService->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-14',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 10],
        ]);
        $this->requestService->submit($req->id);
        $this->requestService->approve($req->id);

        $fromReq = $this->requestService->convertToTransfer($req->id, [
            'from_warehouse_id' => 3,
            'items' => [['stock_request_item_id' => $req->items->first()->id, 'unit_quantity' => 6]],
        ]);
        $this->assertSame($req->id, (int) $fromReq->stock_request_id);
        $this->assertSame(3, (int) $fromReq->from_warehouse_id);
    }

    public function test_direct_dc_assignment_and_location_aware_action_flags_and_pull_requests(): void
    {
        $stafOutlet1 = $this->makeFakeUser(2, 1, false, [], [
            'inventory.request.view',
            'inventory.request.create',
            'inventory.transfer.view',
            'inventory.transfer.receive',
        ]);
        $stafDc = $this->makeFakeUser(3, 1, false, [], [
            'inventory.request.view',
            'inventory.request.approve',
            'inventory.transfer.view',
            'inventory.transfer.create',
            'inventory.transfer.ship',
            'inventory.transfer.receive',
            'inventory.transfer.cancel',
        ]);

        // Outlet 1 membuat permintaan dengan source_warehouse_id = null
        $this->actingAsMerchantUser($stafOutlet1);
        $req = $this->requestService->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => null,
            'request_date' => '2026-12-14',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 2, 'unit_quantity' => 2], // 2 BOX = 24 PCS
        ]);
        $this->requestService->submit($req->id);

        // Staf DC (tanpa user_branches, hanya user_warehouses = [3]) harus bisa lihat, approve, dan tarik ke Transfer
        $this->actingAsMerchantUser($stafDc);
        $dcList = $this->requestService->getPaginated(Request::create('/api/stock-requests', 'GET'));
        $this->assertSame(1, $dcList->total());

        $approved = $this->requestService->approve($req->id);
        $approvedRes = (new StockRequestResource($approved))->toArray(Request::create('/'));
        $this->assertTrue($approvedRes['can_convert_to_transfer']);

        $dcOptions = $this->requestService->getOptions();
        $this->assertSame([3], $dcOptions['accessible_source_warehouse_ids']);

        // Pull Mode endpoint mengembalikan permintaan yang sudah approved & belum terpenuhi
        $approvedPullList = $this->transferService->getApprovedStockRequests(
            Request::create('/api/stock-transfers/approved-requests', 'GET', ['from_warehouse_id' => 3])
        );
        $this->assertCount(1, $approvedPullList);
        $this->assertSame($req->document_number, $approvedPullList[0]['document_number']);
        $this->assertSame(2.0, $approvedPullList[0]['items'][0]['remaining_unit_quantity']);
        $this->assertSame(500.0, $approvedPullList[0]['items'][0]['source_stock_quantity']);

        // Staf DC membuat & mengirim transfer dari DC -> Outlet 1
        $transfer = $this->requestService->convertToTransfer($req->id, [
            'from_warehouse_id' => 3,
            'items' => [['stock_request_item_id' => $req->items->first()->id, 'unit_quantity' => 2]],
        ]);
        $draftForDc = (new StockTransferResource($transfer))->toArray(Request::create('/'));
        $this->assertTrue($draftForDc['can_ship']);
        $this->assertTrue($draftForDc['can_edit']);
        $this->assertFalse($draftForDc['can_receive']);

        // Setelah penuh ditransfer, tidak muncul lagi di Pull Mode
        $emptyPullList = $this->transferService->getApprovedStockRequests(
            Request::create('/api/stock-transfers/approved-requests', 'GET', ['from_warehouse_id' => 3])
        );
        $this->assertCount(0, $emptyPullList);

        $shipped = $this->transferService->ship($transfer->id);
        $shippedForDc = (new StockTransferResource($shipped))->toArray(Request::create('/'));
        // Staf DC punya permission receive, tapi tidak punya akses ke gudang tujuan (Outlet 1) -> can_receive = false
        $this->assertFalse($shippedForDc['can_receive']);
        $this->assertTrue($shippedForDc['can_cancel']);
        $this->assertThrowsHttp403(fn () => $this->transferService->receive($shipped->id));

        // Staf Outlet 1 melihat transfer masuk: can_receive = true, can_ship = false
        $this->actingAsMerchantUser($stafOutlet1);
        $loadedForOutlet = $this->transferService->findForCurrentMerchant($shipped->id);
        $shippedForOutlet = (new StockTransferResource($loadedForOutlet))->toArray(Request::create('/'));
        $this->assertTrue($shippedForOutlet['can_receive']);
        $this->assertFalse($shippedForOutlet['can_ship']);

        $received = $this->transferService->receive($shipped->id);
        $this->assertSame('received', $received->status->value);
    }

    public function test_role_service_provides_outlet_warehouse_and_purchasing_presets(): void
    {
        $roleService = app(RoleService::class);
        $allPermissions = [
            'core.dashboard.view',
            'core.setting.update',
            'core.role.delete',
            'core.user.delete',
            'core.warehouse.view',
            'product.view',
            'product.category.view',
            'partner.customer.view',
            'partner.customer.create',
            'partner.customer.update',
            'partner.supplier.view',
            'partner.supplier.create',
            'partner.supplier.update',
            'sales.view',
            'sales.create',
            'sales.discount',
            'inventory.view',
            'inventory.movement.view',
            'inventory.report',
            'inventory.threshold.view',
            'inventory.threshold.update',
            'inventory.adjustment.view',
            'inventory.adjustment.create',
            'inventory.opname.view',
            'inventory.opname.create',
            'inventory.opname.count',
            'inventory.request.view',
            'inventory.request.create',
            'inventory.request.update',
            'inventory.request.delete',
            'inventory.request.approve',
            'inventory.request.cancel',
            'inventory.transfer.view',
            'inventory.transfer.create',
            'inventory.transfer.update',
            'inventory.transfer.delete',
            'inventory.transfer.ship',
            'inventory.transfer.receive',
            'inventory.transfer.cancel',
            'purchase.request.view',
            'purchase.request.create',
            'purchase.request.update',
            'purchase.request.submit',
            'purchase.request.convert',
            'purchase.request.close',
            'purchase.request.recommend',
            'purchase.order.view',
            'purchase.order.create',
            'purchase.order.update',
            'purchase.order.delete',
            'purchase.order.cancel',
            'purchase.order.close',
            'purchase.receipt.view',
            'purchase.receipt.create',
            'purchase.receipt.update',
            'purchase.receipt.post',
            'purchase.invoice.view',
            'purchase.invoice.create',
            'purchase.invoice.update',
            'purchase.invoice.post',
            'purchase.return.view',
            'purchase.return.create',
            'purchase.return.update',
            'purchase.return.post',
        ];

        $roles = collect($roleService->defaultRolesConfig($allPermissions))->keyBy('name');

        $this->assertTrue($roles->has('staff_outlet'));
        $this->assertTrue($roles->has('gudang'));
        $this->assertTrue($roles->has('purchasing'));

        // Staf Outlet: minta stok & terima transfer, tidak ship/approve
        $this->assertContains('inventory.request.create', $roles['staff_outlet']['permissions']);
        $this->assertContains('inventory.transfer.receive', $roles['staff_outlet']['permissions']);
        $this->assertNotContains('inventory.transfer.ship', $roles['staff_outlet']['permissions']);

        // Gudang: approve request, kirim/terima transfer, buat PR, tidak bayar faktur
        $this->assertContains('inventory.request.approve', $roles['gudang']['permissions']);
        $this->assertContains('inventory.transfer.ship', $roles['gudang']['permissions']);
        $this->assertContains('purchase.request.create', $roles['gudang']['permissions']);
        $this->assertNotContains('purchase.payment.create', $roles['gudang']['permissions']);

        // Purchasing: konversi PR ke PO & faktur
        $this->assertContains('purchase.request.convert', $roles['purchasing']['permissions']);
        $this->assertContains('purchase.order.create', $roles['purchasing']['permissions']);
    }

    private function setInventoryMetadata(array $inventoryOverrides): void
    {
        $metadata = is_array($this->merchant->metadata) ? $this->merchant->metadata : [];
        $metadata['inventory'] = array_merge($metadata['inventory'] ?? [], $inventoryOverrides);
        $this->merchant->metadata = $metadata;
        $this->merchant->save();
        MerchantContext::set($this->merchant->fresh());
    }

    private function assertThrowsHttp403(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Seharusnya melempar HttpException 403.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    private function actingAsMerchantUser(User $user): void
    {
        $this->actingAs($user, 'merchant');
        auth('merchant')->setUser($user);
    }

    private function makeFakeUser(int $id, int $merchantId, bool $isAllBranches, array $roles = [], array $permissions = []): User
    {
        $user = new class extends User
        {
            public array $fakeRoles = [];

            public array $fakePermissions = [];

            public function hasRole($roles, ?string $guard = null): bool
            {
                return count(array_intersect((array) $roles, $this->fakeRoles)) > 0;
            }

            public function can($abilities, $arguments = []): bool
            {
                return in_array((string) $abilities, $this->fakePermissions, true);
            }
        };

        $user->id = $id;
        $user->merchant_id = $merchantId;
        $user->is_all_branches = $isAllBranches;
        $user->fakeRoles = $roles;
        $user->fakePermissions = $permissions;

        return $user;
    }

    private function seedData(): void
    {
        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner Budi', 'is_all_branches' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Staf Outlet Ani', 'is_all_branches' => false],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Staf DC Candra', 'is_all_branches' => false],
        ]);
        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Sudirman', 'code' => 'SDR', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang Barat', 'code' => 'BRT', 'is_active' => true],
        ]);
        DB::table('user_branches')->insert([
            ['merchant_id' => 1, 'user_id' => 2, 'branch_id' => 1],
        ]);
        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Stok Outlet Sudirman', 'code' => 'OUT-SDR', 'type' => 'storage', 'is_system_outlet' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Gudang Cabang Barat', 'code' => 'WH-2', 'type' => 'storage', 'is_system_outlet' => false, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Gudang Pusat DC', 'code' => 'DC-1', 'type' => 'distribution_center', 'is_system_outlet' => false, 'is_active' => true],
        ]);
        DB::table('user_warehouses')->insert([
            ['merchant_id' => 1, 'user_id' => 3, 'warehouse_id' => 3],
        ]);
        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 2, 'is_primary' => false, 'is_active' => true],
        ]);
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Pieces', 'code' => 'PCS', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Box', 'code' => 'BOX', 'is_active' => true],
        ]);
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi Kemasan', 'type' => 'product', 'track_stock' => true, 'can_be_sold' => true, 'can_be_purchased' => true, 'is_active' => true],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 10, 'merchant_id' => 1, 'product_id' => 1, 'name' => '250g', 'sku' => 'SKU-10', 'is_active' => true],
        ]);
        DB::table('product_variant_units')->insert([
            ['merchant_id' => 1, 'product_variant_id' => 10, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 10000, 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 10, 'unit_id' => 2, 'conversion_value' => 12, 'is_base' => false, 'cost' => 115000, 'is_active' => true],
        ]);
        DB::table('product_unit_conversions')->insert([
            ['merchant_id' => 1, 'product_id' => 1, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true],
            ['merchant_id' => 1, 'product_id' => 1, 'unit_id' => 2, 'conversion_value' => 12, 'is_base' => false],
        ]);
        DB::table('warehouse_stocks')->insert([
            ['merchant_id' => 1, 'warehouse_id' => 2, 'product_variant_id' => 10, 'quantity' => 50, 'avg_cost' => 10000],
            ['merchant_id' => 1, 'warehouse_id' => 3, 'product_variant_id' => 10, 'quantity' => 500, 'avg_cost' => 9500],
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('active');
            $table->string('timezone')->default('Asia/Jakarta');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_all_branches')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
        });
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_system_outlet')->default(false);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('user_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('warehouse_id');
        });
        Schema::create('branch_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);
        });
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('track_stock')->default(true);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('can_be_purchased')->default(true);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 18, 6)->default(1);
            $table->boolean('is_base')->default(false);
            $table->decimal('cost', 18, 4)->nullable();
            $table->string('barcode')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('product_unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 18, 6)->default(1);
            $table->boolean('is_base')->default(false);
        });
        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 18, 4)->default(0);
            $table->decimal('avg_cost', 18, 4)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'warehouse_id', 'product_variant_id']);
        });
        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type', 40);
            $table->decimal('quantity', 18, 4);
            $table->decimal('quantity_before', 18, 4);
            $table->decimal('quantity_after', 18, 4);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->decimal('avg_cost_after', 18, 4)->default(0);
            $table->string('reference_type', 100)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 50)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->useCurrent();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('batch_number', 80)->default('');
            $table->date('expiry_date')->nullable();
            $table->decimal('qty_received', 18, 4)->default(0);
            $table->decimal('qty_remaining', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->string('source_type', 100)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('stock_mutation_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('stock_mutation_id');
            $table->unsignedBigInteger('stock_batch_id');
            $table->decimal('quantity', 18, 4);
            $table->timestamps();
        });
        Schema::create('stock_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('destination_warehouse_id');
            $table->unsignedBigInteger('source_warehouse_id')->nullable();
            $table->date('request_date');
            $table->date('expected_date')->nullable();
            $table->string('status', 25)->default('draft');
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->string('reject_reason')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_request_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('stock_request_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 20, 4);
            $table->decimal('conversion_rate', 20, 6);
            $table->decimal('base_quantity', 20, 4);
            $table->decimal('approved_base_quantity', 20, 4)->nullable();
            $table->decimal('transferred_base_quantity', 20, 4)->default(0);
            $table->decimal('procured_base_quantity', 20, 4)->default(0);
            $table->string('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number');
            $table->unsignedBigInteger('stock_request_id')->nullable();
            $table->unsignedBigInteger('from_warehouse_id');
            $table->unsignedBigInteger('to_warehouse_id');
            $table->date('transfer_date');
            $table->string('status', 20)->default('draft');
            $table->text('notes')->nullable();
            $table->text('receive_notes')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->unsignedBigInteger('shipped_by')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('stock_transfer_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 20, 4);
            $table->decimal('conversion_rate', 20, 6);
            $table->decimal('base_quantity', 20, 4);
            $table->decimal('received_base_quantity', 20, 4)->nullable();
            $table->decimal('variance_base_quantity', 20, 4)->default(0);
            $table->decimal('unit_cost', 20, 4)->nullable();
            $table->string('notes')->nullable();
            $table->timestamps();
        });
    }
}
