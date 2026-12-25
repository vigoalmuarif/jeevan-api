<?php

namespace Tests\Feature\Inventory;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Http\Requests\StockCardRequest;
use Modules\Inventory\Http\Requests\StockMutationIndexRequest;
use Modules\Inventory\Services\StockBatchService;
use Modules\Inventory\Services\StockMutationService;
use Modules\Inventory\Services\StockService;
use Modules\Inventory\Transformers\StockMutationListResource;
use Modules\Merchant\Models\Merchant;
use Modules\User\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StockMutationAuditTest extends TestCase
{
    private Merchant $merchantA;

    private StockMutationService $mutationService;

    private StockService $stockService;

    private StockBatchService $batchService;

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
            [
                'id' => 1,
                'name' => 'Merchant A',
                'status' => 'active',
                'timezone' => 'Asia/Jakarta',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Merchant B',
                'status' => 'active',
                'timezone' => 'Asia/Jakarta',
                'metadata' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        MerchantContext::set($this->merchantA);

        $this->seedBaselineData();
        $this->mutationService = app(StockMutationService::class);
        $this->stockService = app(StockService::class);
        $this->batchService = app(StockBatchService::class);
    }

    protected function tearDown(): void
    {
        StockService::resetSchemaCache();
        auth('merchant')->logout();
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_warehouse_centric_listing_includes_dc_and_prevents_shared_warehouse_fan_out(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        // WH-3 = Gudang Pusat (DC, tidak terhubung ke branch_warehouses)
        // WH-4 = Shared Warehouse terhubung ke Cabang 1 & Cabang 2 (2 baris aktif + 1 baris nonaktif)
        DB::transaction(function () {
            $this->stockService->recordMutation(3, 1, 50, 'purchase_receipt', 10000, referenceNumber: 'GR-DC-001');
            $this->stockService->recordMutation(4, 1, 30, 'purchase_receipt', 12000, referenceNumber: 'GR-SHARED-001');
        });

        $request = Request::create('/api/stock-mutations', 'GET');
        $paginator = $this->mutationService->getPaginated($request);

        // Harus tepat 2 baris (1 DC + 1 Shared tanpa duplikasi fan-out!)
        $this->assertSame(2, $paginator->total());

        $rows = collect($paginator->items())->keyBy('reference_number');
        $this->assertTrue($rows->has('GR-DC-001'));
        $this->assertTrue($rows->has('GR-SHARED-001'));

        $dcRow = $rows->get('GR-DC-001');
        $this->assertSame('distribution_center', $dcRow->warehouse_role);
        $this->assertSame([], $dcRow->branches);
        $this->assertNull($dcRow->branch_id);

        $sharedRow = $rows->get('GR-SHARED-001');
        $this->assertCount(2, $sharedRow->branches);
        $this->assertSame('backroom', $sharedRow->warehouse_role);

        // Filter warehouse_role = distribution_center hanya mengembalikan mutasi DC
        $dcOnly = $this->mutationService->getPaginated(
            Request::create('/api/stock-mutations', 'GET', ['filter' => ['warehouse_role' => 'distribution_center']])
        );
        $this->assertSame(1, $dcOnly->total());
        $this->assertSame('GR-DC-001', $dcOnly->items()[0]->reference_number);
    }

    public function test_multi_merchant_and_branch_isolation_across_listing_detail_and_stock_card(): void
    {
        // Seed mutasi Merchant A di WH-1 (Cabang 1), WH-2 (Cabang 2), WH-3 (DC)
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $mWh1 = null;
        $mWh2 = null;
        $mDc = null;
        DB::transaction(function () use (&$mWh1, &$mWh2, &$mDc) {
            $mWh1 = $this->stockService->recordMutation(1, 1, 20, 'opening_stock', 10000, referenceNumber: 'ADJ-B1');
            $mWh2 = $this->stockService->recordMutation(2, 1, 15, 'opening_stock', 10000, referenceNumber: 'ADJ-B2');
            $mDc = $this->stockService->recordMutation(3, 1, 100, 'purchase_receipt', 9500, referenceNumber: 'GR-DC');
        });

        // Seed mutasi Merchant B
        DB::table('stock_mutations')->insert([
            'merchant_id' => 2,
            'warehouse_id' => 99,
            'product_variant_id' => 99,
            'mutation_type' => 'purchase_receipt',
            'quantity' => 77,
            'quantity_before' => 0,
            'quantity_after' => 77,
            'unit_cost' => 5000,
            'total_cost' => 385000,
            'avg_cost_after' => 5000,
            'reference_number' => 'MERCHANT-B-SECRET',
            'mutated_at' => now(),
            'created_at' => now(),
        ]);

        // User terbatas Cabang 1 saja (user_id = 2)
        $branch1User = $this->makeFakeUser(2, 1, false, [], ['inventory.movement.view']);
        $this->actingAsMerchantUser($branch1User);

        $paginator = $this->mutationService->getPaginated(Request::create('/api/stock-mutations', 'GET'));
        $refs = collect($paginator->items())->pluck('reference_number')->all();

        $this->assertSame(['ADJ-B1'], $refs);
        $this->assertNotContains('ADJ-B2', $refs);
        $this->assertNotContains('GR-DC', $refs);
        $this->assertNotContains('MERCHANT-B-SECRET', $refs);

        // Summary juga wajib terisolasi hanya Cabang 1
        $summary = $this->mutationService->getSummary(Request::create('/api/stock-mutations/summary', 'GET'));
        $this->assertSame(1, $summary['total_mutations']);
        $this->assertSame(20.0, $summary['total_in_qty']);

        // Detail mutasi WH-1 boleh, WH-2 & DC wajib 403
        $detailB1 = $this->mutationService->getDetail((int) $mWh1->id);
        $this->assertSame('ADJ-B1', $detailB1['reference_number']);

        foreach ([(int) $mWh2->id, (int) $mDc->id] as $forbiddenId) {
            try {
                $this->mutationService->getDetail($forbiddenId);
                $this->fail('Seharusnya 403 saat akses detail mutasi cabang lain / DC.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }

        // Stock card untuk WH-2 wajib 403
        try {
            $this->mutationService->getStockCard(['warehouse_id' => 2, 'product_variant_id' => 1]);
            $this->fail('Seharusnya 403 saat akses Kartu Stok cabang lain.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_cost_masking_for_staff_vs_owner_and_report_permission(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $mut = null;
        DB::transaction(function () use (&$mut) {
            $mut = $this->stockService->recordMutation(1, 1, 10, 'purchase_receipt', 15000, referenceNumber: 'GR-COST-1');
        });

        // 1. Staf tanpa inventory.report -> SEMUA cost field wajib NULL & tidak ada di CSV
        $staff = $this->makeFakeUser(2, 1, false, [], ['inventory.movement.view']);
        $this->actingAsMerchantUser($staff);

        $listRequest = Request::create('/api/stock-mutations', 'GET');
        $paginator = $this->mutationService->getPaginated($listRequest);
        $resource = (new StockMutationListResource($paginator->items()[0]))->toArray($listRequest);
        $this->assertFalse($resource['can_view_cost']);
        $this->assertNull($resource['unit_cost']);
        $this->assertNull($resource['total_cost']);
        $this->assertNull($resource['avg_cost_after']);

        $summary = $this->mutationService->getSummary(Request::create('/api/stock-mutations/summary', 'GET'));
        $this->assertFalse($summary['can_view_cost']);
        $this->assertNull($summary['total_in_value']);
        $this->assertNull($summary['net_value']);

        $detail = $this->mutationService->getDetail((int) $mut->id);
        $this->assertNull($detail['unit_cost']);
        $this->assertNull($detail['total_cost']);

        $card = $this->mutationService->getStockCard(['warehouse_id' => 1, 'product_variant_id' => 1]);
        $this->assertFalse($card['can_view_cost']);
        $this->assertNull($card['opening']['value']);
        $this->assertNull($card['closing']['value']);
        $this->assertNull($card['items'][0]['unit_cost']);
        $this->assertNull($card['items'][0]['balance_value']);

        $staffCsv = $this->captureStreamedCsv($this->mutationService->streamExportCsv($listRequest));
        $this->assertStringNotContainsString('HPP / Unit', $staffCsv);
        $this->assertStringNotContainsString('15000.00', $staffCsv);

        // 2. User dengan permission inventory.report -> melihat seluruh nilai HPP
        $auditor = $this->makeFakeUser(2, 1, false, [], ['inventory.movement.view', 'inventory.report']);
        $this->actingAsMerchantUser($auditor);

        $auditorSummary = $this->mutationService->getSummary(Request::create('/api/stock-mutations/summary', 'GET'));
        $this->assertTrue($auditorSummary['can_view_cost']);
        $this->assertSame(150000.0, $auditorSummary['total_in_value']);

        $auditorCard = $this->mutationService->getStockCard(['warehouse_id' => 1, 'product_variant_id' => 1]);
        $this->assertTrue($auditorCard['can_view_cost']);
        $this->assertSame(150000.0, $auditorCard['closing']['value']);
        $this->assertSame(15000.0, $auditorCard['items'][0]['unit_cost']);

        $auditorCsv = $this->captureStreamedCsv($this->mutationService->streamExportCsv($listRequest));
        $this->assertStringContainsString('HPP / Unit', $auditorCsv);
        $this->assertStringContainsString('15000.00', $auditorCsv);
    }

    public function test_filters_date_range_timezone_mutation_type_direction_product_type_barcode_and_soft_deleted_ledger(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        // Catat mutasi pada batas timezone Asia/Jakarta (UTC+7):
        // 2026-05-09 18:00:00 UTC = 2026-05-10 01:00:00 WIB (sudah masuk tanggal 2026-05-10 WIB!)
        DB::transaction(function () {
            $this->stockService->recordMutation(
                warehouseId: 1,
                productVariantId: 1,
                baseQuantity: 25,
                mutationType: 'stock_adjustment',
                incomingUnitCost: 10000,
                referenceNumber: 'ADJ-WIB-10',
                notes: '=HYPERLINK("http://evil") catatan audit',
                mutatedAt: '2026-05-09 18:00:00',
            );
            $this->stockService->recordMutation(
                warehouseId: 1,
                productVariantId: 2, // Produk semi_finished
                baseQuantity: 12,
                mutationType: 'opening_stock',
                incomingUnitCost: 8000,
                referenceNumber: 'OPN-SEMI-01',
                mutatedAt: '2026-05-08 10:00:00',
            );
            $this->stockService->recordMutation(
                warehouseId: 1,
                productVariantId: 1,
                baseQuantity: -5,
                mutationType: 'expiry_writeoff',
                referenceNumber: 'WOF-001',
                mutatedAt: '2026-05-10 10:00:00',
            );
        });

        // Soft-delete produk 2 (semi_finished) -> histori ledger TETAP harus terbaca!
        DB::table('products')->where('id', 2)->update(['deleted_at' => now()]);

        // 1. Filter date_from = 2026-05-10 WIB harus menangkap mutasi 2026-05-09 18:00 UTC!
        $may10 = $this->mutationService->getPaginated(Request::create('/api/stock-mutations', 'GET', [
            'filter' => ['date_from' => '2026-05-10', 'date_to' => '2026-05-10'],
        ]));
        $may10Refs = collect($may10->items())->pluck('reference_number')->all();
        $this->assertContains('ADJ-WIB-10', $may10Refs);
        $this->assertContains('WOF-001', $may10Refs);
        $this->assertNotContains('OPN-SEMI-01', $may10Refs);

        // 2. Filter mutation_type = stock_adjustment (tipe aktual DB!)
        $adjOnly = $this->mutationService->getPaginated(Request::create('/api/stock-mutations', 'GET', [
            'filter' => ['mutation_type' => 'stock_adjustment'],
        ]));
        $this->assertSame(1, $adjOnly->total());
        $this->assertSame('ADJ-WIB-10', $adjOnly->items()[0]->reference_number);

        // 3. Filter direction = out
        $outOnly = $this->mutationService->getPaginated(Request::create('/api/stock-mutations', 'GET', [
            'filter' => ['direction' => 'out'],
        ]));
        $this->assertSame(1, $outOnly->total());
        $this->assertSame('WOF-001', $outOnly->items()[0]->reference_number);

        // 4. Filter product_type = semi_finished (produk sudah soft-deleted tapi tetap muncul di ledger!)
        $semiOnly = $this->mutationService->getPaginated(Request::create('/api/stock-mutations', 'GET', [
            'filter' => ['product_type' => 'semi_finished'],
        ]));
        $this->assertSame(1, $semiOnly->total());
        $this->assertSame('OPN-SEMI-01', $semiOnly->items()[0]->reference_number);
        $this->assertTrue((bool) $semiOnly->items()[0]->is_product_deleted);

        // 5. Barcode search (barcode SKU-001 = 8991234567890)
        $barcodeSearch = $this->mutationService->getPaginated(Request::create('/api/stock-mutations', 'GET', [
            'filter' => ['search' => '8991234567890'],
        ]));
        $this->assertSame(2, $barcodeSearch->total());

        // 6. CSV Formula Injection Escape pada notes ('=HYPERLINK...')
        $csv = $this->captureStreamedCsv($this->mutationService->streamExportCsv(Request::create('/api/stock-mutations/export', 'GET')));
        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    public function test_stock_card_opening_closing_chronological_batches_and_drift_detection(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $exp = Carbon::today()->addMonths(6)->toDateString();

        // Mutasi sebelum periode (2026-04-28 WIB): masuk 10 @ Rp10.000
        // Mutasi dalam periode Mei 2026:
        //   - 2026-05-02: masuk 20 @ Rp13.000 (ber-batch LOT-MEI) -> saldo 30, avg = (10*10000 + 20*13000)/30 = 12000
        //   - 2026-05-05: keluar 5 (penjualan) -> saldo 25, avg 12000
        // Mutasi setelah periode (2026-06-03): keluar 4 -> saldo 21
        DB::transaction(function () use ($exp) {
            $mApr = $this->stockService->recordMutation(1, 1, 10, 'opening_stock', 10000, referenceNumber: 'OPN-APR', mutatedAt: '2026-04-28 03:00:00');
            $this->batchService->addBatch(1, 1, 'LOT-APR', $exp, 10, 10000, stockMutationId: (int) $mApr->id);

            $mMayIn = $this->stockService->recordMutation(1, 1, 20, 'purchase_receipt', 13000, referenceNumber: 'GR-MAY', mutatedAt: '2026-05-02 04:00:00');
            $this->batchService->addBatch(1, 1, 'LOT-MEI', $exp, 20, 13000, stockMutationId: (int) $mMayIn->id);

            $this->stockService->recordMutation(1, 1, -5, 'sales_out', referenceNumber: 'POS-MAY', mutatedAt: '2026-05-05 05:00:00');
            $this->stockService->recordMutation(1, 1, -4, 'sales_out', referenceNumber: 'POS-JUN', mutatedAt: '2026-06-03 05:00:00');
        });

        $card = $this->mutationService->getStockCard([
            'warehouse_id' => 1,
            'product_variant_id' => 1,
            'date_from' => '2026-05-01',
            'date_to' => '2026-05-31',
        ]);

        // Opening = 10 @ 10000 = 100000
        $this->assertSame(10.0, $card['opening']['quantity']);
        $this->assertSame(10000.0, $card['opening']['avg_cost']);
        $this->assertSame(100000.0, $card['opening']['value']);

        // Period summary: +20 masuk, -5 keluar, net +15
        $this->assertSame(2, $card['summary']['total_mutations']);
        $this->assertSame(20.0, $card['summary']['total_in_qty']);
        $this->assertSame(5.0, $card['summary']['total_out_qty']);
        $this->assertSame(15.0, $card['summary']['net_qty']);

        // Closing per 31 Mei = 25 @ 12000 = 300000 (tidak terpengaruh POS-JUN!)
        $this->assertSame(25.0, $card['closing']['quantity']);
        $this->assertSame(12000.0, $card['closing']['avg_cost']);
        $this->assertSame(300000.0, $card['closing']['value']);

        // Urutan kronologis ASC: GR-MAY dulu, lalu POS-MAY
        $this->assertCount(2, $card['items']);
        $this->assertSame('GR-MAY', $card['items'][0]['reference_number']);
        $this->assertSame(20.0, $card['items'][0]['in_qty']);
        $this->assertSame(30.0, $card['items'][0]['quantity_after']);
        $this->assertNotEmpty($card['items'][0]['batches']);
        $this->assertSame('LOT-MEI', $card['items'][0]['batches'][0]['batch_number']);

        $this->assertSame('POS-MAY', $card['items'][1]['reference_number']);
        $this->assertSame(5.0, $card['items'][1]['out_qty']);
        $this->assertSame(25.0, $card['items'][1]['quantity_after']);

        // Integrity: belum ada drift (ledger latest = 21, warehouse_stocks = 21)
        $this->assertFalse($card['integrity']['has_drift']);
        $this->assertSame(21.0, $card['integrity']['ledger_latest_qty']);
        $this->assertSame(21.0, $card['integrity']['current_stock_qty']);

        // Simulasikan korupsi langsung pada warehouse_stocks -> drift harus terdeteksi!
        DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->update(['quantity' => 99]);
        $driftCard = $this->mutationService->getStockCard([
            'warehouse_id' => 1,
            'product_variant_id' => 1,
            'date_from' => '2026-05-01',
            'date_to' => '2026-05-31',
        ]);
        $this->assertTrue($driftCard['integrity']['has_drift']);
        $this->assertSame(78.0, $driftCard['integrity']['drift_qty']);

        // Export CSV Kartu Stok harus memuat SALDO AWAL, baris mutasi, dan SALDO AKHIR
        $cardCsv = $this->captureStreamedCsv($this->mutationService->streamStockCardExportCsv([
            'warehouse_id' => 1,
            'product_variant_id' => 1,
            'date_from' => '2026-05-01',
            'date_to' => '2026-05-31',
        ]));
        $this->assertStringContainsString('KARTU STOK (BIN CARD)', $cardCsv);
        $this->assertStringContainsString('SALDO AWAL PERIODE', $cardCsv);
        $this->assertStringContainsString('GR-MAY', $cardCsv);
        $this->assertStringContainsString('SALDO AKHIR PERIODE', $cardCsv);
    }

    public function test_options_variant_options_and_request_validation(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        $options = $this->mutationService->getFilterOptions();
        $this->assertTrue($options['can_view_cost']);
        $this->assertSame('Asia/Jakarta', $options['merchant_timezone']);
        $this->assertCount(18, $options['mutation_types']);

        $types = collect($options['mutation_types'])->pluck('value')->all();
        $this->assertContains('stock_adjustment', $types);
        $this->assertContains('stock_opname', $types);
        $this->assertContains('opening_stock', $types);
        $this->assertContains('transfer_out', $types);
        $this->assertContains('expiry_writeoff', $types);

        // Variant options pencarian berdasarkan barcode
        $variants = $this->mutationService->getVariantOptions(
            Request::create('/api/stock-mutations/variant-options', 'GET', ['search' => '8991234567890', 'warehouse_id' => 1])
        );
        $this->assertCount(1, $variants);
        $this->assertSame('SKU-001', $variants[0]['sku']);

        // Validasi StockMutationIndexRequest: date_to < date_from wajib gagal
        $indexRules = (new StockMutationIndexRequest)->rules();
        $invalidIndex = Validator::make([
            'filter' => ['date_from' => '2026-05-20', 'date_to' => '2026-05-10', 'direction' => 'sideways'],
        ], $indexRules);
        $this->assertTrue($invalidIndex->fails());
        $this->assertArrayHasKey('filter.date_to', $invalidIndex->errors()->toArray());
        $this->assertArrayHasKey('filter.direction', $invalidIndex->errors()->toArray());

        // Validasi StockCardRequest: warehouse_id & product_variant_id wajib ada
        $cardRules = (new StockCardRequest)->rules();
        $invalidCard = Validator::make(['date_from' => '2026-05-20', 'date_to' => '2026-05-01'], $cardRules);
        $this->assertTrue($invalidCard->fails());
        $this->assertArrayHasKey('warehouse_id', $invalidCard->errors()->toArray());
        $this->assertArrayHasKey('product_variant_id', $invalidCard->errors()->toArray());
        $this->assertArrayHasKey('date_to', $invalidCard->errors()->toArray());
    }

    // =========================================================================
    // Test Helpers & Minimal Schema
    // =========================================================================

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

    private function seedBaselineData(): void
    {
        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner Budi', 'is_all_branches' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Staf Ani', 'is_all_branches' => false],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Pusat', 'code' => 'CB-01', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang Barat', 'code' => 'CB-02', 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'name' => 'Cabang Merchant B', 'code' => 'CB-B', 'is_active' => true],
        ]);

        DB::table('user_branches')->insert([
            ['merchant_id' => 1, 'user_id' => 2, 'branch_id' => 1],
        ]);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Etalase Pusat', 'code' => 'WH-01', 'type' => 'pos', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Etalase Barat', 'code' => 'WH-02', 'type' => 'pos', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Gudang Pusat DC', 'code' => 'DC-01', 'type' => 'storage', 'is_active' => true],
            ['id' => 4, 'merchant_id' => 1, 'name' => 'Gudang Bersama Regional', 'code' => 'SH-01', 'type' => 'storage', 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'name' => 'Gudang B', 'code' => 'WH-B', 'type' => 'pos', 'is_active' => true],
        ]);

        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 2, 'is_primary' => true, 'is_active' => true],
            // Shared warehouse terhubung ke 2 cabang aktif + 1 link nonaktif untuk uji anti-fanout
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 4, 'is_primary' => false, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 4, 'is_primary' => false, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 1, 'is_primary' => false, 'is_active' => false],
            ['merchant_id' => 2, 'branch_id' => 99, 'warehouse_id' => 99, 'is_primary' => true, 'is_active' => true],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Pieces', 'code' => 'PCS'],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Pieces', 'code' => 'PCS'],
        ]);

        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi Arabika', 'type' => 'product', 'track_stock' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Sirup Gula Aren', 'type' => 'semi_finished', 'track_stock' => true, 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'name' => 'Rahasia B', 'type' => 'product', 'track_stock' => true, 'is_active' => true],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => '250g', 'sku' => 'SKU-001', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'name' => '1L', 'sku' => 'SKU-002', 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'product_id' => 99, 'name' => 'Default', 'sku' => 'SKU-B', 'is_active' => true],
        ]);

        DB::table('product_variant_units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 10000, 'barcode' => '8991234567890'],
            ['id' => 2, 'merchant_id' => 1, 'product_variant_id' => 2, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 8000, 'barcode' => '8990000000002'],
            ['id' => 99, 'merchant_id' => 2, 'product_variant_id' => 99, 'unit_id' => 2, 'is_base' => true, 'conversion_value' => 1, 'cost' => 5000, 'barcode' => '8999999999999'],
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
            $table->string('code');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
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
            $table->string('code');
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

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code');
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('track_stock')->default(true);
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
            $table->boolean('is_base')->default(false);
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->decimal('cost', 15, 2)->default(0);
            $table->string('barcode')->nullable();
            $table->softDeletes();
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
    }
}
