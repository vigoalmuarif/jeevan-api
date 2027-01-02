<?php

declare(strict_types=1);

namespace Tests\Feature\Partner;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Partner\Excel\PartnerExcelHelper;
use Modules\User\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PartnerExcelImportTest extends TestCase
{
    private User $ownerA;

    private User $staffCreateOnlyA;

    private User $staffNoPermA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();
        Cache::flush();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires isolated in-memory SQLite database.');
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

    public function test_partner_import_endpoints_enforce_auth_and_permissions(): void
    {
        $this->getJson('/api/partner/suppliers/import/template')->assertUnauthorized();
        $this->getJson('/api/partner/customers/import/template')->assertUnauthorized();
        $this->postJson('/api/partner/suppliers/import/preview', [])->assertUnauthorized();
        $this->postJson('/api/partner/customers/import/preview', [])->assertUnauthorized();

        $this->actingAs($this->staffNoPermA, 'merchant')
            ->getJson('/api/partner/suppliers/import/export')
            ->assertForbidden();
        $this->actingAs($this->staffNoPermA, 'merchant')
            ->getJson('/api/partner/customers/import/export')
            ->assertForbidden();

        // Staff create-only ditolak 403 saat memakai mode upsert_by_code
        $supFile = $this->makeExcelUpload([
            PartnerExcelHelper::SHEET_SUPPLIERS => [
                PartnerExcelHelper::SUPPLIER_HEADERS,
                ['SUP-01', 'PT Satu'],
            ],
        ]);
        $this->actingAs($this->staffCreateOnlyA, 'merchant')
            ->post('/api/partner/suppliers/import/preview', ['file' => $supFile, 'mode' => 'upsert_by_code'], ['Accept' => 'application/json'])
            ->assertForbidden();

        $custFile = $this->makeExcelUpload([
            PartnerExcelHelper::SHEET_CUSTOMERS => [
                PartnerExcelHelper::CUSTOMER_HEADERS,
                ['CUST-01', 'Pelanggan Satu'],
            ],
        ]);
        $this->actingAs($this->staffCreateOnlyA, 'merchant')
            ->post('/api/partner/customers/import/preview', ['file' => $custFile, 'mode' => 'upsert_by_code'], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_supplier_and_catalog_import_round_trip_export_and_merchant_isolation(): void
    {
        // 1. Download template 3-sheet milik Merchant A (SKU Merchant B tidak bocor)
        $tplRes = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/partner/suppliers/import/template')
            ->assertOk();
        $tplBook = IOFactory::load($tplRes->baseResponse->getFile()->getPathname());
        $this->assertSame([
            PartnerExcelHelper::SHEET_SUPPLIERS,
            PartnerExcelHelper::SHEET_SUPPLIER_CATALOG,
            PartnerExcelHelper::SHEET_REFERENCE,
        ], $tplBook->getSheetNames());
        $refJson = (string) json_encode($tplBook->getSheetByName(PartnerExcelHelper::SHEET_REFERENCE)->toArray());
        $this->assertStringContainsString('SKU-A-01', $refJson);
        $this->assertStringNotContainsString('SKU-B-01', $refJson);

        // 2. Preview & Import Pemasok + Katalog Pemasok
        $uploadFile = fn () => $this->makeExcelUpload([
            PartnerExcelHelper::SHEET_SUPPLIERS => [
                PartnerExcelHelper::SUPPLIER_HEADERS,
                ['SUP-A1', 'PT Distribusi Prima', 'Budi', '0812345678', 'prima@test.id', '01.234', 'Jl. Sudirman', '12190', 30, 'BCA', 'PT Prima', '987654321', 'YA', 'Catatan'],
            ],
            PartnerExcelHelper::SHEET_SUPPLIER_CATALOG => [
                PartnerExcelHelper::SUPPLIER_CATALOG_HEADERS,
                ['SUP-A1', 'SKU-A-01', 'DIST-001', 4250, 24, 3, 'YA'],
            ],
        ]);

        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/partner/suppliers/import/preview', ['file' => $uploadFile()], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.summary.new_records', 1)
            ->assertJsonPath('data.summary.catalog_items', 1);

        // Dry-run belum menulis ke DB
        $this->assertSame(0, DB::table('suppliers')->where('merchant_id', 1)->count());

        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/partner/suppliers/import', ['file' => $uploadFile()], ['Accept' => 'application/json'])
            ->assertCreated();

        $supplierId = (int) DB::table('suppliers')->where('merchant_id', 1)->where('code', 'SUP-A1')->value('id');
        $this->assertGreaterThan(0, $supplierId);
        $this->assertDatabaseHas('product_supplier', [
            'merchant_id' => 1,
            'supplier_id' => $supplierId,
            'product_id' => 1,
            'supplier_sku' => 'DIST-001',
            'contract_price' => 4250,
            'min_order_qty' => 24,
            'lead_time_days' => 3,
            'is_preferred' => 1,
        ]);

        // 3. Cross-merchant SKU (SKU-B-01 milik Merchant B) wajib ditolak
        $crossFile = $this->makeExcelUpload([
            PartnerExcelHelper::SHEET_SUPPLIERS => [PartnerExcelHelper::SUPPLIER_HEADERS],
            PartnerExcelHelper::SHEET_SUPPLIER_CATALOG => [
                PartnerExcelHelper::SUPPLIER_CATALOG_HEADERS,
                ['SUP-A1', 'SKU-B-01', 'X', 1000, 1, 1, 'TIDAK'],
            ],
        ]);
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/partner/suppliers/import/preview', ['file' => $crossFile, 'mode' => 'upsert_by_code'], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', false);

        // 4. Round-trip Export -> Edit -> Re-Import Upsert
        $expRes = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/partner/suppliers/import/export')
            ->assertOk();
        $expBook = IOFactory::load($expRes->baseResponse->getFile()->getPathname());
        $expBook->getSheetByName(PartnerExcelHelper::SHEET_SUPPLIERS)->setCellValue('B2', 'PT Distribusi Prima Updated');
        $expBook->getSheetByName(PartnerExcelHelper::SHEET_SUPPLIER_CATALOG)->setCellValue('D2', 4500);
        $rtPath = tempnam(sys_get_temp_dir(), 'sup_rt_').'.xlsx';
        (new Xlsx($expBook))->save($rtPath);

        $rtFile = new UploadedFile($rtPath, 'sup-rt.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/partner/suppliers/import', ['file' => $rtFile, 'mode' => 'upsert_by_code'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.summary.updated_records', 1);

        $this->assertDatabaseHas('suppliers', ['id' => $supplierId, 'name' => 'PT Distribusi Prima Updated']);
        $this->assertDatabaseHas('product_supplier', ['supplier_id' => $supplierId, 'contract_price' => 4500]);
    }

    public function test_customer_import_auto_create_groups_round_trip_and_formula_sanitization(): void
    {
        $file = fn () => $this->makeExcelUpload([
            PartnerExcelHelper::SHEET_CUSTOMERS => [
                PartnerExcelHelper::CUSTOMER_HEADERS,
                ['MEM-001', 'Siti Rahma', 'individual', 'VIP Member', '', '0811223344', 'siti@test.id', '', 'Jl. Asia Afrika', '40112', 500000, 14, 'YA', 'Pelanggan loyal'],
                ['MEM-002', '=SUM(1+1)', 'company', 'VIP Member', 'Pak Joko', '0811998877', 'joko@pt.id', '02.345', 'Jl. Gatot Subroto', '12950', 2500000, 30, 'YA', ''],
            ],
        ]);

        // Tanpa auto_create_groups -> ditolak karena grup 'VIP Member' belum ada
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/partner/customers/import/preview', ['file' => $file(), 'auto_create_groups' => false], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.valid', false);

        // Dengan auto_create_groups=true -> lolos & commit
        $this->actingAs($this->ownerA, 'merchant')
            ->post('/api/partner/customers/import', ['file' => $file(), 'auto_create_groups' => true], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.summary.new_records', 2)
            ->assertJsonPath('data.summary.auto_created_groups', 1);

        $this->assertDatabaseHas('customer_groups', ['merchant_id' => 1, 'name' => 'VIP Member']);
        $this->assertDatabaseHas('customers', ['merchant_id' => 1, 'code' => 'MEM-001', 'credit_limit' => 500000]);

        // Export pelanggan memverifikasi sanitasi Formula Injection & isolasi Merchant B
        $expRes = $this->actingAs($this->ownerA, 'merchant')
            ->get('/api/partner/customers/import/export')
            ->assertOk();
        $expBook = IOFactory::load($expRes->baseResponse->getFile()->getPathname());
        $rows = $expBook->getSheetByName(PartnerExcelHelper::SHEET_CUSTOMERS)->toArray();
        $names = array_column($rows, 1);
        $this->assertContains("'=SUM(1+1)", $names);

        // Merchant B tidak melihat data Merchant A
        $expB = $this->actingAs($this->ownerB, 'merchant')
            ->get('/api/partner/customers/import/export')
            ->assertOk();
        $rowsB = IOFactory::load($expB->baseResponse->getFile()->getPathname())
            ->getSheetByName(PartnerExcelHelper::SHEET_CUSTOMERS)
            ->toArray();
        $nonEmptyRowsB = array_values(array_filter($rowsB, static fn (array $r): bool => implode('', array_map('strval', $r)) !== ''));
        $this->assertCount(1, $nonEmptyRowsB); // Hanya header, 0 baris data milik Merchant A
        $this->assertStringNotContainsString('MEM-001', (string) json_encode($rowsB));
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheetsData
     */
    private function makeExcelUpload(array $sheetsData, string $filename = 'partner-test.xlsx'): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $first = true;
        foreach ($sheetsData as $title => $rows) {
            $sheet = $first ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $first = false;
            $sheet->setTitle($title);
            $sheet->fromArray($rows, null, 'A1');
        }
        $tmpPath = tempnam(sys_get_temp_dir(), 'jeevan_partner_').'.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);

        return new UploadedFile($tmpPath, $filename, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function seedFixtures(): void
    {
        $now = now();
        DB::table('plans')->insert(['id' => 1, 'name' => 'Pro', 'code' => 'pro', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Retail A', 'slug' => 'retail-a', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Retail B', 'slug' => 'retail-b', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('subscriptions')->insert([
            ['id' => 1, 'merchant_id' => 1, 'plan_id' => 1, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'plan_id' => 1, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner A', 'email' => 'owner-a@partner.test', 'password' => 'x', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Create Only', 'email' => 'create-a@partner.test', 'password' => 'x', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'No Perm', 'email' => 'noperm-a@partner.test', 'password' => 'x', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 4, 'merchant_id' => 2, 'name' => 'Owner B', 'email' => 'owner-b@partner.test', 'password' => 'x', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->ownerA = User::findOrFail(1);
        $this->staffCreateOnlyA = User::findOrFail(2);
        $this->staffNoPermA = User::findOrFail(3);
        $this->ownerB = User::findOrFail(4);

        foreach ([
            'partner.supplier.view', 'partner.supplier.create', 'partner.supplier.update',
            'partner.customer.view', 'partner.customer.create', 'partner.customer.update',
        ] as $perm) {
            Permission::create(['name' => $perm, 'guard_name' => 'merchant']);
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $roleA = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $this->ownerA->assignRole($roleA);
        $this->staffCreateOnlyA->givePermissionTo(['partner.supplier.create', 'partner.customer.create']);

        app(PermissionRegistrar::class)->setPermissionsTeamId(2);
        $roleB = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 2]);
        $this->ownerB->assignRole($roleB);

        // Seed 1 produk per merchant untuk pengujian Katalog Pemasok
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'type' => 'product', 'name' => 'Produk A', 'slug' => 'produk-a', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'type' => 'product', 'name' => 'Produk B', 'slug' => 'produk-b', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'sku' => 'SKU-A-01', 'is_default' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'product_id' => 2, 'sku' => 'SKU-B-01', 'is_default' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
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
        Schema::create('merchants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id');
            $table->string('status')->default('active');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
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
            $table->primary(['merchant_id', 'permission_id', 'model_id', 'model_type'], 'mhp_pk');
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
            $table->primary(['merchant_id', 'role_id', 'model_id', 'model_type'], 'mhr_pk');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code', 30);
            $table->string('name', 150);
            $table->string('contact_person', 150)->nullable();
            $table->string('phone', 25)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('tax_id', 30)->nullable();
            $table->text('address')->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->unsignedSmallInteger('payment_term_days')->default(0);
            $table->string('bank_name', 100)->nullable();
            $table->string('bank_account_name', 150)->nullable();
            $table->string('bank_account_number', 50)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('customer_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name', 100);
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('customer_group_id')->nullable();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->string('type', 20)->default('individual');
            $table->string('contact_person', 150)->nullable();
            $table->string('phone', 25)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('tax_id', 30)->nullable();
            $table->text('address')->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->decimal('credit_limit', 18, 2)->default(0);
            $table->unsignedSmallInteger('payment_term_days')->default(0);
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('type')->default('product');
            $table->string('name');
            $table->string('slug');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('sku');
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_supplier', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('supplier_sku', 100)->nullable();
            $table->decimal('contract_price', 18, 4)->nullable();
            $table->decimal('min_order_qty', 15, 4)->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->boolean('is_preferred')->default(false);
            $table->timestamps();
        });
    }
}
