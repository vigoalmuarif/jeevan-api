<?php

declare(strict_types=1);

namespace Tests\Feature\Product;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Product\Excel\BulkPriceWorkbookExport;
use Modules\User\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BulkPriceExcelImportTest extends TestCase
{
    private User $ownerA;

    private User $viewerA;

    private User $noPermA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();
        Cache::flush();
        auth('merchant')->logout();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires isolated in-memory SQLite database.');
        }

        $this->createSchema();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        auth('merchant')->logout();
        MerchantContext::clear();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    public function test_bulk_price_import_endpoints_enforce_auth_permissions_and_cross_merchant_isolation(): void
    {
        $this->getJson('/api/price-lists/import/template')->assertUnauthorized();
        $this->getJson('/api/price-lists/import/export')->assertUnauthorized();
        $this->postJson('/api/price-lists/import/preview', [])->assertUnauthorized();

        $this->actingAs($this->noPermA, 'merchant')
            ->getJson('/api/price-lists/import/export')
            ->assertForbidden();

        // Viewer (product.view) boleh export, tetapi 403 untuk template / preview / import
        $this->actingAs($this->viewerA, 'merchant')
            ->get('/api/price-lists/import/export')
            ->assertOk();

        $this->actingAs($this->viewerA, 'merchant')
            ->getJson('/api/price-lists/import/template')
            ->assertForbidden();

        $file = $this->makeExcelUpload([
            BulkPriceWorkbookExport::SHEET_PRICES => [
                BulkPriceWorkbookExport::HEADERS,
                ['SKU-A1', 'PCS', 9000, 15000, '', '', 1, 'fixed', ''],
            ],
        ]);
        $this->actingAs($this->viewerA, 'merchant')
            ->post('/api/price-lists/import/preview', ['file' => $file], ['Accept' => 'application/json'])
            ->assertForbidden();

        // Cross-merchant scoped export ?price_list_id=2 (milik Merchant B) -> 404
        $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/price-lists/import/export?price_list_id=2')
            ->assertNotFound();

        // Cross-merchant SKU, price_list_code, branch_code ditolak saat validasi
        $crossFile = $this->makeExcelUpload([
            BulkPriceWorkbookExport::SHEET_PRICES => [
                BulkPriceWorkbookExport::HEADERS,
                ['SKU-B1', 'PCS', 5000, 8000, '', '', 1, 'fixed', ''],
                ['SKU-A1', 'PCS', '', '', 'PL-B', '', 1, 'fixed', 20000],
                ['SKU-A1', 'PCS', '', '', '', 'CBG-B1', 1, 'fixed', 20000],
            ],
        ]);
        $res = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/price-lists/import/preview', ['file' => $crossFile], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', false);
        $this->assertSame(3, $res->json('data.errors_total'));
    }

    public function test_bulk_price_validations_margin_cap_empty_values_and_duplicates(): void
    {
        $invalidFile = $this->makeExcelUpload([
            BulkPriceWorkbookExport::SHEET_PRICES => [
                BulkPriceWorkbookExport::HEADERS,
                ['SKU-A1', 'PCS', '', '', 'GOFOOD', '', 1, 'margin', 10500], // margin > 10000
                ['SKU-A1', 'PCS', '', '', 'GOFOOD', '', 1, 'fixed', ''], // tidak ada perubahan sama sekali
                ['SKU-A1', 'PCS', '', '', 'GOFOOD', 'CBG-A1', 5, 'fixed', 14000],
                ['SKU-A1', 'PCS', '', '', 'GOFOOD', 'CBG-A1', 5, 'fixed', 13500], // duplikat tuple
            ],
        ]);

        $res = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/price-lists/import/preview', ['file' => $invalidFile], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', false);

        $messages = implode(' | ', array_column($res->json('data.errors'), 'message'));
        $this->assertStringContainsString('maksimal 10000%', $messages);
        $this->assertStringContainsString('Minimal salah satu kolom', $messages);
        $this->assertStringContainsString('Duplikasi aturan harga', $messages);
    }

    public function test_bulk_price_template_update_base_and_upsert_rules_and_scoped_export(): void
    {
        // 1. Template 2-sheet tanpa bocor data Merchant B
        $tplRes = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/price-lists/import/template')
            ->assertOk();
        $tplBook = IOFactory::load($tplRes->baseResponse->getFile()->getPathname());
        $this->assertSame([
            BulkPriceWorkbookExport::SHEET_PRICES,
            BulkPriceWorkbookExport::SHEET_REFERENCE,
        ], $tplBook->getSheetNames());
        $refJson = (string) json_encode($tplBook->getSheetByName(BulkPriceWorkbookExport::SHEET_REFERENCE)->toArray());
        $this->assertStringContainsString('GOFOOD', $refJson);
        $this->assertStringContainsString('CBG-A1', $refJson);
        $this->assertStringNotContainsString('PL-B', $refJson);
        $this->assertStringNotContainsString('SKU-B1', $refJson);

        // 2. Preview & Import: update HPP + harga dasar sekaligus buat 2 aturan harga (GoFood & Grosir min_qty 10)
        $uploadFactory = fn () => $this->makeExcelUpload([
            BulkPriceWorkbookExport::SHEET_PRICES => [
                BulkPriceWorkbookExport::HEADERS,
                ['SKU-A1', 'PCS', 9500, 16000, 'GOFOOD', '', 1, 'fixed', 20000],
                ['SKU-A1', 'PCS', '', '', '', 'CBG-A1', 10, 'fixed', 14500],
            ],
        ]);

        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/price-lists/import/preview', ['file' => $uploadFactory()], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.summary.base_prices_updated', 1)
            ->assertJsonPath('data.summary.new_records', 2)
            ->assertJsonPath('data.summary.updated_records', 0);

        // Dry-run belum mengubah DB
        $this->assertSame(15000.0, (float) DB::table('product_variant_units')->where('id', 1)->value('default_price'));
        $this->assertSame(0, DB::table('product_prices')->where('merchant_id', 1)->count());

        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/price-lists/import', ['file' => $uploadFactory()], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.summary.base_prices_updated', 1)
            ->assertJsonPath('data.summary.rules_created', 2);

        $vu = DB::table('product_variant_units')->where('id', 1)->first();
        $this->assertSame(9500.0, (float) $vu->cost);
        $this->assertSame(16000.0, (float) $vu->default_price);
        $this->assertDatabaseHas('product_prices', [
            'merchant_id' => 1,
            'product_variant_unit_id' => 1,
            'price_list_id' => 1,
            'branch_id' => null,
            'pricing_mode' => 'fixed',
            'price' => 20000,
        ]);
        $this->assertDatabaseHas('product_prices', [
            'merchant_id' => 1,
            'product_variant_unit_id' => 1,
            'price_list_id' => null,
            'branch_id' => 1,
            'min_qty' => 10,
            'price' => 14500,
        ]);

        // 3. Upsert ulang: update harga GoFood dari 20000 -> 21500 tanpa menduplikasi row
        $updateFile = $this->makeExcelUpload([
            BulkPriceWorkbookExport::SHEET_PRICES => [
                BulkPriceWorkbookExport::HEADERS,
                ['SKU-A1', 'PCS', '', '', 'GOFOOD', '', 1, 'fixed', 21500],
            ],
        ]);
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/price-lists/import', ['file' => $updateFile], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.summary.rules_updated', 1)
            ->assertJsonPath('data.summary.rules_created', 0);

        $this->assertSame(2, DB::table('product_prices')->where('merchant_id', 1)->count());
        $this->assertSame(
            21500.0,
            (float) DB::table('product_prices')->where('merchant_id', 1)->where('price_list_id', 1)->value('price')
        );

        // 4. Scoped Export ?price_list_id=1 -> hanya membawa rule GOFOOD (bukan rule CBG-A1) + sanitasi formula
        DB::table('products')->where('id', 1)->update(['name' => '=SUM(1,2)']);
        $expRes = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/price-lists/import/export?price_list_id=1')
            ->assertOk();
        $expBook = IOFactory::load($expRes->baseResponse->getFile()->getPathname());
        $expRows = array_values(array_filter(
            array_slice($expBook->getSheetByName(BulkPriceWorkbookExport::SHEET_PRICES)->toArray(), 1),
            static fn (array $r): bool => trim((string) ($r[0] ?? '')) !== '',
        ));
        $this->assertCount(1, $expRows);
        $this->assertSame('GOFOOD', $expRows[0][4]);
        $this->assertSame(21500, (int) $expRows[0][8]);
        $refExportJson = (string) json_encode($expBook->getSheetByName(BulkPriceWorkbookExport::SHEET_REFERENCE)->toArray());
        $this->assertStringContainsString("'=SUM(1,2)", $refExportJson);
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheets
     */
    private function makeExcelUpload(array $sheets, string $filename = 'prices.xlsx'): UploadedFile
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

        $tmpPath = tempnam(sys_get_temp_dir(), 'jeevan_price_xlsx_');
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
    private function createUser(int $merchantId, string $email, array $permissions, ?string $roleName = null): User
    {
        $id = DB::table('users')->insertGetId([
            'merchant_id' => $merchantId,
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password'),
            'is_all_branches' => true,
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
            ['id' => 1, 'name' => 'Merchant A', 'slug' => 'merchant-a', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Merchant B', 'slug' => 'merchant-b', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang A1', 'code' => 'CBG-A1', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Cabang B1', 'code' => 'CBG-B1', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('price_lists')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'GoFood', 'code' => 'GOFOOD', 'default_markup_percent' => 20, 'is_default' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Price List B', 'code' => 'PL-B', 'default_markup_percent' => 10, 'is_default' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true],
        ]);

        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Kopi Susu', 'type' => 'product', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Produk B', 'type' => 'product', 'is_active' => true],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Regular', 'sku' => 'SKU-A1', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'product_id' => 2, 'name' => 'Default', 'sku' => 'SKU-B1', 'is_active' => true],
        ]);

        DB::table('product_variant_units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 8000, 'default_price' => 15000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 2, 'product_variant_id' => 2, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 5000, 'default_price' => 10000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->ownerA = $this->createUser(1, 'owner@a.test', [], 'owner');
        $this->viewerA = $this->createUser(1, 'viewer@a.test', ['product.view']);
        $this->noPermA = $this->createUser(1, 'noperm@a.test', []);
        $this->ownerB = $this->createUser(2, 'owner@b.test', [], 'owner');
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
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamps();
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

        Schema::create('price_lists', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->text('description')->nullable();
            $table->decimal('default_markup_percent', 8, 2)->nullable();
            $table->unsignedInteger('rounding_unit')->nullable();
            $table->string('rounding_mode', 20)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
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
            $table->decimal('cost', 18, 2)->default(0);
            $table->decimal('default_price', 18, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->decimal('min_qty', 15, 4)->default(1);
            $table->string('pricing_mode', 20)->default('fixed');
            $table->decimal('price', 18, 2);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
