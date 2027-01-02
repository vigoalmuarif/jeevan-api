<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Services\DocumentNumberService as InventoryDocumentNumberService;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\MerchantModule;
use Modules\Merchant\Models\Module;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Purchase\Services\PurchaseDocumentNumberService;
use Modules\Sales\Services\SalesDocumentNumberService;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class GeneralAndDocumentSeriesTest extends TestCase
{
    private Module $settingModule;

    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires isolated in-memory SQLite database.');
        }

        $this->createSchema();
        $this->seedPermissionsAndModule();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        $tables = [
            'stock_transfers',
            'sales_transactions',
            'sales_document_sequences',
            'purchase_orders',
            'purchase_document_sequences',
            'document_number_series',
            'role_has_permissions',
            'model_has_roles',
            'model_has_permissions',
            'roles',
            'permissions',
            'merchant_modules',
            'subscriptions',
            'plan_modules',
            'plans',
            'modules',
            'users',
            'merchants',
        ];

        Schema::disableForeignKeyConstraints();
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable()->unique();
            $table->string('name');
            $table->string('slug')->nullable()->unique();
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->text('address')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('timezone')->default('Asia/Jakarta');
            $table->string('currency')->default('IDR');
            $table->string('locale')->default('id');
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_all_branches')->default(true);
            $table->unsignedBigInteger('current_active_branch')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('category')->default('core');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id');
            $table->string('status')->default('active');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamps();
        });

        Schema::create('merchant_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('module_id');
            $table->boolean('is_active')->default(true);
            $table->string('source')->default('plan');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('document_number_series', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_type', 40);
            $table->string('module', 24);
            $table->string('name', 100);
            $table->string('prefix', 16);
            $table->string('separator', 4)->default('-');
            $table->string('date_format', 16)->default('Ymd');
            $table->string('reset_period', 16)->default('daily');
            $table->unsignedTinyInteger('padding_length')->default(6);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['merchant_id', 'document_type'], 'doc_series_merchant_type_unique');
        });

        Schema::create('purchase_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_type');
            $table->string('period_key');
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->timestamps();
            $table->unique(['merchant_id', 'document_type', 'period_key'], 'pds_unique');
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number');
            $table->timestamps();
        });

        Schema::create('sales_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('doc_type');
            $table->string('period');
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();
            $table->unique(['merchant_id', 'doc_type', 'period'], 'sds_unique');
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('transaction_number');
            $table->timestamps();
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number');
            $table->timestamps();
        });
    }

    private function seedPermissionsAndModule(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->settingModule = Module::create([
            'code' => 'setting',
            'name' => 'Settings',
            'category' => 'core',
            'is_active' => true,
        ]);

        foreach (['core.setting.view', 'core.setting.update'] as $perm) {
            Permission::create([
                'name' => $perm,
                'guard_name' => 'merchant',
            ]);
        }
    }

    private function createMerchantWithUser(string $roleName = 'owner', bool $enableSettingModule = true): array
    {
        $suffix = Str::lower(Str::random(6));
        $merchant = Merchant::create([
            'code' => 'M-'.strtoupper($suffix),
            'name' => 'Merchant '.$suffix,
            'slug' => 'merchant-'.$suffix,
            'email' => "merchant-{$suffix}@example.test",
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
            'currency' => 'IDR',
            'locale' => 'id',
            'metadata' => [
                'inventory' => ['allow_negative_stock' => true],
            ],
        ]);

        if ($enableSettingModule) {
            MerchantModule::create([
                'merchant_id' => $merchant->id,
                'module_id' => $this->settingModule->id,
                'is_active' => true,
                'activated_at' => now(),
            ]);
        }

        Cache::flush();

        $user = User::create([
            'merchant_id' => $merchant->id,
            'name' => 'User '.$suffix,
            'email' => "user-{$suffix}@example.test",
            'password' => Hash::make('password'),
            'is_active' => true,
            'is_all_branches' => true,
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($merchant->id);
        $role = Role::create([
            'merchant_id' => $merchant->id,
            'name' => $roleName,
            'guard_name' => 'merchant',
        ]);

        if ($roleName === 'owner') {
            $role->givePermissionTo(['core.setting.view', 'core.setting.update']);
        }
        $user->assignRole($role);

        return [$merchant, $user];
    }

    public function test_general_settings_and_document_series_enforce_auth_and_permissions(): void
    {
        $this->getJson('/api/settings/general')->assertStatus(401);
        $this->getJson('/api/document-series')->assertStatus(401);

        [, $staff] = $this->createMerchantWithUser('cashier', true);
        $this->actingAs($staff, 'merchant')->getJson('/api/settings/general')->assertStatus(403);
        $this->actingAs($staff, 'merchant')->getJson('/api/document-series')->assertStatus(403);

        [, $ownerNoModule] = $this->createMerchantWithUser('owner', false);
        $this->actingAs($ownerNoModule, 'merchant')->getJson('/api/settings/general')->assertStatus(403);
        $this->actingAs($ownerNoModule, 'merchant')->getJson('/api/document-series')->assertStatus(403);
    }

    public function test_owner_can_read_and_update_general_settings_preserving_other_metadata(): void
    {
        [$merchant, $owner] = $this->createMerchantWithUser('owner', true);

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/settings/general')
            ->assertOk()
            ->assertJsonPath('data.timezone', 'Asia/Jakarta')
            ->assertJsonPath('data.currency', 'IDR')
            ->assertJsonPath('data.fiscal_year_start_month', 1);

        $this->actingAs($owner, 'merchant')
            ->patchJson('/api/settings/general', [
                'name' => 'Jeevan Roastery HQ',
                'legal_name' => 'PT Jeevan Nusantara Sejahtera',
                'tax_number' => '01.234.567.8-901.000',
                'phone' => '081299887766',
                'website' => 'https://jeevan.id',
                'address' => 'Jl. Sudirman No. 12',
                'postal_code' => '10220',
                'timezone' => 'Asia/Makassar',
                'currency' => 'IDR',
                'locale' => 'id',
                'date_format' => 'd/m/Y',
                'fiscal_year_start_month' => 4,
                'currency_decimal_places' => 0,
                'rounding_mode' => 'up',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Jeevan Roastery HQ')
            ->assertJsonPath('data.legal_name', 'PT Jeevan Nusantara Sejahtera')
            ->assertJsonPath('data.timezone', 'Asia/Makassar')
            ->assertJsonPath('data.fiscal_year_start_month', 4)
            ->assertJsonPath('data.rounding_mode', 'up');

        $fresh = $merchant->fresh();
        $this->assertTrue((bool) data_get($fresh->metadata, 'inventory.allow_negative_stock'));
        $this->assertSame('PT Jeevan Nusantara Sejahtera', data_get($fresh->metadata, 'general.legal_name'));

        // Timezone tidak valid ditolak 422
        $this->actingAs($owner, 'merchant')
            ->patchJson('/api/settings/general', ['timezone' => 'Mars/Olympus'])
            ->assertStatus(422);
    }

    public function test_document_series_crud_drives_generators_and_enforces_tenant_isolation(): void
    {
        [$merchantA, $ownerA] = $this->createMerchantWithUser('owner', true);
        [, $ownerB] = $this->createMerchantWithUser('owner', true);

        // GET auto-seeds 15 seri standar (Sales, Purchase, Inventory, Finance)
        $listRes = $this->actingAs($ownerA, 'merchant')
            ->getJson('/api/document-series')
            ->assertOk();

        $seriesList = $listRes->json('data');
        $this->assertCount(15, $seriesList);

        $poSeries = collect($seriesList)->firstWhere('document_type', 'purchase_order');
        $posSeries = collect($seriesList)->firstWhere('document_type', 'sales_transaction');
        $trfSeries = collect($seriesList)->firstWhere('document_type', 'stock_transfer');
        $this->assertNotNull($poSeries);
        $this->assertNotNull($posSeries);
        $this->assertNotNull($trfSeries);

        // Update format PO: POJVN/YYYYMM/0100 (padding 4, next_number 100)
        $this->actingAs($ownerA, 'merchant')
            ->patchJson("/api/document-series/{$poSeries['id']}", [
                'prefix' => 'pojvn',
                'separator' => '/',
                'date_format' => 'Ym',
                'reset_period' => 'monthly',
                'padding_length' => 4,
                'next_number' => 100,
            ])
            ->assertOk()
            ->assertJsonPath('data.prefix', 'POJVN')
            ->assertJsonPath('data.preview_number', 'POJVN/'.now()->format('Ym').'/0100');

        // Update format POS: INV-YYYY-00050 (padding 5, next_number 50)
        $this->actingAs($ownerA, 'merchant')
            ->patchJson("/api/document-series/{$posSeries['id']}", [
                'prefix' => 'INV',
                'separator' => '-',
                'date_format' => 'Y',
                'reset_period' => 'yearly',
                'padding_length' => 5,
                'next_number' => 50,
            ])
            ->assertOk()
            ->assertJsonPath('data.preview_number', 'INV-'.now()->format('Y').'-00050');

        // Update format Stock Transfer: MUT-00010 (date_format none, padding 5, next_number 10)
        $this->actingAs($ownerA, 'merchant')
            ->patchJson("/api/document-series/{$trfSeries['id']}", [
                'prefix' => 'MUT',
                'separator' => '-',
                'date_format' => 'none',
                'reset_period' => 'never',
                'padding_length' => 5,
                'next_number' => 10,
            ])
            ->assertOk()
            ->assertJsonPath('data.preview_number', 'MUT-00010');

        // Verifikasi generator benar-benar mengikuti seri kustom milik Merchant A
        MerchantContext::set($merchantA);
        $generatedPo = DB::transaction(fn () => app(PurchaseDocumentNumberService::class)->generate('purchase_order'));
        $generatedPos = DB::transaction(fn () => app(SalesDocumentNumberService::class)->nextTransactionNumber());
        $generatedTrf = DB::transaction(fn () => app(InventoryDocumentNumberService::class)->nextStockTransferNumber());

        $this->assertSame('POJVN/'.now()->format('Ym').'/0100', $generatedPo);
        $this->assertSame('INV-'.now()->format('Y').'-00050', $generatedPos);
        $this->assertSame('MUT-00010', $generatedTrf);

        // Isolasi tenant: Merchant B tidak boleh mengubah seri milik Merchant A
        $this->actingAs($ownerB, 'merchant')
            ->patchJson("/api/document-series/{$poSeries['id']}", ['prefix' => 'HACK'])
            ->assertNotFound();
    }
}
