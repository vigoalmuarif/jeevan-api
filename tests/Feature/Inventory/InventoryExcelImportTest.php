<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Excel\StockAdjustmentTemplateExport;
use Modules\Inventory\Services\StockOpnameService;
use Modules\Inventory\Services\StockService;
use Modules\Merchant\Models\Merchant;
use Modules\User\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InventoryExcelImportTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        StockService::resetSchemaCache();
        MerchantContext::clear();
        Cache::flush();
        auth('merchant')->logout();
        Carbon::setTestNow();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires isolated in-memory SQLite database.');
        }

        $this->createSchema();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seedFixtures();

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
    }

    protected function tearDown(): void
    {
        StockService::resetSchemaCache();
        Carbon::setTestNow();
        auth('merchant')->logout();
        MerchantContext::clear();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    public function test_stock_adjustment_import_enforces_auth_permissions_entitlement_and_branch_isolation(): void
    {
        // 1. Unauthenticated -> 401
        $this->getJson('/api/stock-adjustments/import/template')->assertUnauthorized();
        $this->postJson('/api/stock-adjustments/import/preview', [])->assertUnauthorized();

        // 2. Tanpa permission -> 403
        $noPerm = $this->createUser(1, 'noperm@a.test', true, []);
        $this->actingAs($noPerm, 'merchant')
            ->getJson('/api/stock-adjustments/import/template')
            ->assertForbidden();

        // 3. Hanya adjustment.create tanpa inventory.report -> ditolak untuk opening_stock, tapi boleh untuk correction (draft)
        $creatorOnly = $this->createUser(1, 'creator@a.test', true, ['inventory.adjustment.create']);
        $fileFactory = fn () => $this->makeExcelUpload([
            StockAdjustmentTemplateExport::SHEET_ITEMS => [
                StockAdjustmentTemplateExport::HEADERS,
                ['WH-A1', 'SKU-A1', 'PCS', 5, 10000, '', '', 'Catatan'],
            ],
        ]);

        $this->actingAs($creatorOnly, 'merchant')
            ->post('/api/stock-adjustments/import/preview', [
                'file' => $fileFactory(),
                'mode' => 'opening_stock',
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        // auto_post tanpa inventory.adjustment.approve -> 403
        $this->actingAs($creatorOnly, 'merchant')
            ->post('/api/stock-adjustments/import/preview', [
                'file' => $fileFactory(),
                'mode' => 'correction',
                'auto_post' => 1,
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        // correction tanpa auto_post -> 200 OK
        $this->actingAs($creatorOnly, 'merchant')
            ->post('/api/stock-adjustments/import/preview', [
                'file' => $fileFactory(),
                'mode' => 'correction',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', true);

        // 4. Module entitlement disabled -> 403 MODULE_NOT_ENTITLED
        DB::table('merchant_modules')->where('merchant_id', 1)->update(['is_active' => false]);
        Cache::forget('merchant:1:entitlements');
        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/stock-adjustments/import/template')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
        DB::table('merchant_modules')->where('merchant_id', 1)->update(['is_active' => true]);
        Cache::forget('merchant:1:entitlements');

        // 5. Branch-restricted user (hanya Cabang 1 / WH-A1) tidak boleh import ke WH-A2 (Cabang 2)
        $branch1Staff = $this->createUser(1, 'b1@a.test', false, ['inventory.adjustment.create']);
        DB::table('user_branches')->insert(['merchant_id' => 1, 'user_id' => $branch1Staff->id, 'branch_id' => 1]);

        $crossBranchFile = $this->makeExcelUpload([
            StockAdjustmentTemplateExport::SHEET_ITEMS => [
                StockAdjustmentTemplateExport::HEADERS,
                ['WH-A2', 'SKU-A1', 'PCS', 5, 10000, '', '', ''],
            ],
        ]);
        $this->actingAs($branch1Staff, 'merchant')
            ->post('/api/stock-adjustments/import/preview', [
                'file' => $crossBranchFile,
                'mode' => 'correction',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', false);

        // 6. Cross-merchant warehouse / SKU (milik Merchant B) ditolak pada validasi Merchant A
        $crossMerchantFile = $this->makeExcelUpload([
            StockAdjustmentTemplateExport::SHEET_ITEMS => [
                StockAdjustmentTemplateExport::HEADERS,
                ['WH-B1', 'SKU-B1', 'PCS', 5, 10000, '', '', ''],
            ],
        ]);
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/stock-adjustments/import/preview', [
                'file' => $crossMerchantFile,
                'mode' => 'opening_stock',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', false);
    }

    public function test_stock_adjustment_template_opening_stock_and_correction_import(): void
    {
        // 1. Download template -> 2 sheets, tanpa bocor data Merchant B
        $tplRes = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/stock-adjustments/import/template')
            ->assertOk();
        $tplBook = IOFactory::load($tplRes->baseResponse->getFile()->getPathname());
        $this->assertSame([
            StockAdjustmentTemplateExport::SHEET_ITEMS,
            StockAdjustmentTemplateExport::SHEET_REFERENCE,
        ], $tplBook->getSheetNames());
        $refJson = (string) json_encode($tplBook->getSheetByName(StockAdjustmentTemplateExport::SHEET_REFERENCE)->toArray());
        $this->assertStringContainsString('WH-A1', $refJson);
        $this->assertStringContainsString('SKU-A1', $refJson);
        $this->assertStringNotContainsString('WH-B1', $refJson);
        $this->assertStringNotContainsString('SKU-B1', $refJson);

        // 2. Opening stock menolak qty negatif saat preview
        $negOpeningFile = $this->makeExcelUpload([
            StockAdjustmentTemplateExport::SHEET_ITEMS => [
                StockAdjustmentTemplateExport::HEADERS,
                ['WH-A1', 'SKU-A1', 'PCS', -5, 10000, '', '', ''],
            ],
        ]);
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/stock-adjustments/import/preview', [
                'file' => $negOpeningFile,
                'mode' => 'opening_stock',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', false);

        // 3. Import Opening Stock + auto_post=1 (termasuk satuan DUS=12 PCS dan item ber-batch)
        $openingUpload = fn () => $this->makeExcelUpload([
            StockAdjustmentTemplateExport::SHEET_ITEMS => [
                StockAdjustmentTemplateExport::HEADERS,
                ['WH-A1', 'SKU-A1', 'DUS', 2, 120000, '', '', 'Saldo awal dus'],
                ['WH-A1', 'SKU-A2-BATCH', 'PCS', 10, 5000, 'LOT-001', '2027-06-30', 'Saldo awal batch'],
            ],
        ]);

        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/stock-adjustments/import/preview', [
                'file' => $openingUpload(),
                'mode' => 'opening_stock',
                'auto_post' => 1,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.summary.total_rows', 2)
            ->assertJsonPath('data.summary.warehouses_count', 1);

        // Dry-run tidak menulis ke DB
        $this->assertSame(0, DB::table('stock_adjustments')->where('merchant_id', 1)->count());

        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/stock-adjustments/import', [
                'file' => $openingUpload(),
                'mode' => 'opening_stock',
                'adjustment_date' => '2027-01-02',
                'auto_post' => 1,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.summary.documents_count', 1)
            ->assertJsonPath('data.summary.documents.0.status', 'posted');

        // 2 DUS * 12 = 24 PCS @ avg_cost 10000
        $stockA1 = DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->first();
        $this->assertSame(24.0, (float) $stockA1->quantity);
        $this->assertSame(10000.0, (float) $stockA1->avg_cost);

        // Batch tercatat
        $batchRow = DB::table('stock_batches')
            ->where('merchant_id', 1)
            ->where('warehouse_id', 1)
            ->where('product_variant_id', 2)
            ->where('batch_number', 'LOT-001')
            ->first();
        $this->assertNotNull($batchRow);
        $this->assertSame('2027-06-30', Carbon::parse((string) $batchRow->expiry_date)->toDateString());

        // 4. Import Correction delta negatif (-4 PCS) + auto_post=1
        $correctionFile = $this->makeExcelUpload([
            StockAdjustmentTemplateExport::SHEET_ITEMS => [
                StockAdjustmentTemplateExport::HEADERS,
                ['WH-A1', 'SKU-A1', 'PCS', -4, '', '', '', 'Koreksi rusak'],
            ],
        ]);
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/stock-adjustments/import', [
                'file' => $correctionFile,
                'mode' => 'correction',
                'adjustment_date' => '2027-01-02',
                'auto_post' => 1,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.summary.documents.0.status', 'posted');

        $stockA1After = DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->first();
        $this->assertSame(20.0, (float) $stockA1After->quantity);
    }

    public function test_stock_opname_xlsx_export_blind_masking_and_import_xlsx_and_csv(): void
    {
        $this->actingAs($this->ownerA, 'merchant');
        MerchantContext::set($this->merchantA);

        // Seed stok awal di WH-A1 agar masuk ke sesi opname
        DB::table('warehouse_stocks')->insert([
            [
                'merchant_id' => 1,
                'warehouse_id' => 1,
                'product_variant_id' => 1,
                'quantity' => 30,
                'avg_cost' => 10000,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'merchant_id' => 1,
                'warehouse_id' => 1,
                'product_variant_id' => 2,
                'quantity' => 15,
                'avg_cost' => 5000,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Set nama produk mengandung formula untuk uji sanitasi Excel
        DB::table('products')->where('id', 1)->update(['name' => '=HYPERLINK("http://evil")']);

        $opnameService = app(StockOpnameService::class);

        // 1. Sesi Blind Count -> export ?format=xlsx wajib menyembunyikan kolom Stok Sistem (DEC-12)
        $blindSession = $opnameService->create([
            'warehouse_id' => 1,
            'opname_date' => '2027-01-02',
            'opname_type' => 'full',
            'count_mode' => 'blind',
            'reconciliation_mode' => 'delta_from_count_time',
            'auto_start' => true,
        ]);
        $blindId = $blindSession['primary']['id'];

        $blindXlsxRes = $this->actingAs($this->ownerA, 'merchant')
            ->get("/api/stock-opnames/{$blindId}/export-worksheet?format=xlsx")
            ->assertOk();
        $blindBook = IOFactory::load($blindXlsxRes->baseResponse->getFile()->getPathname());
        $blindRows = $blindBook->getActiveSheet()->toArray();
        $this->assertNotContains('Stok Sistem', $blindRows[0]);
        // Sanitasi formula pada kolom Nama Produk
        $productNames = array_column(array_slice($blindRows, 1), 1);
        $this->assertContains("'=HYPERLINK(\"http://evil\")", $productNames);

        // 2. Import hasil hitung via .xlsx (non-batch + batch tracked) ke sesi Blind Count
        $xlsxImport = $this->makeExcelUpload([
            'Lembar Kerja Opname' => [
                ['SKU', 'Nama Produk', 'Varian', 'Satuan', 'Lacak Batch', 'No Batch', 'Tanggal Expired (YYYY-MM-DD)', 'Jumlah Hitung Fisik', 'Aksi Expired (keep_expired/write_off_on_post)', 'Catatan'],
                ['SKU-A1', 'Produk A1', 'Default', 'PCS', 'TIDAK', '', '', 28, 'keep_expired', 'Selisih -2 dari Excel'],
                ['SKU-A2-BATCH', 'Produk Batch', 'Default', 'PCS', 'YA', 'LOT-XLSX', '2027-08-15', 14, 'keep_expired', 'Batch ok'],
            ],
        ]);

        $this->actingAs($this->ownerA, 'merchant')
            ->post("/api/stock-opnames/{$blindId}/import-worksheet", ['file' => $xlsxImport], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported_items_count', 2);

        $itemA1 = DB::table('stock_opname_items')
            ->where('stock_opname_id', $blindId)
            ->where('product_variant_id', 1)
            ->first();
        $this->assertSame(28.0, (float) $itemA1->counted_unit_quantity);
        $this->assertSame('Selisih -2 dari Excel', $itemA1->notes);

        $itemA2 = DB::table('stock_opname_items')
            ->where('stock_opname_id', $blindId)
            ->where('product_variant_id', 2)
            ->first();
        $this->assertSame(14.0, (float) $itemA2->counted_unit_quantity);
        $opBatch = DB::table('stock_opname_item_batches')
            ->where('stock_opname_item_id', $itemA2->id)
            ->where('batch_number', 'LOT-XLSX')
            ->first();
        $this->assertNotNull($opBatch);
        $this->assertSame('2027-08-15', Carbon::parse((string) $opBatch->expiry_date)->toDateString());

        // 3. Backwards-compatibility: import .csv melalui endpoint lama /import-csv tetap berjalan
        $csvContent = implode("\n", [
            'SKU,Nama Produk,Varian,Satuan,Lacak Batch,No Batch,Tanggal Expired (YYYY-MM-DD),Jumlah Hitung Fisik,Aksi Expired (keep_expired/write_off_on_post),Catatan',
            'SKU-A1,Produk A1,Default,PCS,TIDAK,,,29,keep_expired,Update via CSV',
        ]);
        $csvFile = UploadedFile::fake()->createWithContent('opname.csv', $csvContent);

        $this->actingAs($this->ownerA, 'merchant')
            ->post("/api/stock-opnames/{$blindId}/import-csv", ['file' => $csvFile], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported_items_count', 1);

        $this->assertSame(
            29.0,
            (float) DB::table('stock_opname_items')->where('stock_opname_id', $blindId)->where('product_variant_id', 1)->value('counted_unit_quantity')
        );
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheets
     */
    private function makeExcelUpload(array $sheets, string $filename = 'import.xlsx'): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        foreach ($sheets as $title => $rows) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle(mb_substr($title, 0, 31));
            foreach ($rows as $rowIdx => $row) {
                foreach ($row as $colIdx => $value) {
                    $sheet->setCellValue([$colIdx + 1, $rowIdx + 1], $value);
                }
            }
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'jeevan_inv_xlsx_');
        $xlsxPath = $tmpPath.'.xlsx';
        @unlink($tmpPath);

        $writer = new Xlsx($spreadsheet);
        $writer->save($xlsxPath);

        return new UploadedFile(
            $xlsxPath,
            $filename,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createUser(int $merchantId, string $email, bool $allBranches, array $permissions, ?string $roleName = null): User
    {
        $id = DB::table('users')->insertGetId([
            'merchant_id' => $merchantId,
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password'),
            'is_all_branches' => $allBranches,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /** @var User $user */
        $user = User::query()->findOrFail($id);

        setPermissionsTeamId($merchantId);
        if ($roleName !== null) {
            $role = Role::query()->firstOrCreate([
                'name' => $roleName,
                'guard_name' => 'merchant',
                'merchant_id' => $merchantId,
            ]);
            $user->assignRole($role);
        }
        foreach ($permissions as $perm) {
            Permission::query()->firstOrCreate([
                'name' => $perm,
                'guard_name' => 'merchant',
            ]);
            $user->givePermissionTo($perm);
        }

        return $user;
    }

    private function seedFixtures(): void
    {
        DB::table('merchants')->insert([
            [
                'id' => 1,
                'name' => 'Merchant A',
                'slug' => 'merchant-a',
                'status' => 'active',
                'timezone' => 'Asia/Jakarta',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Merchant B',
                'slug' => 'merchant-b',
                'status' => 'active',
                'timezone' => 'Asia/Jakarta',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('modules')->insert([
            ['id' => 1, 'code' => 'inventory', 'name' => 'Inventory', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('merchant_modules')->insert([
            ['merchant_id' => 1, 'module_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => 2, 'module_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang 1', 'code' => 'CBG-1', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang 2', 'code' => 'CBG-2', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Cabang B1', 'code' => 'CBG-B1', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Gudang A1', 'code' => 'WH-A1', 'type' => 'storage', 'is_system_outlet' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Gudang A2', 'code' => 'WH-A2', 'type' => 'storage', 'is_system_outlet' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Gudang B1', 'code' => 'WH-B1', 'type' => 'storage', 'is_system_outlet' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 2, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 2, 'branch_id' => 3, 'warehouse_id' => 3, 'is_primary' => true, 'is_active' => true],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true],
            ['id' => 2, 'merchant_id' => null, 'name' => 'Dus', 'code' => 'DUS', 'is_active' => true],
        ]);

        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Produk A1', 'type' => 'product', 'track_stock' => true, 'track_expiry' => false, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Produk Batch', 'type' => 'product', 'track_stock' => true, 'track_expiry' => true, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Produk B1', 'type' => 'product', 'track_stock' => true, 'track_expiry' => false, 'is_active' => true],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Default', 'sku' => 'SKU-A1', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'name' => 'Default', 'sku' => 'SKU-A2-BATCH', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 2, 'product_id' => 3, 'name' => 'Default', 'sku' => 'SKU-B1', 'is_active' => true],
        ]);

        DB::table('product_variant_units')->insert([
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 10000, 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 2, 'is_base' => false, 'conversion_value' => 12, 'cost' => 120000, 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 2, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 5000, 'is_active' => true],
            ['merchant_id' => 2, 'product_variant_id' => 3, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 8000, 'is_active' => true],
        ]);

        DB::table('product_unit_conversions')->insert([
            ['merchant_id' => 1, 'product_id' => 1, 'unit_id' => 1, 'conversion_value' => 1],
            ['merchant_id' => 1, 'product_id' => 1, 'unit_id' => 2, 'conversion_value' => 12],
            ['merchant_id' => 1, 'product_id' => 2, 'unit_id' => 1, 'conversion_value' => 1],
            ['merchant_id' => 2, 'product_id' => 3, 'unit_id' => 1, 'conversion_value' => 1],
        ]);

        $this->ownerA = $this->createUser(1, 'owner@a.test', true, [], 'owner');
        $this->ownerB = $this->createUser(2, 'owner@b.test', true, [], 'owner');
        setPermissionsTeamId(1);
    }

    private function createSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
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
            $table->string('email');
            $table->string('password');
            $table->boolean('is_all_branches')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('merchant_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('module_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('current_period_end')->nullable();
            $table->timestamps();
        });

        Schema::create('plan_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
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

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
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
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('track_stock')->default(true);
            $table->boolean('track_expiry')->default(false);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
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
            $table->decimal('conversion_value', 15, 4);
        });

        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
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
            $table->decimal('quantity', 15, 4);
            $table->decimal('quantity_before', 15, 4);
            $table->decimal('quantity_after', 15, 4);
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
            $table->string('batch_number', 80)->nullable();
            $table->date('expiry_date');
            $table->decimal('qty_received', 15, 4)->default(0);
            $table->decimal('qty_remaining', 15, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->string('source_type', 100)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->unique(['product_variant_id', 'warehouse_id', 'expiry_date']);
        });

        Schema::create('stock_mutation_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('stock_mutation_id');
            $table->unsignedBigInteger('stock_batch_id');
            $table->decimal('quantity', 15, 4);
            $table->timestamps();
        });

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number');
            $table->unsignedBigInteger('warehouse_id');
            $table->date('adjustment_date');
            $table->string('reason');
            $table->string('adjustment_mode')->default('delta');
            $table->string('status')->default('draft');
            $table->text('notes')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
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
            $table->decimal('unit_quantity', 18, 4);
            $table->decimal('conversion_rate', 18, 6);
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('unit_cost', 18, 4)->nullable();
            $table->decimal('system_quantity', 18, 4)->nullable();
            $table->decimal('counted_quantity', 18, 4)->nullable();
            $table->string('batch_number', 80)->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('notes')->nullable();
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

        $migration = require base_path('Modules/Inventory/database/migrations/2026_12_14_100000_create_stock_opnames_tables.php');
        $migration->up();
    }
}
