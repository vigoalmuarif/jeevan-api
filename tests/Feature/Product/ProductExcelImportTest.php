<?php

declare(strict_types=1);

namespace Tests\Feature\Product;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Product\Excel\ProductImportSchema;
use Modules\User\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProductExcelImportTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private User $staffCreateOnlyA;

    private User $staffNoPermA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();
        Cache::flush();
        Storage::fake('local');
        config()->set('queue.default', 'sync');

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    public function test_unauthenticated_and_unauthorized_requests_are_rejected(): void
    {
        $this->getJson('/api/products/imports/template')->assertUnauthorized();
        $this->getJson('/api/products/imports')->assertUnauthorized();
        $this->postJson('/api/products/imports', [])->assertUnauthorized();

        $this->actingAs($this->staffNoPermA, 'merchant')
            ->getJson('/api/products/imports')
            ->assertForbidden();

        $file = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk A', 'product', 'SKU-01', '', 'YA', '', '', 'PCS', '', 1000, 2000],
            ],
        ]);

        $this->actingAs($this->staffNoPermA, 'merchant')
            ->post('/api/products/imports', ['file' => $file], ['Accept' => 'application/json'])
            ->assertForbidden();

        // Staff dengan product.create saja (tanpa product.update) ditolak saat memilih upsert_by_sku
        $fileUpsert = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk B', 'product', 'SKU-02', '', 'YA', '', '', 'PCS', '', 1000, 2000],
            ],
        ]);

        $this->actingAs($this->staffCreateOnlyA, 'merchant')
            ->post('/api/products/imports', [
                'file' => $fileUpsert,
                'mode' => 'upsert_by_sku',
            ], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_download_template_contains_four_sheets_and_only_active_merchant_references(): void
    {
        $response = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/products/imports/template');

        $response->assertOk();

        $filePath = $response->baseResponse->getFile()->getPathname();
        $spreadsheet = IOFactory::load($filePath);

        $this->assertSame([
            ProductImportSchema::SHEET_PRODUCTS,
            ProductImportSchema::SHEET_ADDITIONAL_UNITS,
            ProductImportSchema::SHEET_SPECIAL_PRICES,
            ProductImportSchema::SHEET_OPENING_STOCK,
            ProductImportSchema::SHEET_REFERENCE,
        ], $spreadsheet->getSheetNames());

        $refSheet = $spreadsheet->getSheetByName(ProductImportSchema::SHEET_REFERENCE);
        $this->assertNotNull($refSheet);
        $refText = json_encode($refSheet->toArray());

        $this->assertStringContainsString('CBG-A1', (string) $refText);
        $this->assertStringContainsString('OUT-CBG-A1', (string) $refText);
        $this->assertStringContainsString('GDG-A1', (string) $refText);
        $this->assertStringContainsString('GROSIR-A', (string) $refText);
        $this->assertStringNotContainsString('CBG-B1', (string) $refText);
        $this->assertStringNotContainsString('OUT-CBG-B1', (string) $refText);
        $this->assertStringNotContainsString('GROSIR-B', (string) $refText);
    }

    public function test_end_to_end_multi_sheet_import_creates_products_variants_units_special_prices_and_rebuilds_branches(): void
    {
        $file = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                // Produk sederhana + ALL branch allocation + pajak + kategori + merek + pemasok
                [
                    '', 'Air Mineral 600ml', 'product', 'AM-600', '', 'YA',
                    'MINUMAN', 'Aqua', 'PCS', '8999999000001', 2500, 4000,
                    'YA', 'PPN11', '', 'YA', 'YA', 'YA', 10, 0.6,
                    'SUP-A1', 'ALL', '', 'YA', 'Air mineral botol',
                ],
                // Produk multi-varian (2 varian) + assortment group
                [
                    'GRP-KOPI', 'Kopi Botol 250ml', 'product', 'KOPI-ORI', 'Original', 'YA',
                    'MINUMAN', 'Aqua', 'PCS', '8999999000002', 8000, 15000,
                    'TIDAK', '', '', 'YA', 'YA', 'YA', 5, 0.25,
                    '', 'CBG-A1', 'ASSORT-A', 'YA', 'Kopi siap minum',
                ],
                [
                    'GRP-KOPI', 'Kopi Botol 250ml', 'product', 'KOPI-AREN', 'Gula Aren', 'TIDAK',
                    'MINUMAN', 'Aqua', 'PCS', '8999999000003', 8500, 16000,
                    'TIDAK', '', '', 'YA', 'YA', 'YA', 5, 0.25,
                    '', 'CBG-A1', 'ASSORT-A', 'YA', 'Kopi siap minum',
                ],
            ],
            ProductImportSchema::SHEET_ADDITIONAL_UNITS => [
                ProductImportSchema::ADDITIONAL_UNIT_HEADERS,
                ['AM-600', 'BOX', 24, '8999999000099', 58000, 88000],
                ['KOPI-ORI', 'BOX', 12, '8999999000088', 92000, 168000],
            ],
            ProductImportSchema::SHEET_SPECIAL_PRICES => [
                ProductImportSchema::SPECIAL_PRICE_HEADERS,
                ['AM-600', 'PCS', 'GROSIR-A', '', 12, 'fixed', 3500, 'Harga grosir 12 pcs'],
                ['AM-600', 'BOX', '', 'CBG-A2', 1, 'fixed', 90000, 'Override cabang 2'],
            ],
        ]);

        // Step 1: Upload & Dry-Run Validation
        $uploadResponse = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', [
                'file' => $file,
                'mode' => 'create_only',
            ], ['Accept' => 'application/json']);

        $uploadResponse->assertCreated()
            ->assertJsonPath('data.status', 'validated')
            ->assertJsonPath('data.failed_rows_count', 0)
            ->assertJsonPath('data.summary.new_products', 2)
            ->assertJsonPath('data.summary.new_variants', 3)
            ->assertJsonPath('data.summary.additional_units', 3) // AM-600 BOX + KOPI-ORI BOX + propagated KOPI-AREN BOX
            ->assertJsonPath('data.summary.special_prices', 2)
            ->assertJsonPath('data.summary.branches_targeted', 2);

        // Dry-run tidak boleh menyentuh tabel products
        $this->assertSame(0, DB::table('products')->where('merchant_id', 1)->count());

        $jobId = (int) $uploadResponse->json('data.id');

        // Step 2: Execute Import
        $execResponse = $this->actingAs($this->ownerA, 'merchant')
            ->postJson("/api/products/imports/{$jobId}/execute");

        $execResponse->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.summary.rebuilt_branches', 2);

        $this->assertSame(2, DB::table('products')->where('merchant_id', 1)->count());
        $this->assertSame(3, DB::table('product_variants')->where('merchant_id', 1)->count());
        $this->assertSame(6, DB::table('product_variant_units')->where('merchant_id', 1)->count());
        $this->assertSame(2, DB::table('product_prices')->where('merchant_id', 1)->count());

        // AM-600 dialokasikan ke ALL (CBG-A1 & CBG-A2) => aktif di kedua cabang
        $amVariantId = (int) DB::table('product_variants')->where('merchant_id', 1)->where('sku', 'AM-600')->value('id');
        $this->assertDatabaseHas('branch_active_products', [
            'merchant_id' => 1,
            'branch_id' => 1,
            'product_variant_id' => $amVariantId,
        ]);
        $this->assertDatabaseHas('branch_active_products', [
            'merchant_id' => 1,
            'branch_id' => 2,
            'product_variant_id' => $amVariantId,
        ]);

        // KOPI-AREN juga punya satuan BOX (shared conversion dari KOPI-ORI) & aktif di CBG-A1 + CBG-A2 (via ASSORT-A yang terikat ke CBG-A2)
        $kopiArenId = (int) DB::table('product_variants')->where('merchant_id', 1)->where('sku', 'KOPI-AREN')->value('id');
        $this->assertDatabaseHas('product_variant_units', [
            'merchant_id' => 1,
            'product_variant_id' => $kopiArenId,
            'unit_id' => 2,
            'conversion_value' => 12,
        ]);
        $this->assertDatabaseHas('branch_active_products', [
            'merchant_id' => 1,
            'branch_id' => 2,
            'product_variant_id' => $kopiArenId,
            'source' => 'assortment',
        ]);
    }

    public function test_validation_detects_errors_generates_sanitized_error_report_and_blocks_execution(): void
    {
        $file = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk Formula', 'product', '=SUM(A1)', '', 'YA', '', '', 'SATUAN-PALSU', 'BAR-DUP', 1000, 2000],
                ['', 'Produk Jasa Salah', 'service', 'JASA-01', '', 'YA', '', '', 'PCS', 'BAR-DUP', 0, 50000, 'TIDAK', '', '', 'YA'],
                ['', 'Produk SKU Duplikat', 'product', 'JASA-01', '', 'YA', '', '', 'PCS', '', 1000, 2000],
            ],
        ]);

        $response = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $file], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'validation_failed')
            ->assertJsonPath('data.has_error_report', true);

        $jobId = (int) $response->json('data.id');
        $this->assertGreaterThanOrEqual(4, (int) $response->json('data.failed_rows_count'));

        // Daftar error terpaginasi tersedia
        $this->actingAs($this->ownerA, 'merchant')
            ->getJson("/api/products/imports/{$jobId}/errors")
            ->assertOk()
            ->assertJsonPath('data.meta.total', (int) $response->json('data.failed_rows_count'));

        // Eksekusi wajib ditolak (422)
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson("/api/products/imports/{$jobId}/execute")
            ->assertUnprocessable();

        // Laporan error .xlsx men-sanitasi formula injection (=SUM(A1) -> '=SUM(A1))
        $job = DB::table('product_import_jobs')->where('id', $jobId)->first();
        $this->assertNotNull($job->error_report_path);
        $reportAbsolutePath = Storage::disk('local')->path($job->error_report_path);
        $spreadsheet = IOFactory::load($reportAbsolutePath);
        $rows = $spreadsheet->getActiveSheet()->toArray();
        $identifiers = array_column($rows, 3);
        $this->assertContains("'=SUM(A1)", $identifiers);

        $this->actingAs($this->ownerA, 'merchant')
            ->get("/api/products/imports/{$jobId}/error-report")
            ->assertOk();
    }

    public function test_upsert_by_sku_updates_existing_products_and_supports_opt_in_auto_create_masters(): void
    {
        // Import awal 1 produk
        $initialFile = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Teh Botol Lama', 'product', 'TEH-01', '', 'YA', 'MINUMAN', 'Aqua', 'PCS', '8991111000001', 3000, 5000],
            ],
        ]);

        $initRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $initialFile], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$initRes->json('data.id').'/execute')
            ->assertOk();

        // Upsert update produk lama + tambah produk baru + auto-create kategori & merek baru
        $upsertFile = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Teh Botol Baru', 'product', 'TEH-01', '', 'YA', 'Kategori Baru', 'Merek Baru', 'PCS', '8991111000001', 3200, 6000],
                ['', 'Snack Keripik', 'product', 'SNK-01', '', 'YA', 'Kategori Baru', 'Merek Baru', 'PCS', '8991111000002', 4000, 7500],
            ],
        ]);

        $upsertRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', [
                'file' => $upsertFile,
                'mode' => 'upsert_by_sku',
                'auto_create_categories' => true,
                'auto_create_brands' => true,
            ], ['Accept' => 'application/json']);

        $upsertRes->assertCreated()
            ->assertJsonPath('data.status', 'validated')
            ->assertJsonPath('data.summary.new_products', 1)
            ->assertJsonPath('data.summary.updated_products', 1)
            ->assertJsonPath('data.summary.auto_created_categories', 1)
            ->assertJsonPath('data.summary.auto_created_brands', 1);

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$upsertRes->json('data.id').'/execute')
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertSame(2, DB::table('products')->where('merchant_id', 1)->count());
        $this->assertDatabaseHas('products', ['merchant_id' => 1, 'name' => 'Teh Botol Baru']);
        $this->assertDatabaseHas('categories', ['merchant_id' => 1, 'name' => 'Kategori Baru']);
        $this->assertDatabaseHas('brands', ['merchant_id' => 1, 'name' => 'Merek Baru']);
        $this->assertDatabaseHas('product_variant_units', [
            'merchant_id' => 1,
            'barcode' => '8991111000001',
            'default_price' => 6000,
        ]);
    }

    public function test_quota_max_products_is_enforced_during_validation(): void
    {
        // Set batas paket max_products = 1 untuk Merchant A
        DB::table('plan_limits')
            ->where('plan_id', 1)
            ->where('limit_key', 'max_products')
            ->update(['limit_value' => 1, 'updated_at' => now()]);

        $file = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk 1', 'product', 'Q-01', '', 'YA', '', '', 'PCS', '', 1000, 2000],
                ['', 'Produk 2', 'product', 'Q-02', '', 'YA', '', '', 'PCS', '', 1000, 2000],
            ],
        ]);

        $res = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $file], ['Accept' => 'application/json']);

        $res->assertCreated()
            ->assertJsonPath('data.status', 'validation_failed');

        $errorsRes = $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/products/imports/'.$res->json('data.id').'/errors')
            ->assertOk();

        $this->assertSame('Kuota Paket', $errorsRes->json('data.items.0.sheet_name'));
    }

    public function test_cross_merchant_isolation_for_import_jobs_and_references(): void
    {
        // 1. Merchant A mencoba mereferensikan cabang & price list milik Merchant B -> ditolak
        $crossRefFile = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk Cross', 'product', 'CR-01', '', 'YA', '', '', 'PCS', '', 1000, 2000, '', '', '', '', '', '', '', '', '', 'CBG-B1'],
            ],
            ProductImportSchema::SHEET_SPECIAL_PRICES => [
                ProductImportSchema::SPECIAL_PRICE_HEADERS,
                ['CR-01', 'PCS', 'GROSIR-B', '', 1, 'fixed', 1800],
            ],
        ]);

        $resCross = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $crossRefFile], ['Accept' => 'application/json']);

        $resCross->assertCreated()
            ->assertJsonPath('data.status', 'validation_failed');

        $jobAId = (int) $resCross->json('data.id');

        // 2. Merchant B tidak boleh melihat detail, error, error-report, mengeksekusi, atau membatalkan job Merchant A
        $this->actingAs($this->ownerB, 'merchant')
            ->getJson("/api/products/imports/{$jobAId}")
            ->assertNotFound();

        $this->actingAs($this->ownerB, 'merchant')
            ->getJson("/api/products/imports/{$jobAId}/errors")
            ->assertNotFound();

        $this->actingAs($this->ownerB, 'merchant')
            ->get("/api/products/imports/{$jobAId}/error-report")
            ->assertNotFound();

        $this->actingAs($this->ownerB, 'merchant')
            ->postJson("/api/products/imports/{$jobAId}/execute")
            ->assertNotFound();

        $this->actingAs($this->ownerB, 'merchant')
            ->deleteJson("/api/products/imports/{$jobAId}")
            ->assertNotFound();

        // 3. Merchant A bisa membatalkan sesinya sendiri
        $this->actingAs($this->ownerA, 'merchant')
            ->deleteJson("/api/products/imports/{$jobAId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_opening_stock_sheet_creates_draft_stock_adjustment_documents_per_warehouse(): void
    {
        $file = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Air Mineral 600ml', 'product', 'OS-AM-600', '', 'YA', 'MINUMAN', 'Aqua', 'PCS', '8992222000001', 2500, 4000, 'TIDAK', '', '', 'YA', 'YA', 'YA', 10, 0.6, '', 'ALL'],
                ['', 'Teh Melati 350ml', 'product', 'OS-TEH-350', '', 'YA', 'MINUMAN', 'Aqua', 'PCS', '8992222000002', 3000, 5000, 'TIDAK', '', '', 'YA', 'YA', 'YA', 10, 0.35, '', 'ALL'],
            ],
            ProductImportSchema::SHEET_ADDITIONAL_UNITS => [
                ProductImportSchema::ADDITIONAL_UNIT_HEADERS,
                ['OS-AM-600', 'BOX', 24, '8992222000099', 58000, 88000],
            ],
            ProductImportSchema::SHEET_OPENING_STOCK => [
                ProductImportSchema::OPENING_STOCK_HEADERS,
                ['OS-AM-600', 'BOX', 'OUT-CBG-A1', 5, 58000, 'BATCH-01', '2027-12-31', 'Stok awal etalase'],
                ['OS-TEH-350', 'PCS', 'OUT-CBG-A1', 30, '', '', '', 'Pakai fallback cost produk'],
                ['OS-AM-600', 'PCS', 'GDG-A1', 20, 2400, '', '', 'Stok awal gudang fisik'],
            ],
        ]);

        $uploadRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $file], ['Accept' => 'application/json']);

        $uploadRes->assertCreated()
            ->assertJsonPath('data.status', 'validated')
            ->assertJsonPath('data.summary.opening_stock_items', 3)
            ->assertJsonPath('data.summary.opening_stock_warehouses', 2);

        $jobId = (int) $uploadRes->json('data.id');

        $execRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson("/api/products/imports/{$jobId}/execute");

        $execRes->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $docs = $execRes->json('data.summary.opening_stock_documents');
        $this->assertCount(2, $docs);
        $this->assertSame('draft', $docs[0]['status']);
        $this->assertSame('draft', $docs[1]['status']);

        $this->assertSame(2, DB::table('stock_adjustments')->where('merchant_id', 1)->where('reason', 'opening_stock')->where('status', 'draft')->count());
        $this->assertSame(3, DB::table('stock_adjustment_items')->where('merchant_id', 1)->count());

        // Verifikasi konversi BOX (5 * 24 = 120 base_quantity) dan metadata batch/expiry
        $amVariantId = (int) DB::table('product_variants')->where('merchant_id', 1)->where('sku', 'OS-AM-600')->value('id');
        $this->assertDatabaseHas('stock_adjustment_items', [
            'merchant_id' => 1,
            'product_variant_id' => $amVariantId,
            'unit_id' => 2,
            'unit_quantity' => 5,
            'conversion_rate' => 24,
            'base_quantity' => 120,
            'batch_number' => 'BATCH-01',
            'expiry_date' => '2027-12-31',
        ]);

        // Status draft belum memutasi buku besar stok
        $this->assertSame(0, DB::table('warehouse_stocks')->where('merchant_id', 1)->count());
        $this->assertSame(0, DB::table('stock_mutations')->where('merchant_id', 1)->count());
    }

    public function test_opening_stock_auto_post_records_ledger_mutations_and_warehouse_stocks(): void
    {
        $file = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Beras Premium 5kg', 'product', 'OS-BRS-5', '', 'YA', '', '', 'PCS', '', 65000, 78000, 'TIDAK', '', '', 'YA', 'YA', 'YA'],
            ],
            ProductImportSchema::SHEET_ADDITIONAL_UNITS => [
                ProductImportSchema::ADDITIONAL_UNIT_HEADERS,
                ['OS-BRS-5', 'BOX', 10, '', 640000, 760000],
            ],
            ProductImportSchema::SHEET_OPENING_STOCK => [
                ProductImportSchema::OPENING_STOCK_HEADERS,
                ['OS-BRS-5', 'BOX', 'OUT-CBG-A1', 3, 640000, '', '', 'Auto-post saldo awal'],
            ],
        ]);

        $uploadRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', [
                'file' => $file,
                'auto_post_opening_stock' => true,
            ], ['Accept' => 'application/json']);

        $uploadRes->assertCreated()
            ->assertJsonPath('data.status', 'validated')
            ->assertJsonPath('data.options.auto_post_opening_stock', true);

        $jobId = (int) $uploadRes->json('data.id');

        $execRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson("/api/products/imports/{$jobId}/execute");

        $execRes->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.summary.opening_stock_documents.0.status', 'posted');

        $variantId = (int) DB::table('product_variants')->where('merchant_id', 1)->where('sku', 'OS-BRS-5')->value('id');

        // 3 BOX * 10 = 30 PCS dengan unit cost dasar 640000 / 10 = 64000
        $this->assertDatabaseHas('warehouse_stocks', [
            'merchant_id' => 1,
            'warehouse_id' => 1,
            'product_variant_id' => $variantId,
            'quantity' => 30,
            'avg_cost' => 64000,
        ]);

        $this->assertDatabaseHas('stock_mutations', [
            'merchant_id' => 1,
            'warehouse_id' => 1,
            'product_variant_id' => $variantId,
            'mutation_type' => 'opening_stock',
            'quantity' => 30,
            'unit_cost' => 64000,
            'reference_type' => 'stock_adjustment',
        ]);
    }

    public function test_opening_stock_enforces_inventory_entitlement_permissions_and_cross_merchant_warehouses(): void
    {
        $validOpeningFile = fn () => $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk Stok', 'product', 'OS-PERM-01', '', 'YA', '', '', 'PCS', '', 1000, 2000],
            ],
            ProductImportSchema::SHEET_OPENING_STOCK => [
                ProductImportSchema::OPENING_STOCK_HEADERS,
                ['OS-PERM-01', 'PCS', 'OUT-CBG-A1', 10, 1000],
            ],
        ]);

        // 1. Staff dengan product.create saja ditolak 403 bila meminta auto_post_opening_stock
        $this->actingAs($this->staffCreateOnlyA, 'merchant')
            ->post('/api/products/imports', [
                'file' => $validOpeningFile(),
                'auto_post_opening_stock' => true,
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        // 2. Staff tanpa izin inventory.adjustment.create + inventory.report ditolak saat validasi sheet Stok Awal
        $staffRes = $this->actingAs($this->staffCreateOnlyA, 'merchant')
            ->post('/api/products/imports', ['file' => $validOpeningFile()], ['Accept' => 'application/json']);
        $staffRes->assertCreated()->assertJsonPath('data.status', 'validation_failed');

        // 3. Cross-merchant warehouse (OUT-CBG-B1) & produk service di sheet Stok Awal ditolak
        $invalidTargetsFile = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk Cross WH', 'product', 'OS-X-01', '', 'YA', '', '', 'PCS', '', 1000, 2000],
                ['', 'Jasa Antar', 'service', 'OS-SVC-01', '', 'YA', '', '', 'PCS', '', 0, 10000, 'TIDAK', '', '', 'TIDAK'],
            ],
            ProductImportSchema::SHEET_OPENING_STOCK => [
                ProductImportSchema::OPENING_STOCK_HEADERS,
                ['OS-X-01', 'PCS', 'OUT-CBG-B1', 10, 1000],
                ['OS-SVC-01', 'PCS', 'OUT-CBG-A1', 5, 0],
            ],
        ]);
        $invalidRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $invalidTargetsFile], ['Accept' => 'application/json']);
        $invalidRes->assertCreated()
            ->assertJsonPath('data.status', 'validation_failed')
            ->assertJsonPath('data.failed_rows_count', 2);

        // 4. Modul Inventori nonaktif untuk Merchant A -> sheet Stok Awal ditolak (Module Entitlement pillar)
        DB::table('merchant_modules')
            ->where('merchant_id', 1)
            ->where('module_id', 1)
            ->update(['is_active' => false]);
        Cache::flush();

        $noModuleRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $validOpeningFile()], ['Accept' => 'application/json']);
        $noModuleRes->assertCreated()
            ->assertJsonPath('data.status', 'validation_failed');

        $errList = $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/products/imports/'.$noModuleRes->json('data.id').'/errors')
            ->assertOk();
        $this->assertStringContainsString('Modul Inventori tidak aktif', (string) $errList->json('data.items.0.message'));
    }

    public function test_export_catalog_outputs_all_sheets_isolated_to_merchant_and_supports_round_trip_upsert(): void
    {
        // 1. Seed produk milik Merchant A (sederhana + multi-varian + satuan tambahan + harga khusus + alokasi cabang)
        $seedFileA = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Air Mineral 600ml', 'product', 'EXP-AM-600', '', 'YA', 'MINUMAN', 'Aqua', 'PCS', '8993333000001', 2500, 4000, 'YA', 'PPN11', '', 'YA', 'YA', 'YA', 10, 0.6, 'SUP-A1', 'ALL', '', 'YA', 'Air mineral'],
                ['GRP-K', 'Kopi Botol', 'product', 'EXP-K-ORI', 'Original', 'YA', 'MINUMAN', 'Aqua', 'PCS', '8993333000002', 8000, 15000, 'TIDAK', '', '', 'YA', 'YA', 'YA', 5, 0.25, '', 'CBG-A1', 'ASSORT-A', 'YA', 'Kopi'],
                ['GRP-K', 'Kopi Botol', 'product', 'EXP-K-ARN', 'Gula Aren', 'TIDAK', 'MINUMAN', 'Aqua', 'PCS', '8993333000003', 8500, 16000, 'TIDAK', '', '', 'YA', 'YA', 'YA', 5, 0.25, '', 'CBG-A1', 'ASSORT-A', 'YA', 'Kopi'],
            ],
            ProductImportSchema::SHEET_ADDITIONAL_UNITS => [
                ProductImportSchema::ADDITIONAL_UNIT_HEADERS,
                ['EXP-AM-600', 'BOX', 24, '8993333000099', 58000, 88000],
            ],
            ProductImportSchema::SHEET_SPECIAL_PRICES => [
                ProductImportSchema::SPECIAL_PRICE_HEADERS,
                ['EXP-AM-600', 'PCS', 'GROSIR-A', '', 12, 'fixed', 3500, 'Grosir 12'],
            ],
        ]);
        $impA = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $seedFileA], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$impA->json('data.id').'/execute')
            ->assertOk();

        // Seed 1 produk milik Merchant B agar kita bisa uji cross-merchant isolation
        $seedFileB = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk Rahasia B', 'product', 'SECRET-B-01', '', 'YA', '', '', 'PCS', '', 1000, 2000],
            ],
        ]);
        $impB = $this->actingAs($this->ownerB, 'merchant')
            ->post('/api/products/imports', ['file' => $seedFileB], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->actingAs($this->ownerB, 'merchant')
            ->postJson('/api/products/imports/'.$impB->json('data.id').'/execute')
            ->assertOk();

        // 2. Export Katalog Merchant A
        $exportRes = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/products/imports/export');
        $exportRes->assertOk();

        $exportedPath = $exportRes->baseResponse->getFile()->getPathname();
        $spreadsheet = IOFactory::load($exportedPath);

        $this->assertSame([
            ProductImportSchema::SHEET_PRODUCTS,
            ProductImportSchema::SHEET_ADDITIONAL_UNITS,
            ProductImportSchema::SHEET_SPECIAL_PRICES,
            ProductImportSchema::SHEET_OPENING_STOCK,
            ProductImportSchema::SHEET_REFERENCE,
        ], $spreadsheet->getSheetNames());

        $productsArr = $spreadsheet->getSheetByName(ProductImportSchema::SHEET_PRODUCTS)->toArray();
        $addUnitsArr = $spreadsheet->getSheetByName(ProductImportSchema::SHEET_ADDITIONAL_UNITS)->toArray();
        $specialPricesArr = $spreadsheet->getSheetByName(ProductImportSchema::SHEET_SPECIAL_PRICES)->toArray();
        $openingStockArr = $spreadsheet->getSheetByName(ProductImportSchema::SHEET_OPENING_STOCK)->toArray();

        // 1 header + 3 baris varian Merchant A; Merchant B tidak boleh bocor
        $this->assertCount(4, $productsArr);
        $this->assertStringNotContainsString('SECRET-B-01', (string) json_encode($productsArr));
        // Sheet 2 (1 header + 1 BOX), Sheet 3 (1 header + 1 Grosir), Sheet 4 (hanya header — kosong!)
        $this->assertCount(2, $addUnitsArr);
        $this->assertCount(2, $specialPricesArr);
        $this->assertCount(1, $openingStockArr);

        // 3. Round-trip test: edit default_price Air Mineral dari 4000 -> 4500 lalu re-upload dengan upsert_by_sku
        $productsSheet = $spreadsheet->getSheetByName(ProductImportSchema::SHEET_PRODUCTS);
        $productsSheet->setCellValue('L2', 4500);
        $roundTripPath = tempnam(sys_get_temp_dir(), 'jeevan_rt_').'.xlsx';
        (new Xlsx($spreadsheet))->save($roundTripPath);

        $roundTripUpload = new UploadedFile(
            path: $roundTripPath,
            originalName: 'katalog-edited.xlsx',
            mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            error: null,
            test: true,
        );

        $rtValidate = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', [
                'file' => $roundTripUpload,
                'mode' => 'upsert_by_sku',
            ], ['Accept' => 'application/json']);

        $rtValidate->assertCreated()
            ->assertJsonPath('data.status', 'validated')
            ->assertJsonPath('data.failed_rows_count', 0)
            ->assertJsonPath('data.summary.new_products', 0)
            ->assertJsonPath('data.summary.updated_products', 2);

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$rtValidate->json('data.id').'/execute')
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        // Total produk tetap 2 (tidak terduplikasi) & harga Air Mineral terupdate ke 4500
        $this->assertSame(2, DB::table('products')->where('merchant_id', 1)->count());
        $this->assertDatabaseHas('product_variant_units', [
            'merchant_id' => 1,
            'barcode' => '8993333000001',
            'default_price' => 4500,
        ]);
    }

    public function test_export_catalog_enforces_auth_filters_and_formula_injection_sanitization(): void
    {
        $this->getJson('/api/products/imports/export')->assertUnauthorized();
        $this->actingAs($this->staffNoPermA, 'merchant')
            ->getJson('/api/products/imports/export')
            ->assertForbidden();

        // Seed 1 produk fisik dengan nama berbahaya formula + 1 produk jasa
        $seedFile = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', '=HYPERLINK("http://evil.local")', 'product', 'FRM-01', '', 'YA', '', '', 'PCS', '', 1000, 2000],
                ['', 'Jasa Pengiriman', 'service', 'SVC-EXP-01', '', 'YA', '', '', 'PCS', '', 0, 15000, 'TIDAK', '', '', 'TIDAK'],
            ],
        ]);
        $imp = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $seedFile], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$imp->json('data.id').'/execute')
            ->assertOk();

        // Filter type=service hanya mengekspor produk jasa
        $serviceExport = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/products/imports/export?type=service')
            ->assertOk();
        $serviceRows = IOFactory::load($serviceExport->baseResponse->getFile()->getPathname())
            ->getSheetByName(ProductImportSchema::SHEET_PRODUCTS)
            ->toArray();
        $this->assertCount(2, $serviceRows); // 1 header + 1 service
        $this->assertSame('SVC-EXP-01', $serviceRows[1][3]);

        // Export semua produk: nama '=HYPERLINK(...)' wajib disanitasi dengan prefix apostrof
        $allExport = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/products/imports/export')
            ->assertOk();
        $allRows = IOFactory::load($allExport->baseResponse->getFile()->getPathname())
            ->getSheetByName(ProductImportSchema::SHEET_PRODUCTS)
            ->toArray();
        $names = array_column($allRows, 1);
        $this->assertContains("'=HYPERLINK(\"http://evil.local\")", $names);
    }

    public function test_upsert_by_sku_syncs_branch_allocation_removals_and_none_mode(): void
    {
        // 1. Import awal dengan branch_allocation = ALL (aktif di CBG-A1 & CBG-A2)
        $initFile = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk Cabang', 'product', 'BR-SYNC-01', '', 'YA', '', '', 'PCS', '', 1000, 2000, '', '', '', '', '', '', '', '', '', 'ALL'],
            ],
        ]);
        $initRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $initFile], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$initRes->json('data.id').'/execute')
            ->assertOk();

        $variantId = (int) DB::table('product_variants')->where('merchant_id', 1)->where('sku', 'BR-SYNC-01')->value('id');
        $this->assertDatabaseHas('branch_active_products', ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => $variantId]);
        $this->assertDatabaseHas('branch_active_products', ['merchant_id' => 1, 'branch_id' => 2, 'product_variant_id' => $variantId]);

        // 2. Ubah ke CBG-A1 saja via upsert_by_sku -> CBG-A2 wajib dicabut dari branch_active_products
        $shrinkFile = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk Cabang', 'product', 'BR-SYNC-01', '', 'YA', '', '', 'PCS', '', 1000, 2000, '', '', '', '', '', '', '', '', '', 'CBG-A1'],
            ],
        ]);
        $shrinkRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $shrinkFile, 'mode' => 'upsert_by_sku'], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$shrinkRes->json('data.id').'/execute')
            ->assertOk();

        $this->assertDatabaseHas('branch_active_products', ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => $variantId]);
        $this->assertDatabaseMissing('branch_active_products', ['merchant_id' => 1, 'branch_id' => 2, 'product_variant_id' => $variantId]);

        // 3. Ubah ke NONE -> dicabut dari semua cabang
        $noneFile = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Produk Cabang', 'product', 'BR-SYNC-01', '', 'YA', '', '', 'PCS', '', 1000, 2000, '', '', '', '', '', '', '', '', '', 'NONE'],
            ],
        ]);
        $noneRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $noneFile, 'mode' => 'upsert_by_sku'], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$noneRes->json('data.id').'/execute')
            ->assertOk();

        $this->assertDatabaseMissing('branch_active_products', ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => $variantId]);
        $this->assertDatabaseMissing('branch_active_products', ['merchant_id' => 1, 'branch_id' => 2, 'product_variant_id' => $variantId]);
    }

    public function test_partial_sheet_updates_without_sheet1_work_in_upsert_mode(): void
    {
        // Seed 1 produk existing
        $seedFile = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                ['', 'Minyak Goreng 1L', 'product', 'PAR-01', '', 'YA', '', '', 'PCS', '8994444000001', 15000, 18000],
            ],
        ]);
        $seedRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $seedFile], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$seedRes->json('data.id').'/execute')
            ->assertOk();

        // File update parsial: Sheet 1 kosong, hanya mengisi Sheet 2 (Satuan), Sheet 3 (Harga Khusus), & Sheet 4 (Stok Awal)
        $partialFile = fn () => $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
            ],
            ProductImportSchema::SHEET_ADDITIONAL_UNITS => [
                ProductImportSchema::ADDITIONAL_UNIT_HEADERS,
                ['PAR-01', 'BOX', 12, '8994444000099', 175000, 210000],
            ],
            ProductImportSchema::SHEET_SPECIAL_PRICES => [
                ProductImportSchema::SPECIAL_PRICE_HEADERS,
                ['PAR-01', 'BOX', 'GROSIR-A', '', 2, 'fixed', 205000, 'Grosir 2 box'],
            ],
            ProductImportSchema::SHEET_OPENING_STOCK => [
                ProductImportSchema::OPENING_STOCK_HEADERS,
                ['PAR-01', 'BOX', 'OUT-CBG-A1', 2, 175000, '', '', 'Saldo awal cabang baru'],
            ],
        ]);

        // Ditolak di mode create_only
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $partialFile(), 'mode' => 'create_only'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'validation_failed');

        // Valid & berhasil dieksekusi di mode upsert_by_sku
        $partialRes = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $partialFile(), 'mode' => 'upsert_by_sku'], ['Accept' => 'application/json']);

        $partialRes->assertCreated()
            ->assertJsonPath('data.status', 'validated')
            ->assertJsonPath('data.failed_rows_count', 0)
            ->assertJsonPath('data.summary.additional_units', 1)
            ->assertJsonPath('data.summary.special_prices', 1)
            ->assertJsonPath('data.summary.opening_stock_items', 1);

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$partialRes->json('data.id').'/execute')
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.summary.opening_stock_documents.0.items_count', 1);

        $variantId = (int) DB::table('product_variants')->where('merchant_id', 1)->where('sku', 'PAR-01')->value('id');
        $this->assertDatabaseHas('product_variant_units', [
            'merchant_id' => 1,
            'product_variant_id' => $variantId,
            'unit_id' => 2,
            'conversion_value' => 12,
            'default_price' => 210000,
        ]);
        $this->assertDatabaseHas('product_prices', [
            'merchant_id' => 1,
            'price_list_id' => 1,
            'price' => 205000,
        ]);
        $this->assertDatabaseHas('stock_adjustment_items', [
            'merchant_id' => 1,
            'product_variant_id' => $variantId,
            'base_quantity' => 24,
        ]);
    }

    public function test_import_and_export_support_fnb_modifier_groups(): void
    {
        $file = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                [
                    '', 'Es Matcha Latte', 'product', 'FNB-MTC-01', '', 'YA',
                    'MINUMAN', '', 'PCS', '', 9000, 24000,
                    'TIDAK', '', '', 'YA', 'YA', 'TIDAK', '', '',
                    '', 'ALL', '', 'YA', 'Menu F&B', 'Level Gula, Pilihan Topping',
                ],
            ],
        ]);

        $res = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'validated');

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products/imports/'.$res->json('data.id').'/execute')
            ->assertOk();

        $productId = (int) DB::table('products')->where('merchant_id', 1)->where('name', 'Es Matcha Latte')->value('id');
        $this->assertDatabaseHas('product_modifier_groups', ['merchant_id' => 1, 'product_id' => $productId, 'modifier_group_id' => 1]);
        $this->assertDatabaseHas('product_modifier_groups', ['merchant_id' => 1, 'product_id' => $productId, 'modifier_group_id' => 2]);

        // Export kembali mencantumkan modifier_groups pada kolom Z
        $export = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/products/imports/export')
            ->assertOk();
        $rows = IOFactory::load($export->baseResponse->getFile()->getPathname())
            ->getSheetByName(ProductImportSchema::SHEET_PRODUCTS)
            ->toArray();
        $this->assertStringContainsString('Level Gula', (string) ($rows[1][25] ?? ''));
        $this->assertStringContainsString('Pilihan Topping', (string) ($rows[1][25] ?? ''));

        // Cross-merchant modifier group (Topping B milik Merchant B) wajib ditolak
        $badFile = $this->makeExcelUpload([
            ProductImportSchema::SHEET_PRODUCTS => [
                ProductImportSchema::PRODUCT_HEADERS,
                [
                    '', 'Es Teh Cross', 'product', 'FNB-X-01', '', 'YA',
                    '', '', 'PCS', '', 2000, 8000,
                    '', '', '', '', '', '', '', '',
                    '', '', '', '', '', 'Topping B',
                ],
            ],
        ]);
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/products/imports', ['file' => $badFile], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'validation_failed');
    }

    public function test_prune_import_files_command_deletes_old_files_while_preserving_audit_records_and_recent_files(): void
    {
        Storage::disk('local')->put('merchants/1/product-imports/old.xlsx', 'old-data');
        Storage::disk('local')->put('merchants/1/product-imports/old-errors.xlsx', 'old-err');
        Storage::disk('local')->put('merchants/1/product-imports/recent.xlsx', 'recent-data');

        $oldDate = now()->subDays(45);
        $recentDate = now()->subDays(5);

        $oldId = DB::table('product_import_jobs')->insertGetId([
            'uuid' => '00000000-0000-4000-8000-000000000001',
            'merchant_id' => 1,
            'user_id' => 1,
            'mode' => 'create_only',
            'status' => 'validation_failed',
            'original_filename' => 'old.xlsx',
            'file_path' => 'merchants/1/product-imports/old.xlsx',
            'error_report_path' => 'merchants/1/product-imports/old-errors.xlsx',
            'created_at' => $oldDate,
            'updated_at' => $oldDate,
        ]);

        DB::table('product_import_jobs')->insert([
            'uuid' => '00000000-0000-4000-8000-000000000002',
            'merchant_id' => 1,
            'user_id' => 1,
            'mode' => 'create_only',
            'status' => 'completed',
            'original_filename' => 'recent.xlsx',
            'file_path' => 'merchants/1/product-imports/recent.xlsx',
            'error_report_path' => null,
            'created_at' => $recentDate,
            'updated_at' => $recentDate,
        ]);

        $this->artisan('products:prune-import-files', ['--days' => 30])
            ->assertSuccessful();

        $this->assertFalse(Storage::disk('local')->exists('merchants/1/product-imports/old.xlsx'));
        $this->assertFalse(Storage::disk('local')->exists('merchants/1/product-imports/old-errors.xlsx'));
        $this->assertTrue(Storage::disk('local')->exists('merchants/1/product-imports/recent.xlsx'));

        // Record audit database tetap dipertahankan, error_report_path dibersihkan jadi null
        $this->assertDatabaseHas('product_import_jobs', [
            'id' => $oldId,
            'error_report_path' => null,
        ]);
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheetsData
     */
    private function makeExcelUpload(array $sheetsData, string $filename = 'import-test.xlsx'): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $first = true;

        foreach ($sheetsData as $title => $rows) {
            $sheet = $first ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $first = false;
            $sheet->setTitle($title);
            $sheet->fromArray($rows, null, 'A1');
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'jeevan_imp_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tmpPath);

        return new UploadedFile(
            path: $tmpPath,
            originalName: $filename,
            mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            error: null,
            test: true,
        );
    }

    private function seedFixtures(): void
    {
        $now = now();

        DB::table('plans')->insert([
            'id' => 1,
            'name' => 'Pro',
            'code' => 'pro',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('plan_limits')->insert([
            'plan_id' => 1,
            'limit_key' => 'max_products',
            'limit_value' => -1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Retail A', 'slug' => 'retail-a', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Retail B', 'slug' => 'retail-b', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('subscriptions')->insert([
            ['id' => 1, 'merchant_id' => 1, 'plan_id' => 1, 'status' => 'active', 'starts_at' => $now->copy()->subDay(), 'ends_at' => $now->copy()->addMonth(), 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'plan_id' => 1, 'status' => 'active', 'starts_at' => $now->copy()->subDay(), 'ends_at' => $now->copy()->addMonth(), 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->merchantA = Merchant::findOrFail(1);
        $this->merchantB = Merchant::findOrFail(2);

        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner A', 'email' => 'owner-a@test.local', 'password' => 'secret', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Staff Create Only', 'email' => 'create-a@test.local', 'password' => 'secret', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Staff No Perm', 'email' => 'noperm-a@test.local', 'password' => 'secret', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 4, 'merchant_id' => 2, 'name' => 'Owner B', 'email' => 'owner-b@test.local', 'password' => 'secret', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->ownerA = User::findOrFail(1);
        $this->staffCreateOnlyA = User::findOrFail(2);
        $this->staffNoPermA = User::findOrFail(3);
        $this->ownerB = User::findOrFail(4);

        foreach ([
            'product.view',
            'product.create',
            'product.update',
            'product.delete',
            'inventory.adjustment.create',
            'inventory.adjustment.approve',
            'inventory.report',
        ] as $permName) {
            Permission::create(['name' => $permName, 'guard_name' => 'merchant']);
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $ownerRoleA = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $this->ownerA->assignRole($ownerRoleA);
        $this->staffCreateOnlyA->givePermissionTo('product.create');

        app(PermissionRegistrar::class)->setPermissionsTeamId(2);
        $ownerRoleB = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 2]);
        $this->ownerB->assignRole($ownerRoleB);

        // Master units, categories, brands, taxes, suppliers, branches, assortment_groups, price_lists
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => null, 'code' => 'PCS', 'name' => 'Pieces', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => null, 'code' => 'BOX', 'name' => 'Box', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('categories')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'MINUMAN', 'name' => 'Minuman', 'slug' => 'minuman', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('brands')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Aqua', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('taxes')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'PPN11', 'name' => 'PPN 11%', 'rate' => 11.00, 'type' => 'exclusive', 'scope' => 'item', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('suppliers')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'SUP-A1', 'name' => 'PT Distributor A', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'CBG-A1', 'name' => 'Cabang Pusat A', 'is_main' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'code' => 'CBG-A2', 'name' => 'Cabang Timur A', 'is_main' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 2, 'code' => 'CBG-B1', 'name' => 'Cabang Pusat B', 'is_main' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('assortment_groups')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'ASSORT-A', 'name' => 'Assortment Cabang Timur', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'code' => 'ASSORT-B', 'name' => 'Assortment B', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('branch_assortment_groups')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 2, 'assortment_group_id' => 1, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('price_lists')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'GROSIR-A', 'name' => 'Grosir A', 'is_default' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'code' => 'GROSIR-B', 'name' => 'Grosir B', 'is_default' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('modules')->insert([
            ['id' => 1, 'code' => 'inventory', 'name' => 'Inventori', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('merchant_modules')->insert([
            ['id' => 1, 'merchant_id' => 1, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'OUT-CBG-A1', 'name' => 'Stok Outlet Pusat A', 'is_system_outlet' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'code' => 'GDG-A1', 'name' => 'Gudang Pusat A', 'is_system_outlet' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 2, 'code' => 'OUT-CBG-B1', 'name' => 'Stok Outlet Pusat B', 'is_system_outlet' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('modifier_groups')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Level Gula', 'selection_type' => 'single', 'sort_order' => 0, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Pilihan Topping', 'selection_type' => 'multiple', 'sort_order' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Topping B', 'selection_type' => 'multiple', 'sort_order' => 0, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('plans', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_limits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('limit_key');
            $table->integer('limit_value')->default(-1);
            $table->timestamps();
        });

        Schema::create('merchants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status')->default('active');
            $table->string('timezone')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id');
            $table->string('status')->default('active');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamps();
        });

        Schema::create('modules', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('merchant_modules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('module_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_modules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->string('active_session_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
            $table->primary(['merchant_id', 'permission_id', 'model_id', 'model_type'], 'model_has_permissions_pk');
        });

        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
            $table->primary(['merchant_id', 'role_id', 'model_id', 'model_type'], 'model_has_roles_pk');
        });

        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });

        Schema::create('units', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('slug');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('brands', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('taxes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code');
            $table->string('name');
            $table->decimal('rate', 5, 2)->default(0);
            $table->string('type')->default('exclusive');
            $table->string('scope')->default('item');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->unsignedBigInteger('tax_id')->nullable();
            $table->string('type')->default('product');
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->boolean('track_stock')->default(true);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('can_be_purchased')->default(true);
            $table->boolean('is_taxable')->default(false);
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->decimal('min_stock', 15, 4)->nullable();
            $table->decimal('weight', 10, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['merchant_id', 'slug'], 'products_merchant_id_slug_unique');
        });

        Schema::create('product_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('product_supplier', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->timestamps();
        });

        Schema::create('product_unit_conversions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(false);
            $table->timestamps();
            $table->unique(['product_id', 'unit_id']);
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('sku');
            $table->string('name')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('CREATE UNIQUE INDEX product_variants_active_sku_unique ON product_variants (merchant_id, sku) WHERE deleted_at IS NULL');

        Schema::create('product_variant_units', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(false);
            $table->string('barcode')->nullable();
            $table->decimal('cost', 15, 2)->default(0);
            $table->decimal('default_price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('CREATE UNIQUE INDEX product_variant_units_active_barcode_unique ON product_variant_units (merchant_id, barcode) WHERE barcode IS NOT NULL AND deleted_at IS NULL');

        Schema::create('price_lists', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('product_prices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->decimal('min_qty', 15, 4)->default(1);
            $table->decimal('price', 15, 2)->default(0);
            $table->string('pricing_mode')->default('fixed');
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('assortment_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('assortment_group_products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('assortment_group_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->timestamps();
            $table->unique(['assortment_group_id', 'product_variant_id'], 'assortment_group_product_unique');
        });

        Schema::create('branch_assortment_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('assortment_group_id');
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->timestamps();
        });

        Schema::create('branch_product_overrides', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('override_type');
            $table->string('reason')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'product_variant_id'], 'branch_product_override_unique');
        });

        Schema::create('branch_active_products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('source');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('product_import_jobs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('mode', 32)->default('create_only');
            $table->string('status', 32)->default('uploaded');
            $table->string('original_filename', 255);
            $table->string('file_path', 500);
            $table->string('error_report_path', 500)->nullable();
            $table->json('options')->nullable();
            $table->json('summary')->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('failed_rows_count')->default(0);
            $table->text('failure_message')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('product_import_errors', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_import_job_id');
            $table->string('sheet_name', 64);
            $table->unsignedInteger('row_number')->default(0);
            $table->string('column_name', 64)->nullable();
            $table->string('identifier', 255)->nullable();
            $table->text('message');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('warehouses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_system_outlet')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stock_adjustments', function (Blueprint $table): void {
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
        });

        Schema::create('stock_adjustment_items', function (Blueprint $table): void {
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

        Schema::create('warehouse_stocks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('avg_cost', 15, 4)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'warehouse_id', 'product_variant_id'], 'warehouse_stocks_unique');
        });

        Schema::create('stock_mutations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type', 40);
            $table->decimal('quantity', 15, 4);
            $table->decimal('quantity_before', 15, 4);
            $table->decimal('quantity_after', 15, 4);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->decimal('avg_cost_after', 15, 4)->default(0);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 60)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('modifier_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name', 120);
            $table->string('selection_type', 20)->default('single');
            $table->boolean('is_required')->default(false);
            $table->unsignedSmallInteger('min_select')->default(0);
            $table->unsignedSmallInteger('max_select')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_modifier_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('modifier_group_id');
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
    }
}
