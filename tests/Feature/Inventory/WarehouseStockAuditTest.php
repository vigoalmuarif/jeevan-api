<?php

namespace Tests\Feature\Inventory;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Http\Requests\UpsertWarehouseStockThresholdRequest;
use Modules\Inventory\Http\Requests\WarehouseStockIndexRequest;
use Modules\Inventory\Services\StockService;
use Modules\Inventory\Services\WarehouseStockService;
use Modules\Inventory\Transformers\WarehouseStockListResource;
use Modules\Merchant\Models\Merchant;
use Modules\User\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WarehouseStockAuditTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private WarehouseStockService $service;

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();
        auth('merchant')->logout();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();

        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Merchant A', 'status' => 'active', 'metadata' => json_encode([]), 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Merchant B', 'status' => 'active', 'metadata' => json_encode([]), 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
        MerchantContext::set($this->merchantA);

        $this->seedBaselineData();
        $this->service = app(WarehouseStockService::class);
    }

    protected function tearDown(): void
    {
        StockService::resetSchemaCache();
        auth('merchant')->logout();
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_inventory_routes_enforce_module_entitlement_and_remove_legacy_scaffold(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes());

        $stockRoute = $routes->first(fn ($r) => $r->uri() === 'api/warehouse-stocks' && in_array('GET', $r->methods(), true));
        $this->assertNotNull($stockRoute, 'Route GET api/warehouse-stocks harus terdaftar.');
        $this->assertContains('module:inventory', $stockRoute->gatherMiddleware());

        $legacyRoute = $routes->first(fn ($r) => str_contains($r->uri(), 'v1/inventories'));
        $this->assertNull($legacyRoute, 'Route scaffolding legacy api/v1/inventories harus sudah dihapus.');
    }

    public function test_independent_warehouse_is_visible_and_shared_warehouse_has_no_duplicates(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));

        $paginator = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', ['per_page' => 50]));
        $rows = collect($paginator->items());

        // Ada 3 baris stok aktif untuk Merchant A: WH-1 (shared 2 cabang), WH-2 (DC independen), WH-3 (cabang 2)
        $this->assertSame(3, $paginator->total());
        $this->assertCount(3, $rows);
        $this->assertCount(3, $rows->pluck('id')->unique());

        // Shared warehouse (WH-1) muncul tepat 1 kali dengan kedua cabang pada branches[]
        $shared = $rows->firstWhere('warehouse_id', 1);
        $this->assertNotNull($shared);
        $this->assertCount(2, $shared->branches);
        $this->assertSame([1, 2], collect($shared->branches)->pluck('id')->all());

        // Independent DC (WH-2) tetap muncul dengan branch_id = null
        $dc = $rows->firstWhere('warehouse_id', 2);
        $this->assertNotNull($dc);
        $this->assertNull($dc->branch_id);
        $this->assertNull($dc->branch_name);
        $this->assertSame([], $dc->branches);
        $this->assertSame('distribution_center', $dc->warehouse_type);

        // Filter options tidak menduplikasi WH-1 dan menyertakan WH-2 (DC independen)
        $options = $this->service->getFilterOptions();
        $warehouseIds = collect($options['warehouses'])->pluck('id')->all();
        $this->assertSame(count($warehouseIds), count(array_unique($warehouseIds)));
        $this->assertContains(1, $warehouseIds);
        $this->assertContains(2, $warehouseIds);
        $this->assertContains(3, $warehouseIds);

        $optShared = collect($options['warehouses'])->firstWhere('id', 1);
        $this->assertSame([1, 2], $optShared['branch_ids']);
        $optDc = collect($options['warehouses'])->firstWhere('id', 2);
        $this->assertNull($optDc['branch_id']);
        $this->assertSame([], $optDc['branch_ids']);
    }

    public function test_resource_returns_product_type_and_masks_cost_for_non_privileged_users(): void
    {
        // 1. User gudang biasa (tanpa owner & tanpa inventory.report)
        $this->actingAsMerchantUser($this->makeFakeUser(id: 2, merchantId: 1, isAllBranches: true, roles: ['staff'], permissions: ['inventory.view']));

        $paginator = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET'));
        $serialized = WarehouseStockListResource::collection($paginator->getCollection())->resolve();

        $bySku = collect($serialized)->keyBy('sku');
        $this->assertSame('product', $bySku['SKU-100']['product_type']);
        $this->assertSame('raw_material', $bySku['SKU-RAW']['product_type']);
        $this->assertSame('semi_finished', $bySku['SKU-SEMI']['product_type']);

        // HPP & nilai persediaan harus dimasking (null)
        $this->assertFalse($bySku['SKU-100']['can_view_cost']);
        $this->assertNull($bySku['SKU-100']['avg_cost']);
        $this->assertNull($bySku['SKU-100']['stock_value']);

        $summary = $this->service->getSummary(Request::create('/api/warehouse-stocks/summary', 'GET'));
        $this->assertFalse($summary['can_view_cost']);
        $this->assertNull($summary['total_stock_value']);

        $detail = $this->service->getDetail(1);
        $this->assertNull($detail['stock']['avg_cost']);
        $this->assertNull($detail['recent_mutations'][0]['unit_cost']);

        // 2. Owner melihat HPP & nilai persediaan penuh
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));
        $ownerPaginator = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET'));
        $ownerSerialized = collect(WarehouseStockListResource::collection($ownerPaginator->getCollection())->resolve())->keyBy('sku');

        $this->assertTrue($ownerSerialized['SKU-100']['can_view_cost']);
        $this->assertSame(10000.0, $ownerSerialized['SKU-100']['avg_cost']);
        $this->assertSame(120000.0, $ownerSerialized['SKU-100']['stock_value']); // 12 * 10.000

        $ownerSummary = $this->service->getSummary(Request::create('/api/warehouse-stocks/summary', 'GET'));
        $this->assertTrue($ownerSummary['can_view_cost']);
        $this->assertGreaterThan(0.0, $ownerSummary['total_stock_value']);
    }

    public function test_branch_isolation_and_cross_merchant_isolation(): void
    {
        // Staff hanya punya akses ke Branch 1 (WH-1 terhubung Branch 1; WH-2 DC independen; WH-3 hanya Branch 2)
        DB::table('user_branches')->insert([
            'user_id' => 5,
            'branch_id' => 1,
            'merchant_id' => 1,
        ]);

        $this->actingAsMerchantUser($this->makeFakeUser(id: 5, merchantId: 1, isAllBranches: false, roles: ['staff'], permissions: ['inventory.view', 'inventory.threshold.update']));

        $paginator = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET'));
        $warehouseIds = collect($paginator->items())->pluck('warehouse_id')->all();
        $this->assertSame([1], $warehouseIds);

        // Tidak boleh mengakses detail stok WH-3 (cabang 2) -> 404
        try {
            $this->service->getDetail(3);
            $this->fail('Seharusnya melempar 404 untuk gudang di luar cabang user.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        // Tidak boleh mengubah threshold WH-3 -> 403
        try {
            $this->service->upsertThreshold([
                'warehouse_id' => 3,
                'product_variant_id' => 3,
                'min_quantity' => 5,
                'max_quantity' => 20,
            ]);
            $this->fail('Seharusnya melempar 403 untuk threshold gudang di luar cabang user.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Cross-merchant: stok milik Merchant B (id=99) tidak boleh terlihat atau diakses Merchant A
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));
        try {
            $this->service->getDetail(99);
            $this->fail('Seharusnya melempar 404 untuk stok milik merchant lain.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        try {
            $this->service->upsertThreshold([
                'warehouse_id' => 99,
                'product_variant_id' => 99,
                'min_quantity' => 5,
                'max_quantity' => 10,
            ]);
            $this->fail('Seharusnya menolak gudang milik merchant lain.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('warehouse_id', $e->errors());
        }
    }

    public function test_multi_bucket_in_transit_on_order_status_and_detail(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));

        $paginator = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['warehouse_id' => 1],
        ]));

        $row = $paginator->items()[0];
        // On hand = 12, Min = 20, Max = 100, Shipped Transfer = 15, Open PO remaining = 30
        $this->assertSame(12.0, (float) $row->quantity);
        $this->assertSame(15.0, (float) $row->in_transit_quantity);
        $this->assertSame(30.0, (float) $row->on_order_quantity);
        $this->assertSame(57.0, (float) $row->projected_quantity);
        $this->assertSame('low_stock', $row->stock_status);

        $detail = $this->service->getDetail(1);
        $this->assertCount(2, $detail['unit_conversions']);
        $this->assertCount(1, $detail['active_batches']);
        $this->assertCount(1, $detail['recent_mutations']);
        $this->assertCount(1, $detail['incoming_transfers']);
        $this->assertCount(1, $detail['open_purchase_orders']);
        $this->assertSame(30.0, $detail['open_purchase_orders'][0]['remaining_base_quantity']);
    }

    public function test_inactive_product_with_nonzero_stock_stays_visible_while_zero_inactive_hidden(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));

        DB::table('products')->insert([
            ['id' => 50, 'merchant_id' => 1, 'name' => 'Nonaktif Berstok', 'type' => 'product', 'track_stock' => true, 'min_stock' => null, 'is_active' => false],
            ['id' => 51, 'merchant_id' => 1, 'name' => 'Nonaktif Kosong', 'type' => 'product', 'track_stock' => true, 'min_stock' => null, 'is_active' => false],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 50, 'merchant_id' => 1, 'product_id' => 50, 'name' => null, 'sku' => 'INACT-5', 'is_active' => false],
            ['id' => 51, 'merchant_id' => 1, 'product_id' => 51, 'name' => null, 'sku' => 'INACT-0', 'is_active' => false],
        ]);
        DB::table('warehouse_stocks')->insert([
            ['id' => 50, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 50, 'quantity' => 5, 'avg_cost' => 1000, 'last_mutated_at' => now()],
            ['id' => 51, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 51, 'quantity' => 0, 'avg_cost' => 1000, 'last_mutated_at' => now()],
        ]);

        $skus = collect($this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', ['per_page' => 50]))->items())
            ->pluck('sku')
            ->all();

        $this->assertContains('INACT-5', $skus);
        $this->assertNotContains('INACT-0', $skus);
    }

    public function test_search_barcode_wildcard_escaping_category_filter_and_sorting(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));

        // Search by barcode
        $byBarcode = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['search' => '8991234567890'],
        ]));
        $this->assertSame(1, $byBarcode->total());
        $this->assertSame('SKU-100', $byBarcode->items()[0]->sku);

        // Wildcard escaping: cari "100%" hanya cocok produk dengan literal "100%", bukan produk lain
        $byPercent = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['search' => '100%'],
        ]));
        $this->assertSame(1, $byPercent->total());
        $this->assertSame('SKU-100', $byPercent->items()[0]->sku);

        // Filter category_id tanpa duplikasi
        $byCategory = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['category_id' => 1],
        ]));
        $this->assertSame(1, $byCategory->total());
        $this->assertSame('SKU-100', $byCategory->items()[0]->sku);

        // Sort descending by quantity
        $sorted = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'sort' => '-quantity',
        ]));
        $quantities = collect($sorted->items())->pluck('quantity')->map(fn ($q) => (float) $q)->all();
        $this->assertSame([50.0, 12.0, -3.0], $quantities);
    }

    public function test_threshold_upsert_delete_and_form_request_validation(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));

        $threshold = $this->service->upsertThreshold([
            'warehouse_id' => 2,
            'product_variant_id' => 2,
            'min_quantity' => 10,
            'max_quantity' => 40,
        ]);

        $this->assertSame(10.0, (float) $threshold->min_quantity);
        $this->assertSame(40.0, (float) $threshold->max_quantity);

        // Karena quantity WH-2 adalah 50 > max 40, status harus overstock
        $overstock = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['stock_status' => 'overstock'],
        ]));
        $this->assertSame(1, $overstock->total());
        $this->assertSame('SKU-RAW', $overstock->items()[0]->sku);

        $this->service->deleteThreshold((int) $threshold->id);
        $this->assertDatabaseMissing('warehouse_stock_thresholds', ['id' => $threshold->id]);

        // Validasi FormRequest
        $indexValidator = Validator::make(
            ['filter' => ['product_type' => 'invalid_type', 'stock_status' => 'unknown']],
            (new WarehouseStockIndexRequest)->rules()
        );
        $this->assertTrue($indexValidator->fails());
        $this->assertArrayHasKey('filter.product_type', $indexValidator->errors()->toArray());
        $this->assertArrayHasKey('filter.stock_status', $indexValidator->errors()->toArray());

        $thresholdValidator = Validator::make(
            ['warehouse_id' => 1, 'product_variant_id' => 1, 'min_quantity' => 50, 'max_quantity' => 10],
            (new UpsertWarehouseStockThresholdRequest)->rules()
        );
        $this->assertTrue($thresholdValidator->fails());
        $this->assertArrayHasKey('max_quantity', $thresholdValidator->errors()->toArray());
    }

    public function test_export_csv_sanitizes_formula_injection_and_respects_cost_masking(): void
    {
        DB::table('products')->where('id', 1)->update(['name' => '=HYPERLINK("http://evil")']);

        // Staff biasa (tanpa kolom HPP)
        $this->actingAsMerchantUser($this->makeFakeUser(id: 2, merchantId: 1, isAllBranches: true, roles: ['staff'], permissions: ['inventory.view']));
        $response = $this->service->streamExportCsv(Request::create('/api/warehouse-stocks/export', 'GET'));

        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('HPP Rata-rata', $csv);

        // Owner (kolom HPP muncul)
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));
        $ownerResponse = $this->service->streamExportCsv(Request::create('/api/warehouse-stocks/export', 'GET'));
        ob_start();
        $ownerResponse->sendContent();
        $ownerCsv = (string) ob_get_clean();
        $this->assertStringContainsString('HPP Rata-rata', $ownerCsv);
    }

    public function test_zero_n_plus_one_query_count_remains_constant_for_many_rows(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));

        // Tambah 25 varian & stok baru
        for ($i = 100; $i < 125; $i++) {
            DB::table('products')->insert([
                'id' => $i, 'merchant_id' => 1, 'name' => "Produk Bulk {$i}", 'type' => 'product',
                'track_stock' => true, 'min_stock' => 5, 'is_active' => true,
            ]);
            DB::table('product_variants')->insert([
                'id' => $i, 'merchant_id' => 1, 'product_id' => $i, 'name' => 'Std', 'sku' => "BLK-{$i}", 'is_active' => true,
            ]);
            DB::table('product_variant_units')->insert([
                'merchant_id' => 1, 'product_variant_id' => $i, 'unit_id' => 1,
                'conversion_value' => 1, 'is_base' => true, 'barcode' => null, 'cost' => 1000, 'is_active' => true,
            ]);
            DB::table('warehouse_stocks')->insert([
                'id' => $i, 'merchant_id' => 1, 'warehouse_id' => ($i % 2 === 0 ? 1 : 2),
                'product_variant_id' => $i, 'quantity' => 20, 'avg_cost' => 1500, 'last_mutated_at' => now(),
            ]);
        }

        // Warm-up SQLite schema check agar query log fokus pada query data utama
        DB::flushQueryLog();
        DB::enableQueryLog();

        $paginator = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', ['per_page' => 25]));
        $queries = collect(DB::getQueryLog())
            ->reject(fn ($q) => str_contains(strtolower($q['query']), 'sqlite_master') || str_contains(strtolower($q['query']), 'pragma'))
            ->values();

        DB::disableQueryLog();

        $this->assertCount(25, $paginator->items());
        // Maksimal 5 query data: count + select + batch branches + batch in-transit + batch on-order
        $this->assertLessThanOrEqual(6, $queries->count(), 'Terdeteksi N+1 query! Total query data: '.$queries->count());
    }

    public function test_warehouse_role_classification_and_filter(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));

        // Tambah Gudang Belakang (WH-4, is_primary = false pada Branch 1)
        DB::table('warehouses')->insert([
            ['id' => 4, 'merchant_id' => 1, 'name' => 'Gudang Belakang Pusat', 'code' => 'WH-BR1', 'type' => 'storage', 'is_active' => true],
        ]);
        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 4, 'is_primary' => false, 'is_active' => true],
        ]);
        DB::table('warehouse_stocks')->insert([
            ['id' => 4, 'merchant_id' => 1, 'warehouse_id' => 4, 'product_variant_id' => 1, 'quantity' => 30, 'avg_cost' => 10000, 'last_mutated_at' => now()],
        ]);

        $posOnly = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['warehouse_role' => 'pos_primary'],
        ]));
        $this->assertSame([1, 3], collect($posOnly->items())->pluck('warehouse_id')->sort()->values()->all());
        $this->assertSame('pos_primary', $posOnly->items()[0]->warehouse_role);

        $backroomOnly = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['warehouse_role' => 'backroom'],
        ]));
        $this->assertSame([4], collect($backroomOnly->items())->pluck('warehouse_id')->all());
        $this->assertSame('backroom', $backroomOnly->items()[0]->warehouse_role);

        $dcOnly = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['warehouse_role' => 'distribution_center'],
        ]));
        $this->assertSame([2], collect($dcOnly->items())->pluck('warehouse_id')->all());
        $this->assertSame('distribution_center', $dcOnly->items()[0]->warehouse_role);
    }

    public function test_consolidated_view_aggregates_etalase_backroom_and_dc_without_n_plus_one(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));

        // Tambahkan varian 1 di Gudang Belakang (WH-4 = 30) dan Gudang Pusat DC (WH-2 = 100)
        DB::table('warehouses')->insert([
            ['id' => 4, 'merchant_id' => 1, 'name' => 'Gudang Belakang Pusat', 'code' => 'WH-BR1', 'type' => 'storage', 'is_active' => true],
        ]);
        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 4, 'is_primary' => false, 'is_active' => true],
        ]);
        DB::table('warehouse_stocks')->insert([
            ['id' => 4, 'merchant_id' => 1, 'warehouse_id' => 4, 'product_variant_id' => 1, 'quantity' => 30, 'avg_cost' => 10000, 'last_mutated_at' => now()],
            ['id' => 5, 'merchant_id' => 1, 'warehouse_id' => 2, 'product_variant_id' => 1, 'quantity' => 100, 'avg_cost' => 10000, 'last_mutated_at' => now()],
        ]);

        $res = $this->service->getConsolidated(Request::create('/api/warehouse-stocks/consolidated', 'GET', [
            'filter' => ['product_id' => 1],
        ]));

        $this->assertSame(1, $res['meta']['total']);
        $item = $res['data'][0];
        $this->assertSame(12.0, $item['pos_primary_quantity']);
        $this->assertSame(30.0, $item['backroom_quantity']);
        $this->assertSame(100.0, $item['dc_quantity']);
        $this->assertSame(142.0, $item['total_quantity']);
        $this->assertSame(['pos_primary', 'backroom', 'distribution_center'], collect($item['warehouses'])->pluck('warehouse_role')->all());
        $this->assertSame(1420000.0, $item['total_stock_value']);

        // User non-privileged tidak menerima total_stock_value
        $this->actingAsMerchantUser($this->makeFakeUser(id: 2, merchantId: 1, isAllBranches: true, roles: ['staff'], permissions: ['inventory.view']));
        $staffRes = $this->service->getConsolidated(Request::create('/api/warehouse-stocks/consolidated', 'GET', [
            'filter' => ['product_id' => 1],
        ]));
        $this->assertNull($staffRes['data'][0]['total_stock_value']);
    }

    public function test_quick_restock_moves_stock_within_same_branch_and_rejects_cross_branch(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));

        // Gudang Belakang WH-4 berbagi Branch 1 dengan Etalase WH-1
        DB::table('warehouses')->insert([
            ['id' => 4, 'merchant_id' => 1, 'name' => 'Gudang Belakang Pusat', 'code' => 'WH-BR1', 'type' => 'storage', 'is_active' => true],
        ]);
        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 4, 'is_primary' => false, 'is_active' => true],
        ]);
        DB::table('warehouse_stocks')->insert([
            ['id' => 4, 'merchant_id' => 1, 'warehouse_id' => 4, 'product_variant_id' => 1, 'quantity' => 50, 'avg_cost' => 12000, 'last_mutated_at' => now()],
        ]);

        // Pindahkan 2 Dus (= 24 PCS) dari Gudang Belakang (WH-4) ke Etalase (WH-1)
        $result = $this->service->quickRestock([
            'from_warehouse_id' => 4,
            'to_warehouse_id' => 1,
            'product_variant_id' => 1,
            'unit_id' => 2, // Dus (12 PCS)
            'unit_quantity' => 2,
            'notes' => 'Isi ulang etalase pagi',
        ]);

        $this->assertSame('received', $result['status']);
        $this->assertSame(24.0, $result['base_quantity']);
        $this->assertStringStartsWith('TRF-', $result['document_number']);

        // Saldo Gudang Belakang: 50 - 24 = 26; Saldo Etalase: 12 + 24 = 36
        $this->assertSame(26.0, (float) DB::table('warehouse_stocks')->where('warehouse_id', 4)->where('product_variant_id', 1)->value('quantity'));
        $this->assertSame(36.0, (float) DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->value('quantity'));

        // Mutasi keluar & masuk tercatat dengan dokumen referensi sama dan HPP terbawa (12.000)
        $mutations = DB::table('stock_mutations')->where('reference_number', $result['document_number'])->get();
        $this->assertCount(2, $mutations);
        $this->assertSame(12000.0, (float) $mutations->firstWhere('mutation_type', 'transfer_in')->unit_cost);

        // Ditolak (422) jika dari Gudang Pusat DC (WH-2, independen) ke Etalase (WH-1) — beda cabang / DC
        try {
            $this->service->quickRestock([
                'from_warehouse_id' => 2,
                'to_warehouse_id' => 1,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => 5,
            ]);
            $this->fail('Seharusnya menolak quick restock dari DC independen ke gudang cabang.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('to_warehouse_id', $e->errors());
        }

        // Ditolak (403) jika staf hanya punya transfer.create tanpa ship & receive
        $this->actingAsMerchantUser($this->makeFakeUser(id: 2, merchantId: 1, isAllBranches: true, roles: ['staff'], permissions: ['inventory.transfer.create']));
        try {
            $this->service->quickRestock([
                'from_warehouse_id' => 4,
                'to_warehouse_id' => 1,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => 1,
            ]);
            $this->fail('Seharusnya menolak staf tanpa izin transfer lengkap.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_include_unstocked_shows_assigned_branch_catalog_without_inserting_dummy_rows(): void
    {
        $this->actingAsMerchantUser($this->makeFakeUser(id: 1, merchantId: 1, isAllBranches: true, roles: ['owner']));

        // Produk baru di-assign ke Branch 1 (branch_active_products), BELUM punya baris di warehouse_stocks
        DB::table('products')->insert([
            'id' => 200, 'merchant_id' => 1, 'name' => 'Matcha Powder Baru', 'type' => 'product',
            'track_stock' => true, 'min_stock' => null, 'is_active' => true,
        ]);
        DB::table('product_variants')->insert([
            'id' => 200, 'merchant_id' => 1, 'product_id' => 200, 'name' => '100g', 'sku' => 'SKU-NEW-0', 'is_active' => true,
        ]);
        DB::table('product_variant_units')->insert([
            'merchant_id' => 1, 'product_variant_id' => 200, 'unit_id' => 1,
            'conversion_value' => 1, 'is_base' => true, 'barcode' => null, 'cost' => 25000, 'is_active' => true,
        ]);
        DB::table('branch_active_products')->insert([
            'merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 200,
        ]);

        // 1. Default (include_unstocked = false): belum muncul
        $defaultSkus = collect($this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['branch_id' => 1],
        ]))->items())->pluck('sku')->all();
        $this->assertNotContains('SKU-NEW-0', $defaultSkus);

        // 2. Dengan include_unstocked = true: muncul sebagai baris virtual pada Etalase Branch 1 (WH-1)
        $withUnstocked = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'include_unstocked' => 1,
            'filter' => ['branch_id' => 1],
        ]));
        $serialized = collect(WarehouseStockListResource::collection($withUnstocked->getCollection())->resolve())->keyBy('sku');
        $this->assertTrue($serialized->has('SKU-NEW-0'));
        $newRow = $serialized['SKU-NEW-0'];
        $this->assertNull($newRow['id']);
        $this->assertTrue($newRow['is_unstocked']);
        $this->assertSame('virtual-1-200', $newRow['row_key']);
        $this->assertSame('unstocked', $newRow['stock_status']);
        $this->assertSame(0.0, $newRow['quantity']);

        // 3. Filter stock_status = unstocked hanya menampilkan SKU-NEW-0
        $onlyUnstocked = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['branch_id' => 1, 'stock_status' => 'unstocked'],
        ]));
        $this->assertSame(1, $onlyUnstocked->total());
        $this->assertSame('SKU-NEW-0', $onlyUnstocked->items()[0]->sku);

        // 4. Pastikan TIDAK ada baris dummy tersisip di tabel warehouse_stocks
        $this->assertDatabaseMissing('warehouse_stocks', ['product_variant_id' => 200]);

        // 5. Bisa langsung mengatur Min/Max threshold sebelum mutasi pertama
        $this->service->upsertThreshold([
            'warehouse_id' => 1,
            'product_variant_id' => 200,
            'min_quantity' => 5,
            'max_quantity' => 30,
        ]);
        $afterThreshold = $this->service->getPaginated(Request::create('/api/warehouse-stocks', 'GET', [
            'filter' => ['branch_id' => 1, 'stock_status' => 'unstocked'],
        ]));
        $this->assertSame(5.0, (float) $afterThreshold->items()[0]->min_quantity);
        $this->assertSame(30.0, (float) $afterThreshold->items()[0]->max_quantity);
    }

    private function actingAsMerchantUser(User $user): void
    {
        auth('merchant')->setUser($user);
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
        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Pusat', 'code' => 'CBG-01', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang Barat', 'code' => 'CBG-02', 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'name' => 'Cabang B', 'code' => 'CBG-B', 'is_active' => true],
        ]);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Gudang Bersama', 'code' => 'WH-SHR', 'type' => 'storage', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Gudang Pusat DC', 'code' => 'WH-DC', 'type' => 'distribution_center', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Gudang Barat', 'code' => 'WH-BRT', 'type' => 'storage', 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'name' => 'Gudang Merchant B', 'code' => 'WH-B', 'type' => 'storage', 'is_active' => true],
        ]);

        // WH-1 dishare oleh Branch 1 dan Branch 2; WH-2 independen tanpa branch; WH-3 milik Branch 2
        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 1, 'is_primary' => false, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 3, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 2, 'branch_id' => 99, 'warehouse_id' => 99, 'is_primary' => true, 'is_active' => true],
        ]);

        DB::table('categories')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Minuman', 'code' => 'MIN', 'is_active' => true],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Pieces', 'code' => 'PCS', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Dus', 'code' => 'DUS', 'is_active' => true],
        ]);

        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi Arabika 100% Asli', 'type' => 'product', 'track_stock' => true, 'min_stock' => 5, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Gula Aren Curah', 'type' => 'raw_material', 'track_stock' => true, 'min_stock' => null, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Sirup Base Karamel', 'type' => 'semi_finished', 'track_stock' => true, 'min_stock' => null, 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'name' => 'Produk Merchant B', 'type' => 'product', 'track_stock' => true, 'min_stock' => null, 'is_active' => true],
        ]);

        DB::table('product_categories')->insert([
            ['product_id' => 1, 'category_id' => 1, 'is_primary' => true],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => '250g', 'sku' => 'SKU-100', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'name' => '1kg', 'sku' => 'SKU-RAW', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'product_id' => 3, 'name' => '1L', 'sku' => 'SKU-SEMI', 'is_active' => true],
            ['id' => 99, 'merchant_id' => 2, 'product_id' => 99, 'name' => 'Std', 'sku' => 'SKU-B', 'is_active' => true],
        ]);

        DB::table('product_variant_units')->insert([
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'barcode' => '8991234567890', 'cost' => 10000, 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 2, 'conversion_value' => 12, 'is_base' => false, 'barcode' => '8991234567899', 'cost' => 115000, 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 2, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'barcode' => null, 'cost' => 15000, 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 3, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'barcode' => null, 'cost' => 20000, 'is_active' => true],
            ['merchant_id' => 2, 'product_variant_id' => 99, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'barcode' => null, 'cost' => 99000, 'is_active' => true],
        ]);

        DB::table('warehouse_stocks')->insert([
            ['id' => 1, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 1, 'quantity' => 12, 'avg_cost' => 10000, 'last_mutated_at' => now()->subHour()],
            ['id' => 2, 'merchant_id' => 1, 'warehouse_id' => 2, 'product_variant_id' => 2, 'quantity' => 50, 'avg_cost' => 15000, 'last_mutated_at' => now()->subMinutes(30)],
            ['id' => 3, 'merchant_id' => 1, 'warehouse_id' => 3, 'product_variant_id' => 3, 'quantity' => -3, 'avg_cost' => 20000, 'last_mutated_at' => now()],
            ['id' => 99, 'merchant_id' => 2, 'warehouse_id' => 99, 'product_variant_id' => 99, 'quantity' => 100, 'avg_cost' => 99000, 'last_mutated_at' => now()],
        ]);

        DB::table('warehouse_stock_thresholds')->insert([
            ['id' => 1, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 1, 'min_quantity' => 20, 'max_quantity' => 100, 'is_active' => true],
        ]);

        // In-transit transfer ke WH-1 (status = shipped)
        DB::table('stock_transfers')->insert([
            ['id' => 1, 'merchant_id' => 1, 'document_number' => 'TRF-001', 'from_warehouse_id' => 2, 'to_warehouse_id' => 1, 'transfer_date' => now()->toDateString(), 'status' => 'shipped'],
        ]);
        DB::table('stock_transfer_items')->insert([
            ['id' => 1, 'merchant_id' => 1, 'stock_transfer_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => 15, 'conversion_rate' => 1, 'base_quantity' => 15],
        ]);

        // Open PO ke WH-1 (status = partially_received, sisa = 40 - 10 = 30)
        DB::table('suppliers')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'PT Kopi Nusantara'],
        ]);
        DB::table('purchase_orders')->insert([
            ['id' => 1, 'merchant_id' => 1, 'document_number' => 'PO-001', 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => now()->toDateString(), 'expected_date' => now()->addDays(3)->toDateString(), 'status' => 'partially_received'],
        ]);
        DB::table('purchase_order_items')->insert([
            ['id' => 1, 'merchant_id' => 1, 'purchase_order_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'base_quantity' => 40, 'received_base_quantity' => 10],
        ]);

        DB::table('stock_batches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 1, 'batch_number' => 'BCH-01', 'expiry_date' => now()->addMonths(6)->toDateString(), 'qty_received' => 12, 'qty_remaining' => 12, 'unit_cost' => 10000],
        ]);

        DB::table('stock_mutations')->insert([
            ['id' => 1, 'merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 1, 'mutation_type' => 'purchase_receipt', 'quantity' => 12, 'quantity_before' => 0, 'quantity_after' => 12, 'unit_cost' => 10000, 'total_cost' => 120000, 'avg_cost_after' => 10000, 'reference_type' => 'goods_receipt', 'reference_number' => 'GR-001', 'notes' => 'Masuk awal', 'mutated_at' => now()->subHour()],
        ]);
    }

    public function test_active_recipe_variant_without_physical_stock_is_excluded_from_warehouse_stocks(): void
    {
        // Buat produk menu ber-resep (track_stock = true, belum punya stok fisik di warehouse_stocks)
        DB::table('products')->insert([
            'id' => 90,
            'merchant_id' => 1,
            'name' => 'Minuman Teh',
            'type' => 'product',
            'track_stock' => true,
            'min_stock' => 0,
            'is_active' => true,
        ]);
        DB::table('product_variants')->insert([
            'id' => 900,
            'merchant_id' => 1,
            'product_id' => 90,
            'name' => 'Regular',
            'sku' => 'TEH-REG',
            'is_active' => true,
        ]);
        DB::table('product_variant_units')->insert([
            'id' => 9000,
            'merchant_id' => 1,
            'product_variant_id' => 900,
            'unit_id' => 1,
            'is_base' => true,
        ]);
        DB::table('branch_active_products')->insert([
            'id' => 90,
            'merchant_id' => 1,
            'branch_id' => 1,
            'product_variant_id' => 900,
        ]);
        DB::table('product_recipes')->insert([
            'id' => 1,
            'merchant_id' => 1,
            'product_variant_id' => 900,
            'yield_qty' => 1,
            'is_active' => true,
        ]);

        // Saat include_unstocked = 1, Minuman Teh yang punya resep aktif & stok fisik 0 TIDAK tampil di Stok Gudang
        $req = Request::create('/api/inventory/warehouse-stocks', 'GET', [
            'include_unstocked' => 1,
            'filter' => ['warehouse_id' => 1],
        ]);
        $unstockedResult = $this->service->getPaginated($req);
        $variantIds = collect($unstockedResult->items())->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains(900, $variantIds);

        // Jika suatu saat memang ada saldo fisik aktual (!= 0), tetap tampil agar valuasi/rekonsiliasi tidak hilang
        DB::table('warehouse_stocks')->insert([
            'merchant_id' => 1,
            'warehouse_id' => 1,
            'product_variant_id' => 900,
            'quantity' => 5,
            'avg_cost' => 2000,
        ]);

        $stockedReq = Request::create('/api/inventory/warehouse-stocks', 'GET', [
            'filter' => ['warehouse_id' => 1],
        ]);
        $stockedResult = $this->service->getPaginated($stockedReq);
        $stockedVariantIds = collect($stockedResult->items())->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains(900, $stockedVariantIds);
    }

    private function createSchema(): void
    {
        $tables = [
            'product_recipes', 'stock_mutations', 'stock_batches', 'purchase_order_items', 'purchase_orders', 'suppliers',
            'stock_transfer_items', 'stock_transfers', 'warehouse_stock_thresholds', 'warehouse_stocks',
            'branch_active_products', 'product_variant_units', 'product_variants', 'product_categories', 'products', 'categories',
            'units', 'user_branches', 'branch_warehouses', 'warehouses', 'branches', 'merchants',
        ];
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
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
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type');
            $table->boolean('track_stock')->default(true);
            $table->decimal('min_stock', 15, 4)->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
            $table->boolean('is_primary')->default(false);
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
        });
        Schema::create('warehouse_stock_thresholds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('min_quantity', 18, 4);
            $table->decimal('max_quantity', 18, 4);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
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
            $table->timestamp('shipped_at')->nullable();
            $table->unsignedBigInteger('shipped_by')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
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
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
        });
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->string('status');
            $table->softDeletes();
        });
        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('received_base_quantity', 18, 4)->default(0);
        });
        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('batch_number')->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('qty_received', 18, 4);
            $table->decimal('qty_remaining', 18, 4);
            $table->decimal('unit_cost', 18, 4)->default(0);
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
        Schema::create('product_recipes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('yield_qty', 15, 4)->default(1);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
    }
}
