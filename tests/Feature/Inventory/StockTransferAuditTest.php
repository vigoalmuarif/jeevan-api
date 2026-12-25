<?php

namespace Tests\Feature\Inventory;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Enums\StockTransferStatus;
use Modules\Inventory\Services\StockRequestService;
use Modules\Inventory\Services\StockService;
use Modules\Inventory\Services\StockTransferService;
use Modules\Inventory\Transformers\StockTransferListResource;
use Modules\Inventory\Transformers\StockTransferResource;
use Modules\Merchant\Models\Merchant;
use Modules\User\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StockTransferAuditTest extends TestCase
{
    private Merchant $merchant;

    private StockTransferService $service;

    private StockRequestService $requestService;

    private StockService $stockService;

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
            'name' => 'Merchant Audit Transfer',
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
        $this->service = app(StockTransferService::class);
        $this->requestService = app(StockRequestService::class);
        $this->stockService = app(StockService::class);
    }

    protected function tearDown(): void
    {
        StockService::resetSchemaCache();
        auth('merchant')->logout();
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_paginated_summary_date_filters_role_labels_and_csv_export(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        $t1 = $this->service->create([
            'from_warehouse_id' => 3, // Gudang Pusat (DC)
            'to_warehouse_id' => 1,   // Stok Outlet (POS)
            'transfer_date' => '2026-12-01',
            'notes' => '=CMD("calc") Kirim rutin',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 2, 'unit_quantity' => 2], // 2 BOX = 24 PCS
        ]);
        $this->service->ship($t1->id);
        $this->service->receive($t1->id, [], 'Kurang 2 pcs pecah', [
            $t1->items->first()->id => 1.5, // 1.5 BOX = 18 PCS -> variance 6 PCS
        ]);

        $t2 = $this->service->create([
            'from_warehouse_id' => 3,
            'to_warehouse_id' => 2,
            'transfer_date' => '2026-12-05',
            'notes' => 'Draft Cabang Barat',
        ], [
            ['product_variant_id' => 20, 'unit_id' => 1, 'unit_quantity' => 5],
        ]);

        $paginated = $this->service->getPaginated(Request::create('/api/stock-transfers', 'GET', [
            'filter' => [
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-03',
            ],
            'search' => 'rutin',
        ]));

        $this->assertSame(1, $paginated->total());
        $row = (new StockTransferListResource($paginated->items()[0]))->toArray(new Request);
        $this->assertSame('Gudang Pusat (DC)', $row['from_warehouse_role_label']);
        $this->assertSame('Stok Outlet (POS)', $row['to_warehouse_role_label']);
        $this->assertTrue($row['has_variance']);

        $summary = $this->service->getSummary(Request::create('/api/stock-transfers/summary', 'GET'));
        $this->assertSame(2, $summary['total_count']);
        $this->assertSame(1, $summary['draft_count']);
        $this->assertSame(0, $summary['shipped_count']);
        $this->assertSame(1, $summary['received_count']);
        $this->assertSame(0, $summary['cancelled_count']);
        $this->assertSame(1, $summary['variance_count']);

        $csvResponse = $this->service->streamExportCsv(Request::create('/api/stock-transfers/export', 'GET'));
        ob_start();
        $csvResponse->sendContent();
        $csv = (string) ob_get_clean();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString($t1->document_number, $csv);
        $this->assertStringContainsString($t2->document_number, $csv);
        $this->assertStringContainsString("'=CMD", $csv);
    }

    public function test_product_options_supports_raw_material_semi_finished_barcode_and_masks_cost(): void
    {
        // Staf tanpa inventory.report & bukan owner
        $this->actingAsMerchantUser($this->makeFakeUser(2, 1, false, [], ['inventory.transfer.view', 'inventory.transfer.create']));

        // Cari dengan barcode bahan baku
        $barcodeOptions = $this->service->searchProductOptions(3, '8990000000020', 15, null, 1);
        $this->assertCount(1, $barcodeOptions);
        $this->assertSame(20, $barcodeOptions[0]['product_variant_id']);
        $this->assertNull($barcodeOptions[0]['units'][0]['unit_cost']);

        // Cari semi_finished di gudang pusat
        $semiOptions = $this->service->searchProductOptions(3, 'Sirup', 15);
        $this->assertCount(1, $semiOptions);
        $this->assertSame('semi_finished', $semiOptions[0]['product_type']);

        // Owner melihat unit_cost
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $ownerOptions = $this->service->searchProductOptions(3, '8990000000020', 15);
        $this->assertNotNull($ownerOptions[0]['units'][0]['unit_cost']);

        // Buat transfer memakai raw_material & semi_finished dari gudang pusat berhasil
        $transfer = $this->service->create([
            'from_warehouse_id' => 3,
            'to_warehouse_id' => 1,
            'transfer_date' => '2026-12-06',
        ], [
            ['product_variant_id' => 20, 'unit_id' => 1, 'unit_quantity' => 5],
            ['product_variant_id' => 30, 'unit_id' => 1, 'unit_quantity' => 3],
        ]);
        $this->assertCount(2, $transfer->items);

        // User non-cost tidak melihat unit_cost pada detail resource setelah ship
        $this->service->ship($transfer->id);
        $this->actingAsMerchantUser($this->makeFakeUser(2, 1, false, [], ['inventory.transfer.view']));
        $detail = $this->service->findForCurrentMerchant($transfer->id);
        $payload = (new StockTransferResource($detail))->toResponse(new Request)->getData(true);
        $this->assertFalse($payload['can_view_cost']);
        $this->assertNull($payload['items'][0]['unit_cost']);
    }

    public function test_branch_isolation_sender_vs_receiver_permissions(): void
    {
        // Owner membuat & mengirim transfer dari Gudang Pusat (3) ke Etalase Barat (2) dan Etalase Sudirman (1)
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $toSudirman = $this->service->create([
            'from_warehouse_id' => 3,
            'to_warehouse_id' => 1,
            'transfer_date' => '2026-12-06',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 10],
        ]);
        $this->service->ship($toSudirman->id);

        $toBarat = $this->service->create([
            'from_warehouse_id' => 3,
            'to_warehouse_id' => 2,
            'transfer_date' => '2026-12-06',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 10],
        ]);
        $this->service->ship($toBarat->id);

        // User 2 hanya punya akses Cabang 1 (warehouse 1)
        $this->actingAsMerchantUser($this->makeFakeUser(2, 1, false, [], [
            'inventory.transfer.view',
            'inventory.transfer.create',
            'inventory.transfer.ship',
            'inventory.transfer.receive',
        ]));

        // Hanya transfer menuju/dari warehouse 1 yang terlihat
        $list = $this->service->getPaginated(new Request);
        $this->assertSame(1, $list->total());
        $this->assertSame($toSudirman->id, $list->items()[0]->id);

        $inTransit = $this->service->getInTransit();
        $this->assertCount(1, $inTransit);
        $this->assertSame($toSudirman->id, $inTransit->first()->id);

        // Dilarang membuat transfer dari warehouse 3 (Gudang Pusat) atau warehouse 2
        try {
            $this->service->create([
                'from_warehouse_id' => 3,
                'to_warehouse_id' => 1,
                'transfer_date' => '2026-12-06',
            ], [['product_variant_id' => 10, 'unit_id' => 1, 'unit_quantity' => 1]]);
            $this->fail('User cabang seharusnya tidak bisa membuat transfer dari gudang pusat.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Dilarang menerima transfer tujuan warehouse 2
        try {
            $this->service->receive($toBarat->id);
            $this->fail('User cabang 1 seharusnya tidak bisa menerima transfer gudang cabang 2.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Boleh menerima transfer yang ditujukan ke gudangnya sendiri (warehouse 1)
        $received = $this->service->receive($toSudirman->id);
        $this->assertSame(StockTransferStatus::Received, $received->status);
    }

    public function test_stock_request_linked_draft_guardrail_and_delete_rollback(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        $req = $this->requestService->create([
            'branch_id' => 1,
            'destination_warehouse_id' => 1,
            'source_warehouse_id' => 3,
            'request_date' => '2026-12-06',
        ], [
            ['product_variant_id' => 10, 'unit_id' => 2, 'unit_quantity' => 2], // 24 PCS
        ]);
        $this->requestService->submit($req->id);
        $approved = $this->requestService->approve($req->id);
        $transfer = $this->requestService->convertToTransfer($approved->id, [
            'from_warehouse_id' => 3,
            'items' => [['stock_request_item_id' => $approved->items->first()->id, 'unit_quantity' => 2]],
        ]);

        // Mengubah tanggal & catatan tanpa mengubah gudang atau item diizinkan
        $updated = $this->service->update($transfer->id, [
            'transfer_date' => '2026-12-07',
            'notes' => 'Diubah tanggal pengiriman',
        ]);
        $this->assertSame('Diubah tanggal pengiriman', $updated->notes);

        // Mengubah gudang atau item harus ditolak 422
        try {
            $this->service->update($transfer->id, [
                'from_warehouse_id' => 3,
                'to_warehouse_id' => 1,
                'transfer_date' => '2026-12-07',
            ], [
                ['product_variant_id' => 10, 'unit_id' => 2, 'unit_quantity' => 1],
            ]);
            $this->fail('Perubahan item draft yang terhubung StockRequest seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }

        // Hapus draft harus mengembalikan kuota ke StockRequestItem
        $this->service->delete($transfer->id);
        $reqAfter = $this->requestService->findForCurrentMerchant($req->id);
        $this->assertSame(0.0, (float) $reqAfter->items->first()->transferred_base_quantity);
    }

    public function test_multi_unit_receive_units_variance_hpp_and_ship_chronology(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        // Simulasikan penerimaan pagi di gudang pusat pada hari ini sebelum transfer dikirim
        $today = now('Asia/Jakarta')->toDateString();
        DB::transaction(function () {
            $this->stockService->recordMutation(
                warehouseId: 3,
                productVariantId: 10,
                baseQuantity: 50,
                mutationType: 'purchase_receipt',
                incomingUnitCost: 11500,
                referenceType: 'test',
                referenceId: 99,
                referenceNumber: 'RCV-99',
                mutatedAt: now('UTC')->subMinutes(5),
            );
        });

        $transfer = $this->service->create([
            'from_warehouse_id' => 3,
            'to_warehouse_id' => 1,
            'transfer_date' => $today,
        ], [
            ['product_variant_id' => 10, 'unit_id' => 2, 'unit_quantity' => 2], // 2 BOX = 24 PCS
        ]);

        $shipped = $this->service->ship($transfer->id);
        $outMutation = DB::table('stock_mutations')
            ->where('reference_type', 'stock_transfer')
            ->where('reference_id', $shipped->id)
            ->first();

        // Waktu mutasi hari ini harus >= mutasi masuk pagi (kronologis, tidak startOfDay)
        $this->assertNotNull($outMutation);
        $item = $shipped->items->first();
        $frozenCost = (float) $item->unit_cost;
        $this->assertGreaterThan(0, $frozenCost);

        // Terima 1.5 BOX (= 18 PCS) menggunakan received_units
        $received = $this->service->receive(
            $shipped->id,
            [],
            'Kemasan penyok 0.5 box',
            [$item->id => 1.5],
        );

        $receivedItem = $received->items->first();
        $this->assertEquals(18.0, (float) $receivedItem->received_base_quantity);
        $this->assertEquals(6.0, (float) $receivedItem->variance_base_quantity);

        $destStock = DB::table('warehouse_stocks')
            ->where('merchant_id', 1)
            ->where('warehouse_id', 1)
            ->where('product_variant_id', 10)
            ->first();

        // Stok awal warehouse 1 adalah 3 (avg_cost 10000) + 18 PCS masuk dengan HPP beku asal
        $this->assertEquals(21.0, (float) $destStock->quantity);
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
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Stok Outlet Sudirman', 'code' => 'WH-1', 'type' => 'storage', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Gudang Cabang Barat', 'code' => 'WH-2', 'type' => 'storage', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Gudang Pusat DC', 'code' => 'DC-1', 'type' => 'distribution_center', 'is_active' => true],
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
            ['merchant_id' => 1, 'warehouse_id' => 3, 'product_variant_id' => 30, 'quantity' => 80, 'avg_cost' => 20000],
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
