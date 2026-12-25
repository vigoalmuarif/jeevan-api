<?php

namespace Tests\Feature\Inventory;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Http\Requests\StockBatchIndexRequest;
use Modules\Inventory\Http\Requests\WriteOffStockBatchRequest;
use Modules\Inventory\Services\StockBatchService;
use Modules\Inventory\Services\StockService;
use Modules\Inventory\Services\StockTransferService;
use Modules\Merchant\Models\Merchant;
use Modules\User\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StockBatchAuditTest extends TestCase
{
    private Merchant $merchantA;

    private StockBatchService $batchService;

    private StockService $stockService;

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
            ['id' => 1, 'name' => 'Merchant A', 'status' => 'active', 'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]), 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Merchant B', 'status' => 'active', 'metadata' => json_encode([]), 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        MerchantContext::set($this->merchantA);

        $this->seedBaselineData();
        $this->batchService = app(StockBatchService::class);
        $this->stockService = app(StockService::class);
        $this->transferService = app(StockTransferService::class);
    }

    protected function tearDown(): void
    {
        StockService::resetSchemaCache();
        auth('merchant')->logout();
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_add_batch_merge_computes_weighted_average_cost(): void
    {
        $exp = Carbon::today()->addMonths(6)->toDateString();

        DB::transaction(function () use ($exp) {
            $this->batchService->addBatch(1, 1, 'LOT-A', $exp, 10, 10000);
            $this->batchService->addBatch(1, 1, 'LOT-A', $exp, 10, 20000);
        });

        $batch = DB::table('stock_batches')->where('warehouse_id', 1)->where('product_variant_id', 1)->first();
        $this->assertNotNull($batch);
        $this->assertSame(20.0, (float) $batch->qty_received);
        $this->assertSame(20.0, (float) $batch->qty_remaining);
        // Weighted average: (10*10000 + 10*20000) / 20 = 15000 (bukan 20000!)
        $this->assertSame(15000.0, (float) $batch->unit_cost);
    }

    public function test_smart_fefo_prioritizes_non_expired_batches_and_blocks_expired_sale_when_configured(): void
    {
        $expiredDate = Carbon::today()->subDays(5)->toDateString();
        $freshDate = Carbon::today()->addDays(45)->toDateString();

        DB::transaction(function () use ($expiredDate, $freshDate) {
            $m1 = $this->stockService->recordMutation(1, 1, 10, 'purchase_receipt', 10000);
            $this->batchService->addBatch(1, 1, 'LOT-EXP', $expiredDate, 10, 10000, stockMutationId: (int) $m1->id);

            $m2 = $this->stockService->recordMutation(1, 1, 10, 'purchase_receipt', 10000);
            $this->batchService->addBatch(1, 1, 'LOT-FRESH', $freshDate, 10, 10000, stockMutationId: (int) $m2->id);
        });

        // Jual 6 pcs: Smart FEFO HARUS memotong LOT-FRESH dulu (bukan LOT-EXP!)
        DB::transaction(function () {
            $this->stockService->recordMutation(1, 1, -6, 'sales_out', referenceType: 'sales_transaction', referenceId: 501, referenceNumber: 'TRX-501');
        });

        $expBatch = DB::table('stock_batches')->where('batch_number', 'LOT-EXP')->first();
        $freshBatch = DB::table('stock_batches')->where('batch_number', 'LOT-FRESH')->first();

        $this->assertSame(10.0, (float) $expBatch->qty_remaining);
        $this->assertSame(4.0, (float) $freshBatch->qty_remaining);

        // Aktifkan block_expired_sale = true lalu coba jual 6 pcs (hanya tersisa 4 pcs fresh + 10 pcs expired -> WAJIB ditolak 422!)
        DB::table('merchants')->where('id', 1)->update([
            'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false, 'block_expired_sale' => true]]),
        ]);
        MerchantContext::set(Merchant::query()->findOrFail(1));

        try {
            DB::transaction(function () {
                $this->stockService->recordMutation(1, 1, -6, 'sales_out', referenceType: 'sales_transaction', referenceId: 502);
            });
            $this->fail('Seharusnya menolak penjualan karena batch layak tidak mencukupi saat block_expired_sale=true.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('batches', $e->errors());
        }

        // Pastikan transaksi ter-rollback bersih
        $this->assertSame(4.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-FRESH')->value('qty_remaining'));
    }

    public function test_void_sales_restores_exact_batch_via_stock_mutation_batches(): void
    {
        $exp1 = Carbon::today()->addDays(20)->toDateString();
        $exp2 = Carbon::today()->addDays(60)->toDateString();

        DB::transaction(function () use ($exp1, $exp2) {
            $m1 = $this->stockService->recordMutation(1, 1, 5, 'purchase_receipt', 10000);
            $this->batchService->addBatch(1, 1, 'LOT-1', $exp1, 5, 10000, stockMutationId: (int) $m1->id);

            $m2 = $this->stockService->recordMutation(1, 1, 10, 'purchase_receipt', 10000);
            $this->batchService->addBatch(1, 1, 'LOT-2', $exp2, 10, 10000, stockMutationId: (int) $m2->id);
        });

        // Jual 8 pcs -> menyedot 5 dari LOT-1 dan 3 dari LOT-2
        DB::transaction(function () {
            $this->stockService->recordMutation(1, 1, -8, 'sales_out', referenceType: 'sales_transaction', referenceId: 777, referenceNumber: 'TRX-777');
        });

        $this->assertSame(0.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-1')->value('qty_remaining'));
        $this->assertSame(7.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-2')->value('qty_remaining'));

        // Void penjualan -> harus memulihkan persis 5 ke LOT-1 dan 3 ke LOT-2
        DB::transaction(function () {
            $this->stockService->recordMutation(1, 1, 8, 'sales_void', incomingUnitCost: 10000, referenceType: 'sales_transaction', referenceId: 777, referenceNumber: 'TRX-777');
        });

        $this->assertSame(5.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-1')->value('qty_remaining'));
        $this->assertSame(10.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-2')->value('qty_remaining'));
        $this->assertGreaterThanOrEqual(4, DB::table('stock_mutation_batches')->count());
    }

    public function test_transfer_and_quick_restock_propagate_batch_and_cancel_restores_origin(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $exp = Carbon::today()->addDays(40)->toDateString();

        // Masuk stok ber-batch di Gudang Belakang WH-2 (100 pcs)
        DB::transaction(function () use ($exp) {
            $m = $this->stockService->recordMutation(2, 1, 100, 'purchase_receipt', 12000);
            $this->batchService->addBatch(2, 1, 'LOT-PROP', $exp, 100, 12000, stockMutationId: (int) $m->id);
        });

        // 1. Quick Restock 1-Langkah: Gudang Belakang (WH-2) -> Etalase (WH-1) sebanyak 25 pcs
        $this->transferService->quickInternalTransfer(2, 1, 1, 1, 25, 'Isi ulang etalase');

        $originBatch = DB::table('stock_batches')->where('warehouse_id', 2)->where('product_variant_id', 1)->first();
        $destBatch = DB::table('stock_batches')->where('warehouse_id', 1)->where('product_variant_id', 1)->first();

        $this->assertSame(75.0, (float) $originBatch->qty_remaining);
        $this->assertNotNull($destBatch, 'Batch wajib terpropagasi ke Etalase tujuan saat Quick Restock!');
        $this->assertSame('LOT-PROP', $destBatch->batch_number);
        $this->assertSame($exp, Carbon::parse($destBatch->expiry_date)->toDateString());
        $this->assertSame(25.0, (float) $destBatch->qty_remaining);

        // 2. Transfer 2-Langkah (ship -> cancel): batch asal harus kembali utuh!
        $transfer = $this->transferService->create([
            'from_warehouse_id' => 2,
            'to_warehouse_id' => 3,
            'transfer_date' => now()->toDateString(),
            'notes' => 'Kirim ke Cabang 2',
        ], [
            ['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 15],
        ]);

        $this->transferService->ship($transfer);
        $this->assertSame(60.0, (float) DB::table('stock_batches')->where('id', $originBatch->id)->value('qty_remaining'));

        $this->transferService->cancel($transfer, 'Salah alamat');
        $this->assertSame(75.0, (float) DB::table('stock_batches')->where('id', $originBatch->id)->value('qty_remaining'));
    }

    public function test_expiry_writeoff_deducts_specific_batch_and_warehouse_stock_atomically(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        $expOld = Carbon::today()->subDays(10)->toDateString();
        $expNew = Carbon::today()->addDays(90)->toDateString();

        $oldBatchId = null;
        DB::transaction(function () use ($expOld, $expNew, &$oldBatchId) {
            $m1 = $this->stockService->recordMutation(1, 1, 10, 'purchase_receipt', 8000);
            $b1 = $this->batchService->addBatch(1, 1, 'LOT-EXPIRED', $expOld, 10, 8000, stockMutationId: (int) $m1->id);
            $oldBatchId = (int) $b1->id;

            $m2 = $this->stockService->recordMutation(1, 1, 20, 'purchase_receipt', 8000);
            $this->batchService->addBatch(1, 1, 'LOT-SAFE', $expNew, 20, 8000, stockMutationId: (int) $m2->id);
        });

        // Musnahkan 6 pcs dari batch LOT-EXPIRED
        $res = $this->batchService->writeOffBatch($oldBatchId, 6, 'Barang basi dimusnahkan');

        $this->assertStringStartsWith('WOF-', $res['reference_no']);
        $this->assertSame(6.0, $res['quantity_written_off']);
        $this->assertSame(4.0, $res['qty_remaining']);

        // Saldo batch spesifik berkurang, batch aman tidak tersentuh, warehouse_stocks berkurang 6 (30 -> 24)
        $this->assertSame(4.0, (float) DB::table('stock_batches')->where('id', $oldBatchId)->value('qty_remaining'));
        $this->assertSame(20.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-SAFE')->value('qty_remaining'));
        $this->assertSame(24.0, (float) DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->value('quantity'));
        $this->assertDatabaseHas('stock_expiry_writeoffs', ['id' => $res['writeoff_id'], 'reference_no' => $res['reference_no']]);
        $this->assertDatabaseHas('stock_expiry_writeoff_items', ['stock_batch_id' => $oldBatchId, 'quantity' => '6.0000']);
        $this->assertDatabaseHas('stock_mutations', ['id' => $res['stock_mutation_id'], 'mutation_type' => 'expiry_writeoff']);

        // Tolak jika melebihi sisa batch (sisa 4, coba musnahkan 10)
        try {
            $this->batchService->writeOffBatch($oldBatchId, 10, 'Melebihi sisa');
            $this->fail('Seharusnya menolak pemusnahan melebihi sisa batch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }

        // Cek Detail & Traceability
        $detail = $this->batchService->getDetail($oldBatchId);
        $this->assertFalse($detail['batch']['has_drift']);
        $this->assertGreaterThanOrEqual(2, count($detail['mutations']));
        $this->assertSame('expiry_writeoff', $detail['mutations'][0]['mutation_type']);
    }

    public function test_monitoring_enforces_branch_isolation_cost_masking_pagination_and_sql_summary(): void
    {
        // Buat 3 batch di WH-1 (Branch 1), WH-3 (Branch 2), dan WH-99 (Merchant B)
        DB::table('stock_batches')->insert([
            ['id' => 10, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 1, 'batch_number' => 'B-EXP', 'expiry_date' => Carbon::today()->subDays(2)->toDateString(), 'qty_received' => 10, 'qty_remaining' => 10, 'unit_cost' => 5000, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 11, 'merchant_id' => 1, 'warehouse_id' => 3, 'product_variant_id' => 1, 'batch_number' => 'B-BR2', 'expiry_date' => Carbon::today()->addDays(15)->toDateString(), 'qty_received' => 20, 'qty_remaining' => 20, 'unit_cost' => 6000, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 12, 'merchant_id' => 2, 'warehouse_id' => 99, 'product_variant_id' => 99, 'batch_number' => 'B-M2', 'expiry_date' => Carbon::today()->subDays(1)->toDateString(), 'qty_received' => 50, 'qty_remaining' => 50, 'unit_cost' => 9000, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Staff dibatasi hanya ke Branch 1 dan tanpa inventory.report
        DB::table('user_branches')->insert(['user_id' => 5, 'branch_id' => 1, 'merchant_id' => 1]);
        $this->actingAsMerchantUser($this->makeFakeUser(5, 1, false, ['staff'], ['inventory.view']));

        $res = $this->batchService->monitoring(['per_page' => 1]);
        $this->assertSame(1, $res['summary']['total_batches']);
        $this->assertSame(1, $res['summary']['expired_count']);
        $this->assertFalse($res['summary']['can_view_cost']);
        $this->assertNull($res['summary']['expired_value']);
        $this->assertCount(1, $res['items']);
        $this->assertSame('B-EXP', $res['items'][0]['batch_number']);
        $this->assertNull($res['items'][0]['unit_cost']);
        $this->assertNull($res['items'][0]['stock_value']);
        $this->assertSame('pos_primary', $res['items'][0]['warehouse_role']);

        // Staff Cabang 1 tidak boleh akses detail batch Cabang 2 (id=11) atau Merchant B (id=12)
        try {
            $this->batchService->getDetail(11);
            $this->fail('Seharusnya 404 untuk batch cabang lain.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        // Owner melihat kedua batch Merchant A (tidak melihat Merchant B) + melihat nilai valuasi & pagination
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $ownerPage1 = $this->batchService->monitoring(['per_page' => 1, 'page' => 1]);
        $this->assertSame(2, $ownerPage1['summary']['total_batches']);
        $this->assertTrue($ownerPage1['summary']['can_view_cost']);
        $this->assertSame('50000.00', $ownerPage1['summary']['expired_value']);
        $this->assertSame('120000.00', $ownerPage1['summary']['expiring_30_value']);
        $this->assertSame(2, $ownerPage1['meta']['last_page']);
        $this->assertCount(1, $ownerPage1['items']);
    }

    public function test_search_barcode_wildcard_escaping_csv_sanitization_and_zero_n_plus_one(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        DB::table('products')->where('id', 1)->update(['name' => '=HYPERLINK("http://evil") 100%']);

        for ($i = 1; $i <= 25; $i++) {
            DB::table('stock_batches')->insert([
                'merchant_id' => 1,
                'warehouse_id' => ($i % 2 === 0 ? 1 : 2),
                'product_variant_id' => 1,
                'batch_number' => "LOT-{$i}",
                'expiry_date' => Carbon::today()->addDays($i * 5)->toDateString(),
                'qty_received' => 10,
                'qty_remaining' => 10,
                'unit_cost' => 1000,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Search by barcode
        $byBarcode = $this->batchService->monitoring(['search' => '899000111222']);
        $this->assertSame(25, $byBarcode['meta']['total']);

        // Wildcard escaping: cari "100%" cocok, cari "999%" kosong
        $this->assertSame(25, $this->batchService->monitoring(['search' => '100%'])['meta']['total']);
        $this->assertSame(0, $this->batchService->monitoring(['search' => '999%'])['meta']['total']);

        // Zero N+1 untuk 25 baris
        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->batchService->monitoring(['per_page' => 25]);
        $queries = collect(DB::getQueryLog())
            ->reject(fn ($q) => str_contains(strtolower($q['query']), 'sqlite_master') || str_contains(strtolower($q['query']), 'pragma'))
            ->values();
        DB::disableQueryLog();

        $this->assertCount(25, $res['items']);
        $this->assertLessThanOrEqual(6, $queries->count(), 'Terdeteksi N+1 query pada monitoring batch! Total: '.$queries->count());

        // Export CSV formula sanitization
        $csvResponse = $this->batchService->streamExportCsv([]);
        ob_start();
        $csvResponse->sendContent();
        $csv = (string) ob_get_clean();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('HPP Batch', $csv);
    }

    public function test_form_requests_and_custom_expiry_thresholds(): void
    {
        DB::table('merchants')->where('id', 1)->update([
            'metadata' => json_encode(['inventory' => ['expiry_critical_days' => 7, 'expiry_warning_days' => 14]]),
        ]);
        MerchantContext::set(Merchant::query()->findOrFail(1));
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        $opts = $this->batchService->getOptions();
        $this->assertSame(7, $opts['thresholds']['critical_days']);
        $this->assertSame(14, $opts['thresholds']['warning_days']);

        $vIndex = Validator::make(['status' => 'invalid', 'per_page' => 500], (new StockBatchIndexRequest)->rules());
        $this->assertTrue($vIndex->fails());
        $this->assertArrayHasKey('status', $vIndex->errors()->toArray());
        $this->assertArrayHasKey('per_page', $vIndex->errors()->toArray());

        $vWriteOff = Validator::make(['quantity' => 0, 'note' => 'ab'], (new WriteOffStockBatchRequest)->rules());
        $this->assertTrue($vWriteOff->fails());
        $this->assertArrayHasKey('quantity', $vWriteOff->errors()->toArray());
        $this->assertArrayHasKey('note', $vWriteOff->errors()->toArray());
    }

    private function actingAsMerchantUser(User $user): void
    {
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
        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Pusat', 'code' => 'CBG-01', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang Timur', 'code' => 'CBG-02', 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'name' => 'Cabang B', 'code' => 'CBG-B', 'is_active' => true],
        ]);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Etalase Pusat', 'code' => 'WH-POS1', 'type' => 'storage', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Gudang Belakang Pusat', 'code' => 'WH-BR1', 'type' => 'storage', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Etalase Timur', 'code' => 'WH-POS2', 'type' => 'storage', 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'name' => 'Gudang M2', 'code' => 'WH-M2', 'type' => 'storage', 'is_active' => true],
        ]);

        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 2, 'is_primary' => false, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 3, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 2, 'branch_id' => 99, 'warehouse_id' => 99, 'is_primary' => true, 'is_active' => true],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Botol', 'code' => 'BTL', 'is_active' => true],
        ]);

        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Susu UHT Segar', 'type' => 'product', 'track_stock' => true, 'track_expiry' => true, 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'name' => 'Produk M2', 'type' => 'product', 'track_stock' => true, 'track_expiry' => true, 'is_active' => true],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => '1 Liter', 'sku' => 'UHT-1L', 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'product_id' => 99, 'name' => 'Std', 'sku' => 'M2-1', 'is_active' => true],
        ]);

        DB::table('product_variant_units')->insert([
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'barcode' => '899000111222', 'cost' => 10000, 'is_active' => true],
            ['merchant_id' => 2, 'product_variant_id' => 99, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'barcode' => null, 'cost' => 10000, 'is_active' => true],
        ]);
    }

    private function createSchema(): void
    {
        $tables = [
            'stock_expiry_writeoff_items', 'stock_expiry_writeoffs', 'stock_mutation_batches', 'stock_batches',
            'stock_transfer_items', 'stock_transfers', 'stock_mutations', 'warehouse_stocks',
            'product_variant_units', 'product_variants', 'products', 'units',
            'user_branches', 'branch_warehouses', 'warehouses', 'branches', 'merchants',
        ];
        foreach ($tables as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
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
        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('merchant_id');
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
            $table->string('type');
            $table->boolean('track_stock')->default(true);
            $table->boolean('track_expiry')->default(false);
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
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(false);
            $table->string('barcode')->nullable();
            $table->decimal('cost', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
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
            $table->unique(['warehouse_id', 'product_variant_id']);
        });
        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type');
            $table->decimal('quantity', 18, 4);
            $table->decimal('quantity_before', 18, 4);
            $table->decimal('quantity_after', 18, 4);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->decimal('avg_cost_after', 18, 4)->default(0);
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number');
            $table->unsignedBigInteger('from_warehouse_id');
            $table->unsignedBigInteger('to_warehouse_id');
            $table->date('transfer_date');
            $table->string('status');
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
            $table->decimal('unit_quantity', 18, 4);
            $table->decimal('conversion_rate', 18, 6);
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('received_base_quantity', 18, 4)->nullable();
            $table->decimal('variance_base_quantity', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->nullable();
            $table->string('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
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
        });
        Schema::create('stock_mutation_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('stock_mutation_id');
            $table->unsignedBigInteger('stock_batch_id');
            $table->decimal('quantity', 15, 4);
            $table->timestamps();
        });
        Schema::create('stock_expiry_writeoffs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('reference_no')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('stock_expiry_writeoff_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_expiry_writeoff_id');
            $table->unsignedBigInteger('stock_batch_id');
            $table->decimal('quantity', 15, 4);
            $table->timestamps();
        });
    }
}
