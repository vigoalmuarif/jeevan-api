<?php

declare(strict_types=1);

namespace Tests\Feature\Product;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Product\Excel\RecipeWorkbookExport;
use Modules\User\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProductRecipeExcelImportTest extends TestCase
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

    public function test_recipe_import_endpoints_enforce_auth_and_permissions(): void
    {
        $this->getJson('/api/recipes/import/template')->assertUnauthorized();
        $this->getJson('/api/recipes/import/export')->assertUnauthorized();
        $this->postJson('/api/recipes/import/preview', [])->assertUnauthorized();

        $this->actingAs($this->noPermA, 'merchant')
            ->getJson('/api/recipes/import/export')
            ->assertForbidden();

        // Viewer (product.view) boleh export, tetapi ditolak 403 saat template / preview / import
        $this->actingAs($this->viewerA, 'merchant')
            ->get('/api/recipes/import/export')
            ->assertOk();

        $this->actingAs($this->viewerA, 'merchant')
            ->getJson('/api/recipes/import/template')
            ->assertForbidden();

        $file = $this->makeExcelUpload([
            RecipeWorkbookExport::SHEET_RECIPES => [
                RecipeWorkbookExport::HEADERS,
                ['MENU-LATTE', 1, 'YA', 'BHN-KOPI', 'GR', 18, 0, '', ''],
            ],
        ]);
        $this->actingAs($this->viewerA, 'merchant')
            ->post('/api/recipes/import/preview', ['file' => $file], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_recipe_import_validations_self_ref_circular_bom_and_cross_merchant(): void
    {
        // 1. Self-reference, circular sub-recipe (SEMI-A -> SEMI-B -> SEMI-A), dan SKU lintas merchant
        $invalidFile = $this->makeExcelUpload([
            RecipeWorkbookExport::SHEET_RECIPES => [
                RecipeWorkbookExport::HEADERS,
                ['MENU-LATTE', 1, 'YA', 'MENU-LATTE', 'PCS', 1, 0, '', ''], // self-ref
                ['SEMI-A', 1, 'YA', 'SEMI-B', 'ML', 100, 0, '', ''], // cycle A -> B
                ['SEMI-B', 1, 'YA', 'SEMI-A', 'ML', 50, 0, '', ''], // cycle B -> A
                ['MENU-LATTE', 1, 'YA', 'BHN-B1', 'GR', 10, 0, '', ''], // milik Merchant B
            ],
        ]);

        $res = $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/recipes/import/preview', ['file' => $invalidFile], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', false);

        $messages = implode(' | ', array_column($res->json('data.errors'), 'message'));
        $this->assertStringContainsString('dirinya sendiri', $messages);
        $this->assertStringContainsString('circular BOM', $messages);
        $this->assertStringContainsString('BHN-B1', $messages);
    }

    public function test_recipe_template_import_create_only_and_round_trip_export(): void
    {
        // 1. Download template -> 2 sheets, tanpa bocor SKU Merchant B
        $tplRes = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/recipes/import/template')
            ->assertOk();
        $tplBook = IOFactory::load($tplRes->baseResponse->getFile()->getPathname());
        $this->assertSame([
            RecipeWorkbookExport::SHEET_RECIPES,
            RecipeWorkbookExport::SHEET_REFERENCE,
        ], $tplBook->getSheetNames());
        $refJson = (string) json_encode($tplBook->getSheetByName(RecipeWorkbookExport::SHEET_REFERENCE)->toArray());
        $this->assertStringContainsString('MENU-LATTE', $refJson);
        $this->assertStringContainsString('BHN-KOPI', $refJson);
        $this->assertStringNotContainsString('BHN-B1', $refJson);

        // 2. Preview & Import resep multi-bahan (kopi + susu) dengan catatan mengandung formula
        $uploadFactory = fn () => $this->makeExcelUpload([
            RecipeWorkbookExport::SHEET_RECIPES => [
                RecipeWorkbookExport::HEADERS,
                ['MENU-LATTE', 1, 'YA', 'BHN-KOPI', 'GR', 18, 5, 'Double shot', '=CMD|SOP'],
                ['MENU-LATTE', 1, 'YA', 'BHN-SUSU', 'ML', 180, 2.5, 'Steam 65C', ''],
            ],
        ]);

        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/recipes/import/preview', ['file' => $uploadFactory()], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.summary.total_recipes', 1)
            ->assertJsonPath('data.summary.new_records', 1)
            ->assertJsonPath('data.summary.valid_items', 2);

        // Dry-run belum menulis DB
        $this->assertSame(0, DB::table('product_recipes')->where('merchant_id', 1)->count());

        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/recipes/import', ['file' => $uploadFactory()], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.summary.created_recipes', 1)
            ->assertJsonPath('data.summary.saved_items', 2);

        $recipe = DB::table('product_recipes')->where('merchant_id', 1)->where('product_variant_id', 1)->first();
        $this->assertNotNull($recipe);
        $this->assertSame(2, DB::table('product_recipe_items')->where('product_recipe_id', $recipe->id)->count());

        // 3. Mode create_only menolak menu yang sudah memiliki resep aktif
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/recipes/import/preview', ['file' => $uploadFactory(), 'mode' => 'create_only'], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', false);

        // 4. Round-trip export -> cek sanitasi formula & isi 2 baris bahan
        $expRes = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/recipes/import/export')
            ->assertOk();
        $expBook = IOFactory::load($expRes->baseResponse->getFile()->getPathname());
        $expRows = array_values(array_filter(
            array_slice($expBook->getSheetByName(RecipeWorkbookExport::SHEET_RECIPES)->toArray(), 1),
            static fn (array $r): bool => trim((string) ($r[0] ?? '')) !== '',
        ));
        $this->assertCount(2, $expRows);
        $this->assertSame("'=CMD|SOP", $expRows[0][8]);

        // 5. Upsert mengubah takaran kopi dari 18g -> 20g dan menghapus susu (replace items per menu)
        $updateFile = $this->makeExcelUpload([
            RecipeWorkbookExport::SHEET_RECIPES => [
                RecipeWorkbookExport::HEADERS,
                ['MENU-LATTE', 1, 'YA', 'BHN-KOPI', 'GR', 20, 0, 'Espresso only', 'Updated'],
            ],
        ]);
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/recipes/import', ['file' => $updateFile, 'mode' => 'upsert'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.summary.updated_recipes', 1)
            ->assertJsonPath('data.summary.saved_items', 1);

        $updatedItems = DB::table('product_recipe_items')->where('product_recipe_id', $recipe->id)->get();
        $this->assertCount(1, $updatedItems);
        $this->assertSame(20.0, (float) $updatedItems[0]->quantity);
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheets
     */
    private function makeExcelUpload(array $sheets, string $filename = 'recipes.xlsx'): UploadedFile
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

        $tmpPath = tempnam(sys_get_temp_dir(), 'jeevan_recipe_xlsx_');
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
            ['id' => 1, 'name' => 'Kafe A', 'slug' => 'kafe-a', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Kafe B', 'slug' => 'kafe-b', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true],
            ['id' => 2, 'merchant_id' => null, 'name' => 'Gram', 'code' => 'GR', 'is_active' => true],
            ['id' => 3, 'merchant_id' => null, 'name' => 'Mililiter', 'code' => 'ML', 'is_active' => true],
        ]);

        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Caffe Latte', 'type' => 'product', 'can_be_sold' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Biji Kopi Espresso', 'type' => 'raw_material', 'can_be_sold' => false, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Susu Fresh Milk', 'type' => 'raw_material', 'can_be_sold' => false, 'is_active' => true],
            ['id' => 4, 'merchant_id' => 1, 'name' => 'Sirup A', 'type' => 'semi_finished', 'can_be_sold' => false, 'is_active' => true],
            ['id' => 5, 'merchant_id' => 1, 'name' => 'Sirup B', 'type' => 'semi_finished', 'can_be_sold' => false, 'is_active' => true],
            ['id' => 6, 'merchant_id' => 2, 'name' => 'Bahan Merchant B', 'type' => 'raw_material', 'can_be_sold' => false, 'is_active' => true],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Regular', 'sku' => 'MENU-LATTE', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'name' => 'Default', 'sku' => 'BHN-KOPI', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'product_id' => 3, 'name' => 'Default', 'sku' => 'BHN-SUSU', 'is_active' => true],
            ['id' => 4, 'merchant_id' => 1, 'product_id' => 4, 'name' => 'Default', 'sku' => 'SEMI-A', 'is_active' => true],
            ['id' => 5, 'merchant_id' => 1, 'product_id' => 5, 'name' => 'Default', 'sku' => 'SEMI-B', 'is_active' => true],
            ['id' => 6, 'merchant_id' => 2, 'product_id' => 6, 'name' => 'Default', 'sku' => 'BHN-B1', 'is_active' => true],
        ]);

        DB::table('product_variant_units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_variant_id' => 2, 'unit_id' => 2, 'is_base' => true, 'conversion_value' => 1, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'product_variant_id' => 3, 'unit_id' => 3, 'is_base' => true, 'conversion_value' => 1, 'is_active' => true],
            ['id' => 4, 'merchant_id' => 1, 'product_variant_id' => 4, 'unit_id' => 3, 'is_base' => true, 'conversion_value' => 1, 'is_active' => true],
            ['id' => 5, 'merchant_id' => 1, 'product_variant_id' => 5, 'unit_id' => 3, 'is_base' => true, 'conversion_value' => 1, 'is_active' => true],
            ['id' => 6, 'merchant_id' => 2, 'product_variant_id' => 6, 'unit_id' => 2, 'is_base' => true, 'conversion_value' => 1, 'is_active' => true],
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
            $table->boolean('can_be_sold')->default(true);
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
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('modifier_options', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
        });

        $migration = require base_path('Modules/Product/database/migrations/2026_11_28_030000_create_product_recipes_tables.php');
        $migration->up();
    }
}
