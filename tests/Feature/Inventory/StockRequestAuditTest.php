<?php

namespace Tests\Feature\Inventory;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\ExtPurchaseRequest\Enums\PurchaseRequestStatus;
use Modules\ExtPurchaseRequest\Services\PurchaseRequestService;
use Modules\Inventory\Enums\StockRequestStatus;
use Modules\Inventory\Enums\StockTransferStatus;
use Modules\Inventory\Http\Controllers\StockRequestController;
use Modules\Inventory\Http\Requests\ApproveStockRequestRequest;
use Modules\Inventory\Http\Requests\CancelStockRequestRequest;
use Modules\Inventory\Http\Requests\RejectStockRequestRequest;
use Modules\Inventory\Http\Requests\StoreStockRequestRequest;
use Modules\Inventory\Http\Requests\UpdateStockRequestRequest;
use Modules\Inventory\Services\StockRequestService;
use Modules\Inventory\Services\StockService;
use Modules\Inventory\Services\StockTransferService;
use Modules\Inventory\Transformers\StockRequestResource;
use Modules\Merchant\Models\Merchant;
use Modules\User\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StockRequestAuditTest extends TestCase
{
    private Merchant $merchant;

    private StockRequestService $service;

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
            'name' => 'Merchant Audit',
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
        $this->service = app(StockRequestService::class);
        $this->transferService = app(StockTransferService::class);
    }

    protected function tearDown(): void
    {
        StockService::resetSchemaCache();
        auth('merchant')->logout();
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_get_paginated_summary_and_export_work_cleanly(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        $req1 = $this->service->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-01',
            'notes' => 'Butuh cepat =CMD',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 2, 'unit_quantity' => 2], // 2 BOX = 24 PCS
        ]);
        $this->service->submit($req1->id);

        $req2 = $this->service->create([
            'branch_id' => 2,
            'destination_warehouse_id' => 2,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-05',
            'notes' => 'Draft Cabang Barat',
        ], [
            ['product_variant_id' => 20, 'unit_id' => 1, 'unit_quantity' => 5],
        ]);

        $paginated = $this->service->getPaginated(Request::create('/api/stock-requests', 'GET', [
            'sort' => '-request_date',
            'search' => 'Barat',
        ]));
        $this->assertSame(1, $paginated->total());
        $this->assertSame($req2->document_number, $paginated->items()[0]->document_number);

        $summary = $this->service->getSummary(Request::create('/api/stock-requests/summary', 'GET'));
        $this->assertSame(2, $summary['total_count']);
        $this->assertSame(1, $summary['draft_count']);
        $this->assertSame(1, $summary['submitted_count']);
        $this->assertSame(0, $summary['in_progress_count']);

        $csv = $this->captureStreamedCsv(
            $this->service->streamExportCsv(Request::create('/api/stock-requests/export', 'GET'))
        );
        $this->assertStringContainsString($req1->document_number, $csv);
        $this->assertStringContainsString($req2->document_number, $csv);
        $this->assertStringContainsString('Butuh cepat =CMD', $csv);
    }

    public function test_branch_isolation_restricts_cross_branch_reads_and_mutations(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        $branch2Req = $this->service->create([
            'branch_id' => 2,
            'destination_warehouse_id' => 2,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-02',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 10],
        ]);

        $branch1Req = $this->service->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-02',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 10],
        ]);

        // Staf Ani (id=2) hanya memiliki akses Cabang 1
        $this->actingAsMerchantUser($this->makeFakeUser(2, 1, false, [], ['inventory.request.view', 'inventory.request.create']));

        $paginated = $this->service->getPaginated(Request::create('/api/stock-requests', 'GET'));
        $this->assertSame(1, $paginated->total());
        $this->assertSame($branch1Req->id, $paginated->items()[0]->id);

        $this->assertThrowsHttp403(fn () => $this->service->findForCurrentMerchant($branch2Req->id));
        $this->assertThrowsHttp403(fn () => $this->service->submit($branch2Req->id));
        $this->assertThrowsHttp403(fn () => $this->service->delete($branch2Req->id));
    }

    public function test_multi_unit_partial_approval_convert_and_automatic_transfer_rollback(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        // Minta 5 BOX (1 BOX = 12 PCS => 60 PCS base)
        $req = $this->service->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => null, // Uji gudang penyedia ditentukan belakangan + intra-branch
            'request_date' => '2026-12-03',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 2, 'unit_quantity' => 5],
        ]);

        // Draft: approved_base_quantity harus null
        $this->assertNull($req->items->first()->approved_base_quantity);
        $this->service->submit($req->id);

        // Tidak boleh approve semua item bernilai 0
        $item = $req->items->first();
        try {
            $this->service->approve($req->id, [['item_id' => $item->id, 'approved_unit_quantity' => 0]]);
            $this->fail('Seharusnya menolak approve 0.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approved_items', $e->errors());
        }

        // Tidak boleh approve melebihi jumlah diminta (6 BOX > 5 BOX)
        try {
            $this->service->approve($req->id, [['item_id' => $item->id, 'approved_unit_quantity' => 6]]);
            $this->fail('Seharusnya menolak approve melebihi permintaan.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approved_items', $e->errors());
        }

        // Approve parsial: 3 BOX (36 PCS)
        $approved = $this->service->approve($req->id, [
            ['item_id' => $item->id, 'approved_unit_quantity' => 3],
        ]);
        $this->assertSame(StockRequestStatus::Approved, $approved->status);

        $approvedRes = (new StockRequestResource($approved))->toArray(Request::create('/'));
        $itemPayload = $approvedRes['items']->toArray(Request::create('/'))[0];
        $this->assertSame(3.0, $itemPayload['approved_unit_quantity']);
        $this->assertSame(36.0, $itemPayload['approved_base_quantity']);
        $this->assertSame(3.0, $itemPayload['remaining_unit_quantity']);
        $this->assertNotEmpty($itemPayload['available_units']);

        // Konversi ke Transfer: kirim 2 BOX (24 PCS) dari Gudang Pusat (3)
        $draftTransfer = $this->service->convertToTransfer($approved->id, [
            'from_warehouse_id' => 3,
            'items' => [['stock_request_item_id' => $item->id, 'unit_quantity' => 2]],
        ]);
        $afterConvert = $this->service->findForCurrentMerchant($approved->id);
        $this->assertSame(StockRequestStatus::PartialTransferred, $afterConvert->status);
        $this->assertSame(24.0, (float) $afterConvert->items->first()->transferred_base_quantity);

        // 1) Hapus Draft Transfer -> wajib rollback ke approved & transferred = 0
        $this->transferService->delete($draftTransfer->id);
        $afterDelete = $this->service->findForCurrentMerchant($approved->id);
        $this->assertSame(StockRequestStatus::Approved, $afterDelete->status);
        $this->assertSame(0.0, (float) $afterDelete->items->first()->transferred_base_quantity);

        // 2) Buat Transfer penuh 3 BOX, lalu Ship & Cancel -> wajib rollback ke approved & transferred = 0
        $transfer2 = $this->service->convertToTransfer($approved->id, [
            'from_warehouse_id' => 3,
            'items' => [['stock_request_item_id' => $item->id, 'unit_quantity' => 3]],
        ]);
        $this->assertSame(StockRequestStatus::Transferred, $this->service->findForCurrentMerchant($approved->id)->status);

        $this->transferService->ship($transfer2->id);
        $this->assertSame(StockTransferStatus::Shipped, $transfer2->fresh()->status);

        $this->transferService->cancel($transfer2->id, 'Batal kirim armada');
        $afterCancel = $this->service->findForCurrentMerchant($approved->id);
        $this->assertSame(StockRequestStatus::Approved, $afterCancel->status);
        $this->assertSame(0.0, (float) $afterCancel->items->first()->transferred_base_quantity);
    }

    public function test_raw_material_semi_finished_barcode_and_cost_masking(): void
    {
        // Staf biasa tanpa inventory.report: HPP dimasking (null)
        $this->actingAsMerchantUser($this->makeFakeUser(2, 1, false, [], ['inventory.request.create']));

        $all = $this->service->searchProductOptions([
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
        ]);
        $types = collect($all)->pluck('product_type')->unique()->values()->all();
        $this->assertContains('product', $types);
        $this->assertContains('raw_material', $types);
        $this->assertContains('semi_finished', $types);
        $this->assertNull($all[0]['units'][0]['unit_cost']);

        // Cari dengan barcode (case-insensitive)
        $byBarcode = $this->service->searchProductOptions([
            'destination_warehouse_id' => 1,
            'search' => '8990000000020',
        ]);
        $this->assertCount(1, $byBarcode);
        $this->assertSame(20, $byBarcode[0]['product_variant_id']);

        // Owner melihat unit_cost
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $ownerOpts = $this->service->searchProductOptions([
            'destination_warehouse_id' => 1,
        ]);
        $v10Opt = collect($ownerOpts)->firstWhere('product_variant_id', 10);
        $this->assertNotNull($v10Opt);
        $this->assertSame(10000.0, $v10Opt['units'][0]['unit_cost']);
    }

    public function test_low_stock_suggestions_prevents_double_ordering(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        // Variant 10 di Gudang 1: stock = 3, min = 10, max = 50
        // Tambah in-transit (shipped transfer) = 4, open stock request (approved) = 2 => projected = 3 + 4 + 2 = 9 (<= 10)
        DB::table('stock_transfers')->insert([
            'id' => 90, 'merchant_id' => 1, 'document_number' => 'TRF-90',
            'from_warehouse_id' => 3, 'to_warehouse_id' => 1,
            'transfer_date' => '2026-12-01', 'status' => 'shipped',
        ]);
        DB::table('stock_transfer_items')->insert([
            'merchant_id' => 1, 'stock_transfer_id' => 90, 'product_variant_id' => 10,
            'unit_id' => 1, 'unit_quantity' => 4, 'conversion_rate' => 1, 'base_quantity' => 4,
        ]);

        $openReq = $this->service->create([
            'branch_id' => 1, 'destination_warehouse_id' => 1, 'source_warehouse_id' => 3, 'request_date' => '2026-12-01',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 2],
        ]);
        $this->service->submit($openReq->id);
        $this->service->approve($openReq->id);

        $suggestions = $this->service->getLowStockSuggestions(1, 1);
        $this->assertCount(1, $suggestions);
        $this->assertSame(4.0, $suggestions[0]['in_transit_quantity']);
        $this->assertSame(2.0, $suggestions[0]['open_request_quantity']);
        $this->assertSame(9.0, $suggestions[0]['projected_stock']);
        $this->assertSame(41.0, $suggestions[0]['suggested_quantity']); // 50 - 9 = 41

        // Tambah Open PO sebesar 5 -> projected = 9 + 5 = 14 (> 10) -> tidak disarankan lagi!
        DB::table('purchase_orders')->insert([
            'id' => 80, 'merchant_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1,
            'document_number' => 'PO-80', 'order_date' => '2026-12-01', 'status' => 'approved',
        ]);
        DB::table('purchase_order_items')->insert([
            'merchant_id' => 1, 'purchase_order_id' => 80, 'product_variant_id' => 10,
            'unit_id' => 1, 'unit_quantity' => 5, 'conversion_rate' => 1,
            'base_quantity' => 5, 'received_base_quantity' => 0, 'unit_price' => 10000,
        ]);

        $afterPo = $this->service->getLowStockSuggestions(1, 1);
        $this->assertCount(0, $afterPo);
    }

    public function test_convert_to_purchase_request_lifecycle_and_rollback(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        $req = $this->service->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3, // Gudang Pusat DC
            'request_date' => '2026-12-04',
        ], [
            ['product_variant_id' => 20, 'unit_id' => 1, 'unit_quantity' => 15],
        ]);
        $this->service->submit($req->id);
        $approved = $this->service->approve($req->id);
        $item = $approved->items->first();

        // 1. Jika setting PR nonaktif -> wajib ditolak ValidationException
        $this->merchant->update([
            'metadata' => ['inventory' => ['allow_negative_stock' => false], 'purchase' => ['request_enabled' => false]],
        ]);
        MerchantContext::set($this->merchant->fresh());
        try {
            $this->service->convertToPurchaseRequest($approved->id, [
                'warehouse_id' => 3,
                'items' => [['stock_request_item_id' => $item->id, 'unit_quantity' => 15]],
            ]);
            $this->fail('Seharusnya gagal saat purchase.request_enabled = false.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('module', $e->errors());
        }

        // 2. Aktifkan PR -> konversi penuh ke PR (warehouse DC id=3)
        $this->merchant->update([
            'metadata' => ['inventory' => ['allow_negative_stock' => false], 'purchase' => ['request_enabled' => true]],
        ]);
        MerchantContext::set($this->merchant->fresh());

        $prData = $this->service->convertToPurchaseRequest($approved->id, [
            'warehouse_id' => 3,
            'items' => [['stock_request_item_id' => $item->id, 'unit_quantity' => 15]],
        ]);
        $this->assertSame(PurchaseRequestStatus::Draft->value, $prData['status']);

        $afterPr = $this->service->findForCurrentMerchant($approved->id);
        $this->assertSame(StockRequestStatus::Transferred, $afterPr->status);
        $this->assertSame(15.0, (float) $afterPr->items->first()->procured_base_quantity);
        $this->assertCount(1, $afterPr->linked_purchase_requests);

        // 3. Hapus Draft PR -> rollback procured_base_quantity ke 0 & status StockRequest ke Approved
        app(PurchaseRequestService::class)->delete($prData['id']);
        $afterPrDelete = $this->service->findForCurrentMerchant($approved->id);
        $this->assertSame(StockRequestStatus::Approved, $afterPrDelete->status);
        $this->assertSame(0.0, (float) $afterPrDelete->items->first()->procured_base_quantity);
    }

    public function test_controller_single_resource_responses_use_standard_data_envelope(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $controller = app(StockRequestController::class);

        $storeRequest = StoreStockRequestRequest::create('/api/stock-requests', 'POST', [
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-25',
            'notes' => 'Uji envelope store',
            'items' => [
                ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 5],
            ],
        ]);
        $storeRequest->setContainer(app())->setRedirector(app('redirect'));
        $storeRequest->validateResolved();

        $storeResponse = $controller->store($storeRequest);
        $this->assertSame(201, $storeResponse->getStatusCode());
        $storeJson = $storeResponse->getData(true);
        $this->assertTrue($storeJson['success'] ?? false);
        $this->assertArrayHasKey('data', $storeJson);
        $this->assertNotEmpty($storeJson['data']['document_number'] ?? null);
        $requestId = (int) $storeJson['data']['id'];

        $extractJson = static function ($response, Request $req): array {
            $httpResponse = $response instanceof JsonResponse
                ? $response
                : $response->toResponse($req);

            return $httpResponse->getData(true);
        };

        $showJson = $extractJson($controller->show($requestId), Request::create("/api/stock-requests/{$requestId}", 'GET'));
        $this->assertTrue($showJson['success'] ?? false);
        $this->assertSame($requestId, $showJson['data']['id'] ?? null);

        $updateRequest = UpdateStockRequestRequest::create("/api/stock-requests/{$requestId}", 'PATCH', [
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-25',
            'notes' => 'Uji envelope update',
            'items' => [
                ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 7],
            ],
        ]);
        $updateRequest->setContainer(app())->setRedirector(app('redirect'));
        $updateRequest->validateResolved();

        $updateJson = $extractJson($controller->update($updateRequest, $requestId), $updateRequest);
        $this->assertTrue($updateJson['success'] ?? false);
        $this->assertSame('Uji envelope update', $updateJson['data']['notes'] ?? null);

        $submitJson = $extractJson($controller->submit($requestId), Request::create("/api/stock-requests/{$requestId}/submit", 'POST'));
        $this->assertTrue($submitJson['success'] ?? false);
        $this->assertSame('submitted', $submitJson['data']['status'] ?? null);

        $approveRequest = ApproveStockRequestRequest::create("/api/stock-requests/{$requestId}/approve", 'POST', []);
        $approveRequest->setContainer(app())->setRedirector(app('redirect'));
        $approveRequest->validateResolved();

        $approveJson = $extractJson($controller->approve($approveRequest, $requestId), $approveRequest);
        $this->assertTrue($approveJson['success'] ?? false);
        $this->assertSame('approved', $approveJson['data']['status'] ?? null);

        // Uji reject & cancel pada dokumen terpisah
        $req2 = $this->service->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-25',
        ], [['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 2]]);
        $this->service->submit($req2->id);

        $rejectRequest = RejectStockRequestRequest::create("/api/stock-requests/{$req2->id}/reject", 'POST', [
            'reason' => 'Stok tidak diperlukan',
        ]);
        $rejectRequest->setContainer(app())->setRedirector(app('redirect'));
        $rejectRequest->validateResolved();

        $rejectJson = $extractJson($controller->reject($rejectRequest, $req2->id), $rejectRequest);
        $this->assertTrue($rejectJson['success'] ?? false);
        $this->assertSame('rejected', $rejectJson['data']['status'] ?? null);

        $req3 = $this->service->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-25',
        ], [['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 2]]);

        $cancelRequest = CancelStockRequestRequest::create("/api/stock-requests/{$req3->id}/cancel", 'POST', [
            'reason' => 'Salah pilih cabang',
        ]);
        $cancelRequest->setContainer(app())->setRedirector(app('redirect'));
        $cancelRequest->validateResolved();

        $cancelJson = $extractJson($controller->cancel($cancelRequest, $req3->id), $cancelRequest);
        $this->assertTrue($cancelJson['success'] ?? false);
        $this->assertSame('cancelled', $cancelJson['data']['status'] ?? null);
    }

    // =========================================================================
    // Helpers & Schema
    // =========================================================================

    private function assertThrowsHttp403(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Seharusnya melempar HTTP 403.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    private function captureStreamedCsv(StreamedResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    private function actingAsMerchantUser(User $user): void
    {
        auth('merchant')->setUser($user);
        auth()->setUser($user);
    }

    private function makeFakeUser(
        int $id,
        int $merchantId,
        bool $isAllBranches,
        array $roles = [],
        array $permissions = [],
    ): User {
        $user = new class extends User
        {
            public array $fakeRoles = [];

            public array $fakePermissions = [];

            public function hasRole($roles, ?string $guard = null): bool
            {
                $roles = is_array($roles) ? $roles : [$roles];

                return count(array_intersect($roles, $this->fakeRoles)) > 0;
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
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Staf Ani', 'is_all_branches' => false],
        ]);
        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Sudirman', 'code' => 'SDR', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang Barat', 'code' => 'BRT', 'is_active' => true],
        ]);
        DB::table('user_branches')->insert([
            ['merchant_id' => 1, 'user_id' => 2, 'branch_id' => 1],
        ]);
        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Etalase Sudirman', 'code' => 'WH-1', 'type' => 'storage', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Etalase Barat', 'code' => 'WH-2', 'type' => 'storage', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Gudang Pusat DC', 'code' => 'DC-1', 'type' => 'distribution_center', 'is_active' => true],
        ]);
        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 2, 'is_primary' => true, 'is_active' => true],
        ]);
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Pieces', 'code' => 'PCS', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Box', 'code' => 'BOX', 'is_active' => true],
        ]);
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi Kemasan', 'type' => 'product', 'track_stock' => true, 'can_be_sold' => true, 'can_be_purchased' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Biji Kopi Mentah', 'type' => 'raw_material', 'track_stock' => true, 'can_be_sold' => false, 'can_be_purchased' => true, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Sirup Gula', 'type' => 'semi_finished', 'track_stock' => true, 'can_be_sold' => false, 'can_be_purchased' => true, 'is_active' => true],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 10, 'merchant_id' => 1, 'product_id' => 1, 'name' => '250g', 'sku' => 'SKU-10', 'is_active' => true],
            ['id' => 20, 'merchant_id' => 1, 'product_id' => 2, 'name' => '1kg', 'sku' => 'RAW-20', 'is_active' => true],
            ['id' => 30, 'merchant_id' => 1, 'product_id' => 3, 'name' => '1L', 'sku' => 'SEMI-30', 'is_active' => true],
        ]);
        DB::table('product_variant_units')->insert([
            ['merchant_id' => 1, 'product_variant_id' => 10, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 10000, 'barcode' => '8990000000010', 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 10, 'unit_id' => 2, 'conversion_value' => 12, 'is_base' => false, 'cost' => 115000, 'barcode' => '8990000000011', 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 20, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 45000, 'barcode' => '8990000000020', 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 30, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 22000, 'barcode' => '8990000000030', 'is_active' => true],
        ]);
        DB::table('product_unit_conversions')->insert([
            ['merchant_id' => 1, 'product_id' => 1, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true],
            ['merchant_id' => 1, 'product_id' => 1, 'unit_id' => 2, 'conversion_value' => 12, 'is_base' => false],
            ['merchant_id' => 1, 'product_id' => 2, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true],
            ['merchant_id' => 1, 'product_id' => 3, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true],
        ]);
        DB::table('warehouse_stocks')->insert([
            ['merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 10, 'quantity' => 3, 'avg_cost' => 10000],
            ['merchant_id' => 1, 'warehouse_id' => 3, 'product_variant_id' => 10, 'quantity' => 500, 'avg_cost' => 9500],
            ['merchant_id' => 1, 'warehouse_id' => 3, 'product_variant_id' => 20, 'quantity' => 100, 'avg_cost' => 42000],
        ]);
        DB::table('warehouse_stock_thresholds')->insert([
            ['merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 10, 'min_quantity' => 10, 'max_quantity' => 50, 'is_active' => true],
        ]);
        DB::table('suppliers')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'SUP-1', 'name' => 'Supplier Utama', 'is_active' => true],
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
            $table->boolean('is_active')->default(true);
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
            $table->decimal('min_stock', 18, 4)->nullable();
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
        Schema::create('branch_active_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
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
        Schema::create('warehouse_stock_thresholds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('min_quantity', 18, 4)->default(0);
            $table->decimal('max_quantity', 18, 4)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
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
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('stock_request_id')->nullable();
            $table->string('document_number', 50);
            $table->date('request_date');
            $table->date('required_date')->nullable();
            $table->string('source', 30)->default('manual');
            $table->string('status', 30)->default('draft');
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->string('reject_reason')->nullable();
            $table->text('revision_notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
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
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('document_number', 50);
            $table->date('order_date');
            $table->string('status', 30)->default('draft');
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
            $table->timestamps();
        });
    }
}
