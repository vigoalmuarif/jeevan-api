<?php

namespace Tests\Feature\Inventory;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Http\Requests\StoreStockAdjustmentRequest;
use Modules\Inventory\Services\StockAdjustmentService;
use Modules\Inventory\Services\StockBatchService;
use Modules\Inventory\Services\StockService;
use Modules\Inventory\Transformers\StockAdjustmentResource;
use Modules\Merchant\Models\Merchant;
use Modules\User\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StockAdjustmentAuditTest extends TestCase
{
    private Merchant $merchantA;

    private StockAdjustmentService $adjustmentService;

    private StockService $stockService;

    private StockBatchService $batchService;

    protected function setUp(): void
    {
        parent::setUp();
        StockService::resetSchemaCache();
        MerchantContext::clear();
        auth('merchant')->logout();
        Carbon::setTestNow();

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
        $this->adjustmentService = app(StockAdjustmentService::class);
        $this->stockService = app(StockService::class);
        $this->batchService = app(StockBatchService::class);
    }

    protected function tearDown(): void
    {
        StockService::resetSchemaCache();
        Carbon::setTestNow();
        auth('merchant')->logout();
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_independent_dc_and_raw_material_and_semi_finished_can_be_adjusted_posted_and_voided(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        // WH-3 = Gudang Pusat DC (tanpa branch_warehouses); Variant 2 = raw_material; Variant 3 = semi_finished
        $options = $this->adjustmentService->searchProductOptions(3, 'opening_stock', '', 20);
        $types = collect($options)->pluck('product_type')->unique()->values()->all();
        $this->assertContains('product', $types);
        $this->assertContains('raw_material', $types);
        $this->assertContains('semi_finished', $types);

        // Pencarian barcode pada DC juga harus berfungsi
        $byBarcode = $this->adjustmentService->searchProductOptions(3, 'opening_stock', '8990000000002', 20);
        $this->assertCount(1, $byBarcode);
        $this->assertSame('RAW-001', $byBarcode[0]['sku']);

        // Buat & posting penyesuaian desimal (0.5 kg bahan baku + 2.5 L setengah jadi) di DC
        $draft = $this->adjustmentService->create([
            'warehouse_id' => 3,
            'adjustment_date' => now('Asia/Jakarta')->toDateString(),
            'reason' => 'opening_stock',
            'adjustment_mode' => 'delta',
            'notes' => 'Saldo awal DC',
            'items' => [
                ['product_variant_id' => 2, 'unit_id' => 1, 'unit_quantity' => 0.5, 'unit_cost' => 40000, 'notes' => 'Biji kopi'],
                ['product_variant_id' => 3, 'unit_id' => 1, 'unit_quantity' => 2.5, 'unit_cost' => 18000, 'notes' => 'Sirup'],
            ],
        ]);

        $this->assertSame('distribution_center', $draft['warehouse_role']);
        $this->assertSame([], $draft['branches']);

        $posted = $this->adjustmentService->post($draft['id']);
        $this->assertSame('posted', $posted['status']);
        $this->assertSame(0.5, (float) DB::table('warehouse_stocks')->where('warehouse_id', 3)->where('product_variant_id', 2)->value('quantity'));
        $this->assertSame(2.5, (float) DB::table('warehouse_stocks')->where('warehouse_id', 3)->where('product_variant_id', 3)->value('quantity'));

        // Void harus mengembalikan kedua item ke 0
        $voided = $this->adjustmentService->void($draft['id'], 'Batal saldo awal DC');
        $this->assertSame('voided', $voided['status']);
        $this->assertSame(0.0, (float) DB::table('warehouse_stocks')->where('warehouse_id', 3)->where('product_variant_id', 2)->value('quantity'));
        $this->assertSame(0.0, (float) DB::table('warehouse_stocks')->where('warehouse_id', 3)->where('product_variant_id', 3)->value('quantity'));
    }

    public function test_branch_isolation_blocks_cross_branch_and_dc_access_across_all_actions(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        $draftB1 = $this->adjustmentService->create([
            'warehouse_id' => 1, // Cabang 1
            'adjustment_date' => '2026-06-01',
            'reason' => 'found',
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 5, 'unit_cost' => 10000]],
        ]);
        $draftB2 = $this->adjustmentService->create([
            'warehouse_id' => 2, // Cabang 2
            'adjustment_date' => '2026-06-01',
            'reason' => 'found',
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 8, 'unit_cost' => 10000]],
        ]);
        $draftDc = $this->adjustmentService->create([
            'warehouse_id' => 3, // DC
            'adjustment_date' => '2026-06-01',
            'reason' => 'found',
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 12, 'unit_cost' => 10000]],
        ]);

        // Login sebagai Staf Cabang 1 saja (user_id = 2, is_all_branches = false)
        $branch1User = $this->makeFakeUser(2, 1, false, [], [
            'inventory.adjustment.view',
            'inventory.adjustment.create',
            'inventory.adjustment.approve',
        ]);
        $this->actingAsMerchantUser($branch1User);

        // Index hanya menampilkan draft Cabang 1
        $paginator = $this->adjustmentService->getPaginated(Request::create('/api/stock-adjustments', 'GET'));
        $this->assertSame([$draftB1['id']], collect($paginator->items())->pluck('id')->all());

        // Summary juga hanya menghitung Cabang 1
        $summary = $this->adjustmentService->getSummary(Request::create('/api/stock-adjustments/summary', 'GET'));
        $this->assertSame(1, $summary['total_documents']);

        // Show, Post, Delete, Create, ProductOptions pada Cabang 2 & DC WAJIB 403
        foreach ([$draftB2['id'], $draftDc['id']] as $forbiddenId) {
            $this->assertThrowsHttp403(fn () => $this->adjustmentService->findForCurrentMerchant($forbiddenId));
            $this->assertThrowsHttp403(fn () => $this->adjustmentService->post($forbiddenId));
            $this->assertThrowsHttp403(fn () => $this->adjustmentService->delete($forbiddenId));
        }

        $this->assertThrowsHttp403(fn () => $this->adjustmentService->create([
            'warehouse_id' => 2,
            'adjustment_date' => '2026-06-01',
            'reason' => 'found',
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 2]],
        ]));

        $this->assertThrowsHttp403(fn () => $this->adjustmentService->searchProductOptions(3, 'found', ''));
    }

    public function test_reason_direction_validation_and_opening_stock_permission_guard(): void
    {
        // 1. Validasi arah: damaged wajib negatif, found wajib positif
        $reqDamaged = new StoreStockAdjustmentRequest;
        $reqDamaged->merge([
            'warehouse_id' => 1,
            'adjustment_date' => '2026-06-01',
            'reason' => 'damaged',
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 5]],
        ]);
        $validatorDamaged = Validator::make($reqDamaged->all(), $reqDamaged->rules());
        $reqDamaged->withValidator($validatorDamaged);
        $this->assertTrue($validatorDamaged->fails());
        $this->assertArrayHasKey('items.0.unit_quantity', $validatorDamaged->errors()->toArray());

        $reqFound = new StoreStockAdjustmentRequest;
        $reqFound->merge([
            'warehouse_id' => 1,
            'adjustment_date' => '2026-06-01',
            'reason' => 'found',
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => -3]],
        ]);
        $validatorFound = Validator::make($reqFound->all(), $reqFound->rules());
        $reqFound->withValidator($validatorFound);
        $this->assertTrue($validatorFound->fails());
        $this->assertArrayHasKey('items.0.unit_quantity', $validatorFound->errors()->toArray());

        // 2. Staf tanpa inventory.report TIDAK boleh membuat opening_stock (403)
        $staff = $this->makeFakeUser(2, 1, false, [], ['inventory.adjustment.create']);
        $this->actingAsMerchantUser($staff);

        $this->assertThrowsHttp403(fn () => $this->adjustmentService->create([
            'warehouse_id' => 1,
            'adjustment_date' => '2026-06-01',
            'reason' => 'opening_stock',
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 10, 'unit_cost' => 10000]],
        ]));

        // Tetapi staf boleh membuat penyesuaian fisik biasa (found)
        $okDraft = $this->adjustmentService->create([
            'warehouse_id' => 1,
            'adjustment_date' => '2026-06-01',
            'reason' => 'found',
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 3, 'unit_cost' => 99999]],
        ]);
        // unit_cost yang disuntikkan staf harus diabaikan (null)!
        $this->assertNull(DB::table('stock_adjustment_items')->where('stock_adjustment_id', $okDraft['id'])->value('unit_cost'));
    }

    public function test_stock_opname_recalculates_delta_against_actual_stock_on_post_and_supports_snapshot(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        // Stok awal di WH-1: Variant 1 = 20 pcs
        DB::transaction(function () {
            $this->stockService->recordMutation(1, 1, 20, 'opening_stock', 10000);
        });

        // Endpoint warehouse-snapshot memuat item berstok di WH-1
        $snapshot = $this->adjustmentService->getWarehouseSnapshot(
            Request::create('/api/stock-adjustments/warehouse-snapshot', 'GET', ['warehouse_id' => 1])
        );
        $this->assertCount(1, $snapshot);
        $this->assertSame(20.0, (float) $snapshot[0]['stock_quantity']);

        // Buat Draft Stock Opname: hasil hitung fisik = 15 pcs (selisih awal = -5)
        $draft = $this->adjustmentService->create([
            'warehouse_id' => 1,
            'adjustment_date' => now('Asia/Jakarta')->toDateString(),
            'reason' => 'stock_opname',
            'adjustment_mode' => 'opname',
            'notes' => 'Opname rak etalase',
            'items' => [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'counted_quantity' => 15,
            ]],
        ]);

        $draftItem = DB::table('stock_adjustment_items')->where('stock_adjustment_id', $draft['id'])->first();
        $this->assertSame(20.0, (float) $draftItem->system_quantity);
        $this->assertSame(15.0, (float) $draftItem->counted_quantity);
        $this->assertSame(-5.0, (float) $draftItem->base_quantity);

        // Sebelum opname diposting, terjadi penjualan POS -3 pcs (stok aktual turun ke 17!)
        DB::transaction(function () {
            $this->stockService->recordMutation(1, 1, -3, 'sales_out');
        });
        $this->assertSame(17.0, (float) DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->value('quantity'));

        // Posting Opname (Opsi A): delta dihitung ulang terhadap stok aktual 17 -> delta = 15 - 17 = -2, saldo akhir HARUS persis 15!
        $posted = $this->adjustmentService->post($draft['id']);
        $this->assertSame('posted', $posted['status']);
        $this->assertSame(15.0, (float) DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->value('quantity'));

        $postedItem = DB::table('stock_adjustment_items')->where('stock_adjustment_id', $draft['id'])->first();
        $this->assertSame(17.0, (float) $postedItem->system_quantity);
        $this->assertSame(-2.0, (float) $postedItem->base_quantity);
    }

    public function test_batch_integration_on_post_and_dec08_moving_average_and_batch_reversal_on_void(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $expOld = Carbon::today()->addDays(30)->toDateString();
        $expNew = Carbon::today()->addDays(180)->toDateString();

        // Stok awal: 10 pcs @ Rp10.000 dengan batch LOT-OLD
        DB::transaction(function () use ($expOld) {
            $m = $this->stockService->recordMutation(1, 1, 10, 'purchase_receipt', 10000);
            $this->batchService->addBatch(1, 1, 'LOT-OLD', $expOld, 10, 10000, stockMutationId: (int) $m->id);
        });

        // 1. Penyesuaian MASUK 10 pcs @ Rp20.000 dengan batch LOT-ADJ-NEW -> saldo 20, avg = Rp15.000
        $adjIn = $this->adjustmentService->create([
            'warehouse_id' => 1,
            'adjustment_date' => now('Asia/Jakarta')->toDateString(),
            'reason' => 'found',
            'items' => [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => 10,
                'unit_cost' => 20000,
                'batch_number' => 'LOT-ADJ-NEW',
                'expiry_date' => $expNew,
            ]],
        ]);
        $this->adjustmentService->post($adjIn['id']);

        $ws = DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->first();
        $this->assertSame(20.0, (float) $ws->quantity);
        $this->assertSame(15000.0, (float) $ws->avg_cost);
        $this->assertSame(10.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-ADJ-NEW')->value('qty_remaining'));

        // Void penyesuaian MASUK -> DEC-08 avg_cost HARUS kembali tepat ke Rp10.000 AND LOT-ADJ-NEW (bukan LOT-OLD!) berkurang ke 0!
        $this->adjustmentService->void($adjIn['id'], 'Salah hitung barang ditemukan');

        $wsAfterVoidIn = DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->first();
        $this->assertSame(10.0, (float) $wsAfterVoidIn->quantity);
        $this->assertSame(10000.0, (float) $wsAfterVoidIn->avg_cost);
        $this->assertSame(10.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-OLD')->value('qty_remaining'));
        $this->assertSame(0.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-ADJ-NEW')->value('qty_remaining'));

        // 2. Penyesuaian KELUAR -4 pcs (damaged) -> memotong LOT-OLD via FEFO jadi 6 pcs
        $adjOut = $this->adjustmentService->create([
            'warehouse_id' => 1,
            'adjustment_date' => now('Asia/Jakarta')->toDateString(),
            'reason' => 'damaged',
            'items' => [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => -4,
            ]],
        ]);
        $this->adjustmentService->post($adjOut['id']);
        $this->assertSame(6.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-OLD')->value('qty_remaining'));

        // Void penyesuaian KELUAR -> LOT-OLD HARUS pulih kembali ke 10 pcs!
        $this->adjustmentService->void($adjOut['id'], 'Barang ternyata masih layak');
        $this->assertSame(10.0, (float) DB::table('stock_batches')->where('batch_number', 'LOT-OLD')->value('qty_remaining'));
    }

    public function test_today_adjustment_uses_current_timestamp_for_stock_card_chronology(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));

        // Simulasi waktu 10:00 WIB (03:00 UTC) -> Penjualan / masuk awal
        Carbon::setTestNow('2026-06-15 03:00:00');
        DB::transaction(function () {
            $this->stockService->recordMutation(1, 1, 10, 'purchase_receipt', 10000);
        });

        // Simulasi waktu 14:30 WIB (07:30 UTC) -> Adjustment tanggal hari ini diposting
        Carbon::setTestNow('2026-06-15 07:30:00');
        $draft = $this->adjustmentService->create([
            'warehouse_id' => 1,
            'adjustment_date' => '2026-06-15',
            'reason' => 'damaged',
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => -2]],
        ]);
        $this->adjustmentService->post($draft['id']);

        $mutations = DB::table('stock_mutations')->orderBy('mutated_at')->orderBy('id')->get();
        $this->assertCount(2, $mutations);
        // Purchase receipt di 03:00 UTC harus tampil SEBELUM adjustment di 07:30 UTC (bukan terbalik ke 00:00 UTC!)
        $this->assertSame('purchase_receipt', $mutations[0]->mutation_type);
        $this->assertSame('stock_adjustment', $mutations[1]->mutation_type);
        $this->assertSame('2026-06-15 07:30:00', Carbon::parse($mutations[1]->mutated_at)->format('Y-m-d H:i:s'));
    }

    public function test_cost_masking_and_export_csv_and_edit_zero_n_plus_one_hydration(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $draft = $this->adjustmentService->create([
            'warehouse_id' => 1,
            'adjustment_date' => '2026-06-15',
            'reason' => 'found',
            'notes' => '=CMD("calc") catatan',
            'items' => [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 5, 'unit_cost' => 12500]],
        ]);

        // 1. Staf tanpa inventory.report -> cost masked (null) & CSV tidak memuat kolom nilai, namun show() tetap menyertakan units[] untuk edit 0 N+1
        $staff = $this->makeFakeUser(2, 1, false, [], ['inventory.adjustment.view']);
        $this->actingAsMerchantUser($staff);

        $detail = (new StockAdjustmentResource($this->adjustmentService->findForCurrentMerchant($draft['id'])))
            ->toArray(Request::create('/api/stock-adjustments/'.$draft['id'], 'GET'));
        $this->assertFalse($detail['can_view_cost']);
        $this->assertNull($detail['total_value_impact']);
        $this->assertNull($detail['items'][0]['unit_cost']);
        $this->assertNotEmpty($detail['items'][0]['units']);
        $this->assertSame(0.0, $detail['items'][0]['current_stock_quantity']);
        $this->assertSame('Owner Budi', $detail['created_by_name']);

        $staffCsv = $this->captureStreamedCsv($this->adjustmentService->streamExportCsv(Request::create('/api/stock-adjustments/export', 'GET')));
        $this->assertStringNotContainsString('Dampak Nilai', $staffCsv);
        $this->assertStringContainsString("'=CMD", $staffCsv);

        // 2. Owner melihat nilai & kolom Dampak Nilai pada CSV
        $this->actingAsMerchantUser($this->makeFakeUser(1, 1, true, ['owner']));
        $ownerCsv = $this->captureStreamedCsv($this->adjustmentService->streamExportCsv(Request::create('/api/stock-adjustments/export', 'GET')));
        $this->assertStringContainsString('Dampak Nilai (IDR)', $ownerCsv);
        $this->assertStringContainsString('62500.00', $ownerCsv);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function assertThrowsHttp403(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Seharusnya melempar HTTP 403 Forbidden.');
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

    private function seedBaselineData(): void
    {
        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner Budi', 'is_all_branches' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Staf Ani', 'is_all_branches' => false],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Pusat', 'code' => 'CB-01', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang Barat', 'code' => 'CB-02', 'is_active' => true],
        ]);

        DB::table('user_branches')->insert([
            ['merchant_id' => 1, 'user_id' => 2, 'branch_id' => 1],
        ]);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Etalase Pusat', 'code' => 'WH-01', 'type' => 'pos', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Etalase Barat', 'code' => 'WH-02', 'type' => 'pos', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Gudang Pusat DC', 'code' => 'DC-01', 'type' => 'storage', 'is_active' => true],
        ]);

        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 2, 'is_primary' => true, 'is_active' => true],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Pieces', 'code' => 'PCS', 'is_active' => true],
        ]);

        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi Kemasan', 'type' => 'product', 'track_stock' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Biji Kopi Mentah', 'type' => 'raw_material', 'track_stock' => true, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Sirup Gula Aren', 'type' => 'semi_finished', 'track_stock' => true, 'is_active' => true],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => '250g', 'sku' => 'SKU-001', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'name' => '1kg', 'sku' => 'RAW-001', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'product_id' => 3, 'name' => '1L', 'sku' => 'SEMI-001', 'is_active' => true],
        ]);

        DB::table('product_variant_units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 10000, 'barcode' => '8990000000001', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_variant_id' => 2, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 40000, 'barcode' => '8990000000002', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'product_variant_id' => 3, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 18000, 'barcode' => '8990000000003', 'is_active' => true],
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
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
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
            $table->decimal('conversion_value', 18, 6)->default(1);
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
            $table->decimal('conversion_value', 18, 6);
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

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number', 50);
            $table->unsignedBigInteger('warehouse_id');
            $table->date('adjustment_date');
            $table->string('reason', 30);
            $table->string('adjustment_mode', 20)->default('delta');
            $table->string('status', 20)->default('draft');
            $table->text('notes')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['merchant_id', 'document_number']);
        });

        Schema::create('stock_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('stock_adjustment_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('system_quantity', 18, 4)->nullable();
            $table->decimal('counted_quantity', 18, 4)->nullable();
            $table->decimal('unit_quantity', 18, 4);
            $table->decimal('conversion_rate', 18, 6)->default(1);
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('unit_cost', 18, 4)->nullable();
            $table->string('batch_number', 80)->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });
    }
}
