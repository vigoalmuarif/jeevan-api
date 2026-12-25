<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\Tax;
use Modules\Core\Services\TaxService;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\MerchantModule;
use Modules\Merchant\Models\Module;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\ProductVariantUnit;
use Modules\Product\Models\Unit;
use Modules\Product\Services\ProductService;
use Modules\Sales\Services\SalesTransactionService;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class TaxMasterTest extends TestCase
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
            'sales_payments',
            'sales_transaction_items',
            'sales_transactions',
            'sales_document_sequences',
            'cashier_shifts',
            'stock_mutations',
            'warehouse_stocks',
            'branch_warehouses',
            'warehouses',
            'branch_active_products',
            'product_prices',
            'product_variant_images',
            'product_images',
            'product_supplier',
            'product_categories',
            'product_variant_units',
            'product_unit_conversions',
            'product_variants',
            'products',
            'suppliers',
            'categories',
            'brands',
            'units',
            'taxes',
            'model_has_permissions',
            'model_has_roles',
            'role_has_permissions',
            'permissions',
            'roles',
            'user_branches',
            'branches',
            'merchant_modules',
            'plan_modules',
            'subscriptions',
            'plans',
            'modules',
            'users',
            'merchants',
        ];

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('ulid')->nullable()->unique();
            $table->string('name');
            $table->string('industry_package_code')->nullable();
            $table->string('slug')->nullable()->unique();
            $table->string('email')->nullable();
            $table->string('currency')->default('IDR');
            $table->string('timezone')->default('Asia/Jakarta');
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->string('username')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_owner')->default(false);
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

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('slug')->nullable();
            $table->unsignedBigInteger('primary_warehouse_id')->nullable();
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name')->default('merchant');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('merchant');
            $table->string('group')->nullable();
            $table->string('display_name')->nullable();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('merchant_id')->default(1);
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('merchant_id')->default(1);
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('taxes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code', 32);
            $table->string('name', 100);
            $table->decimal('rate', 5, 2);
            $table->string('type', 20)->default('exclusive');
            $table->string('scope', 20)->default('both');
            $table->boolean('is_default_sales')->default(false);
            $table->boolean('is_default_purchase')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['merchant_id', 'code'], 'taxes_merchant_code_unique');
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('product_supplier', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->timestamps();
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('product_variant_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('type')->default('product');
            $table->string('name');
            $table->string('slug')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->boolean('track_stock')->default(true);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('can_be_purchased')->default(true);
            $table->boolean('is_taxable')->default(false);
            $table->unsignedBigInteger('tax_id')->nullable();
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->decimal('min_stock', 15, 4)->nullable();
            $table->decimal('weight', 15, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('sku');
            $table->string('name')->nullable();
            $table->boolean('is_default')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(true);
            $table->string('barcode')->nullable();
            $table->decimal('cost', 15, 2)->default(0);
            $table->decimal('default_price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->decimal('min_qty', 15, 4)->default(1);
            $table->decimal('price', 15, 2);
            $table->string('pricing_mode')->default('fixed');
            $table->string('reason')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branch_active_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->timestamps();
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
            $table->timestamps();
        });

        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('avg_cost', 15, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type', 50);
            $table->decimal('quantity', 15, 4);
            $table->decimal('before_quantity', 15, 4)->default(0);
            $table->decimal('after_quantity', 15, 4)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('avg_cost_before', 15, 4)->default(0);
            $table->decimal('avg_cost_after', 15, 4)->default(0);
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->string('shift_number', 50);
            $table->string('status', 20)->default('open');
            $table->decimal('opening_cash', 15, 2)->default(0);
            $table->decimal('expected_cash', 15, 2)->nullable();
            $table->decimal('actual_cash', 15, 2)->nullable();
            $table->decimal('variance', 15, 2)->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('doc_type', 30);
            $table->string('period', 20);
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();
            $table->unique(['merchant_id', 'doc_type', 'period'], 'sales_doc_seq_unique');
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('transaction_number', 50);
            $table->string('idempotency_key', 100)->nullable();
            $table->string('status', 20)->default('completed');
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->string('discount_type', 20)->default('none');
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->decimal('change_amount', 15, 2)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->string('hold_label', 100)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->string('product_name', 255);
            $table->string('variant_name', 255)->nullable();
            $table->string('sku', 100)->nullable();
            $table->string('unit_name', 100);
            $table->string('unit_code', 50)->nullable();
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->decimal('quantity', 15, 4);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->string('discount_type', 20)->default('none');
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->string('payment_method', 30);
            $table->decimal('amount', 15, 2);
            $table->string('reference_number', 100)->nullable();
            $table->timestamp('paid_at');
            $table->timestamps();
        });
    }

    private function seedPermissionsAndModule(): void
    {
        $this->settingModule = Module::create([
            'code' => 'setting',
            'name' => 'Setting',
            'category' => 'core',
            'is_active' => true,
        ]);

        Permission::create(['name' => 'core.setting.view', 'guard_name' => 'merchant', 'group' => 'setting', 'display_name' => 'Lihat Pengaturan']);
        Permission::create(['name' => 'core.setting.update', 'guard_name' => 'merchant', 'group' => 'setting', 'display_name' => 'Edit Pengaturan']);
    }

    private function createMerchantWithOwner(string $name, ?string $industryPackageCode = 'retail'): array
    {
        $merchant = Merchant::create([
            'ulid' => (string) Str::ulid(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'industry_package_code' => $industryPackageCode,
            'status' => 'active',
        ]);

        MerchantModule::create([
            'merchant_id' => $merchant->id,
            'module_id' => $this->settingModule->id,
            'is_active' => true,
            'source' => 'plan',
        ]);
        Cache::forget("merchant:{$merchant->id}:entitlements");

        app(PermissionRegistrar::class)->setPermissionsTeamId($merchant->id);

        $ownerRole = Role::create([
            'merchant_id' => $merchant->id,
            'name' => 'owner',
            'guard_name' => 'merchant',
        ]);

        $owner = User::create([
            'merchant_id' => $merchant->id,
            'name' => "Owner {$name}",
            'username' => 'owner_'.Str::lower(Str::random(6)),
            'email' => Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('password123'),
            'is_active' => true,
            'is_owner' => true,
        ]);

        $owner->assignRole($ownerRole);

        return [$merchant, $owner];
    }

    public function test_tax_crud_validation_defaults_and_seed_defaults(): void
    {
        [$merchant, $owner] = $this->createMerchantWithOwner('Toko Retail', 'retail');

        // Seed defaults (idempotent)
        $seedRes = $this->actingAs($owner, 'merchant')->postJson('/api/taxes/seed-defaults');
        $seedRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(3, 'data');

        // Calling seed-defaults again should not create duplicates
        $this->actingAs($owner, 'merchant')->postJson('/api/taxes/seed-defaults')->assertStatus(200);
        $this->assertSame(3, Tax::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->count());

        // Retail defaults: PPN-11 is default sales & purchase
        $ppn = Tax::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->where('code', 'PPN-11')->firstOrFail();
        $pb1 = Tax::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->where('code', 'PB1-10')->firstOrFail();
        $this->assertTrue($ppn->is_default_sales);
        $this->assertTrue($ppn->is_default_purchase);
        $this->assertFalse($pb1->is_default_sales);

        // Index & filter
        $indexRes = $this->actingAs($owner, 'merchant')->getJson('/api/taxes?scope=sales');
        $indexRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.code', 'PB1-10');

        // Options scoped to purchase excludes PB1-10 (which is sales-only)
        $optPurchase = $this->actingAs($owner, 'merchant')->getJson('/api/taxes/options?scope=purchase');
        $optPurchase->assertStatus(200);
        $codes = collect($optPurchase->json('data'))->pluck('code')->all();
        $this->assertContains('PPN-11', $codes);
        $this->assertContains('NON-TAX', $codes);
        $this->assertNotContains('PB1-10', $codes);

        // Create custom inclusive tax
        $createRes = $this->actingAs($owner, 'merchant')->postJson('/api/taxes', [
            'code' => 'ppn-inc',
            'name' => 'PPN Inklusif 11%',
            'rate' => 11,
            'type' => 'inclusive',
            'scope' => 'sales',
            'is_default_sales' => true,
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.code', 'PPN-INC')
            ->assertJsonPath('data.type', 'inclusive')
            ->assertJsonPath('data.is_default_sales', true);

        // Previous default sales should now be cleared
        $this->assertFalse($ppn->fresh()->is_default_sales);

        $customId = (int) $createRes->json('data.id');

        // Duplicate code rejected (422)
        $this->actingAs($owner, 'merchant')->postJson('/api/taxes', [
            'code' => 'PPN-INC',
            'name' => 'Duplicate',
            'rate' => 11,
            'type' => 'exclusive',
            'scope' => 'both',
        ])->assertStatus(422);

        // Invalid scope + default rejected (422)
        $this->actingAs($owner, 'merchant')->postJson('/api/taxes', [
            'code' => 'PUR-ONLY',
            'name' => 'Purchase Only',
            'rate' => 10,
            'type' => 'exclusive',
            'scope' => 'purchase',
            'is_default_sales' => true,
        ])->assertStatus(422);

        // Inactive + default rejected (422)
        $this->actingAs($owner, 'merchant')->postJson('/api/taxes', [
            'code' => 'INACT',
            'name' => 'Inactive',
            'rate' => 5,
            'type' => 'exclusive',
            'scope' => 'both',
            'is_active' => false,
            'is_default_sales' => true,
        ])->assertStatus(422);

        // Set default back to PPN-11
        $this->actingAs($owner, 'merchant')
            ->postJson("/api/taxes/{$ppn->id}/set-default", ['target' => 'sales'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_default_sales', true);

        $this->assertFalse(Tax::query()->withoutGlobalScopes()->findOrFail($customId)->is_default_sales);

        // Update tax
        $this->actingAs($owner, 'merchant')
            ->patchJson("/api/taxes/{$customId}", ['name' => 'PPN Inklusif Updated', 'rate' => 12])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'PPN Inklusif Updated')
            ->assertJsonPath('data.rate', 12);

        // Delete unused tax -> 204
        $this->actingAs($owner, 'merchant')
            ->deleteJson("/api/taxes/{$customId}")
            ->assertStatus(204);

        // Link PPN-11 to an active product -> delete must be blocked (422)
        Product::create([
            'merchant_id' => $merchant->id,
            'name' => 'Kopi Susu',
            'is_taxable' => true,
            'tax_id' => $ppn->id,
            'tax_rate' => 11,
        ]);

        $this->actingAs($owner, 'merchant')
            ->deleteJson("/api/taxes/{$ppn->id}")
            ->assertStatus(422);

        // Cafe industry package defaults PB1-10 for sales
        [$cafeMerchant, $cafeOwner] = $this->createMerchantWithOwner('Kafe Kopi', 'cafe');
        $this->actingAs($cafeOwner, 'merchant')->postJson('/api/taxes/seed-defaults')->assertStatus(200);
        $cafePb1 = Tax::query()->withoutGlobalScopes()->where('merchant_id', $cafeMerchant->id)->where('code', 'PB1-10')->firstOrFail();
        $cafePpn = Tax::query()->withoutGlobalScopes()->where('merchant_id', $cafeMerchant->id)->where('code', 'PPN-11')->firstOrFail();
        $this->assertTrue($cafePb1->is_default_sales);
        $this->assertFalse($cafePpn->is_default_sales);
        $this->assertTrue($cafePpn->is_default_purchase);
    }

    public function test_auth_and_permission_enforcement(): void
    {
        [$merchant, $owner] = $this->createMerchantWithOwner('Toko Izin');

        // Unauthenticated -> 401
        $this->getJson('/api/taxes')->assertStatus(401);

        $this->actingAs($owner, 'merchant')->postJson('/api/taxes/seed-defaults')->assertStatus(200);
        $tax = Tax::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->firstOrFail();

        // Staff without any permissions -> 403
        $noPermUser = User::create([
            'merchant_id' => $merchant->id,
            'name' => 'Kasir Biasa',
            'username' => 'kasir_biasa',
            'email' => 'kasir@izin.test',
            'password' => Hash::make('password123'),
            'is_active' => true,
            'is_owner' => false,
        ]);

        $this->actingAs($noPermUser, 'merchant')->getJson('/api/taxes')->assertStatus(403);
        $this->actingAs($noPermUser, 'merchant')->postJson('/api/taxes', [
            'code' => 'NEW',
            'name' => 'New Tax',
            'rate' => 5,
            'type' => 'exclusive',
            'scope' => 'both',
        ])->assertStatus(403);

        // Staff with view-only permission -> 200 on GET, 403 on mutations
        app(PermissionRegistrar::class)->setPermissionsTeamId($merchant->id);
        $viewerRole = Role::create(['merchant_id' => $merchant->id, 'name' => 'viewer', 'guard_name' => 'merchant']);
        $viewerRole->givePermissionTo('core.setting.view');
        $noPermUser->assignRole($viewerRole);

        $this->actingAs($noPermUser, 'merchant')->getJson('/api/taxes')->assertStatus(200);
        $this->actingAs($noPermUser, 'merchant')->getJson("/api/taxes/{$tax->id}")->assertStatus(200);
        $this->actingAs($noPermUser, 'merchant')->patchJson("/api/taxes/{$tax->id}", ['name' => 'Hack'])->assertStatus(403);
        $this->actingAs($noPermUser, 'merchant')->deleteJson("/api/taxes/{$tax->id}")->assertStatus(403);
    }

    public function test_cross_merchant_isolation_and_module_entitlement(): void
    {
        [$merchantA, $ownerA] = $this->createMerchantWithOwner('Merchant A');
        [$merchantB, $ownerB] = $this->createMerchantWithOwner('Merchant B');

        $this->actingAs($ownerA, 'merchant')->postJson('/api/taxes', [
            'code' => 'PPN-11',
            'name' => 'PPN A',
            'rate' => 11,
            'type' => 'exclusive',
            'scope' => 'both',
        ])->assertStatus(201);

        $taxA = Tax::query()->withoutGlobalScopes()->where('merchant_id', $merchantA->id)->firstOrFail();

        // Merchant B can reuse code PPN-11
        $this->actingAs($ownerB, 'merchant')->postJson('/api/taxes', [
            'code' => 'PPN-11',
            'name' => 'PPN B',
            'rate' => 11,
            'type' => 'exclusive',
            'scope' => 'both',
        ])->assertStatus(201);

        // Merchant B cannot see or mutate Merchant A's tax
        $listB = $this->actingAs($ownerB, 'merchant')->getJson('/api/taxes')->assertStatus(200);
        $this->assertSame(['PPN B'], collect($listB->json('data'))->pluck('name')->all());

        $this->actingAs($ownerB, 'merchant')->getJson("/api/taxes/{$taxA->id}")->assertStatus(404);
        $this->actingAs($ownerB, 'merchant')->patchJson("/api/taxes/{$taxA->id}", ['name' => 'Hijack'])->assertStatus(404);
        $this->actingAs($ownerB, 'merchant')->postJson("/api/taxes/{$taxA->id}/set-default", ['target' => 'sales'])->assertStatus(404);
        $this->actingAs($ownerB, 'merchant')->deleteJson("/api/taxes/{$taxA->id}")->assertStatus(404);

        // Merchant B cannot link Merchant A's tax_id on a product via ProductService
        MerchantContext::set($merchantB);
        $this->expectException(ValidationException::class);
        app(ProductService::class)->create([
            'type' => 'product',
            'name' => 'Produk B',
            'is_taxable' => true,
            'tax_id' => $taxA->id,
            'sku' => 'SKU-B-1',
            'base_unit_id' => Unit::create(['merchant_id' => $merchantB->id, 'name' => 'Pcs', 'code' => 'PCS'])->id,
            'default_price' => 10000,
        ]);
    }

    public function test_module_setting_disabled_returns_403_module_not_entitled(): void
    {
        [$merchant, $owner] = $this->createMerchantWithOwner('Toko Disabled');

        MerchantModule::query()
            ->where('merchant_id', $merchant->id)
            ->where('module_id', $this->settingModule->id)
            ->update(['is_active' => false]);
        Cache::forget("merchant:{$merchant->id}:entitlements");

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/taxes')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');

        $this->actingAs($owner, 'merchant')
            ->postJson('/api/taxes', [
                'code' => 'TEST',
                'name' => 'Test',
                'rate' => 10,
                'type' => 'exclusive',
                'scope' => 'both',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    public function test_product_tax_sync_and_sales_checkout_inclusive_vs_exclusive(): void
    {
        [$merchant, $owner] = $this->createMerchantWithOwner('Cafe POS');
        MerchantContext::set($merchant);

        $unit = Unit::create(['merchant_id' => $merchant->id, 'name' => 'Pcs', 'code' => 'PCS']);
        $warehouse = Warehouse::create([
            'merchant_id' => $merchant->id,
            'name' => 'Outlet Utama',
            'code' => 'OUT-MAIN',
            'type' => 'storage',
            'is_system_outlet' => true,
            'is_active' => true,
        ]);
        $branch = Branch::create([
            'merchant_id' => $merchant->id,
            'name' => 'Cabang Utama',
            'code' => 'MAIN',
            'slug' => 'main',
            'primary_warehouse_id' => $warehouse->id,
            'is_main' => true,
            'is_active' => true,
        ]);
        DB::table('branch_warehouses')->insert([
            'merchant_id' => $merchant->id,
            'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id,
            'is_primary' => true,
            'is_active' => true,
        ]);

        // Create 1 exclusive tax (11%) and 1 inclusive tax (11%)
        $this->actingAs($owner, 'merchant');
        $taxService = app(TaxService::class);
        $taxExclusive = $taxService->create([
            'code' => 'PPN-EXC',
            'name' => 'PPN Eksklusif 11%',
            'rate' => 11,
            'type' => 'exclusive',
            'scope' => 'sales',
        ]);
        $taxInclusive = $taxService->create([
            'code' => 'PPN-INC',
            'name' => 'PPN Inklusif 11%',
            'rate' => 11,
            'type' => 'inclusive',
            'scope' => 'sales',
        ]);

        // Create products using ProductService with tax_id
        $productService = app(ProductService::class);
        $prodExc = $productService->create([
            'type' => 'product',
            'name' => 'Produk Eksklusif',
            'track_stock' => false,
            'can_be_sold' => true,
            'is_taxable' => true,
            'tax_id' => $taxExclusive->id,
            'sku' => 'EXC-01',
            'base_unit_id' => $unit->id,
            'default_price' => 100000,
        ]);
        $this->assertEquals(11.0, (float) $prodExc->tax_rate);

        $prodInc = $productService->create([
            'type' => 'product',
            'name' => 'Produk Inklusif',
            'track_stock' => false,
            'can_be_sold' => true,
            'is_taxable' => true,
            'tax_id' => $taxInclusive->id,
            'sku' => 'INC-01',
            'base_unit_id' => $unit->id,
            'default_price' => 111000,
        ]);
        $this->assertEquals(11.0, (float) $prodInc->tax_rate);

        // Updating tax rate syncs linked products automatically
        $taxService->update($taxExclusive->id, ['rate' => 12]);
        $this->assertEquals(12.0, (float) $prodExc->fresh()->tax_rate);
        // Revert back to 11% for checkout assertion
        $taxService->update($taxExclusive->id, ['rate' => 11]);
        $this->assertEquals(11.0, (float) $prodExc->fresh()->tax_rate);

        // Assign products to branch
        $excVariant = ProductVariant::query()->where('product_id', $prodExc->id)->firstOrFail();
        $incVariant = ProductVariant::query()->where('product_id', $prodInc->id)->firstOrFail();
        $excPvu = ProductVariantUnit::query()->where('product_variant_id', $excVariant->id)->firstOrFail();
        $incPvu = ProductVariantUnit::query()->where('product_variant_id', $incVariant->id)->firstOrFail();

        DB::table('branch_active_products')->insert([
            ['merchant_id' => $merchant->id, 'branch_id' => $branch->id, 'product_variant_id' => $excVariant->id],
            ['merchant_id' => $merchant->id, 'branch_id' => $branch->id, 'product_variant_id' => $incVariant->id],
        ]);

        // Open cashier shift
        DB::table('cashier_shifts')->insert([
            'merchant_id' => $merchant->id,
            'branch_id' => $branch->id,
            'user_id' => $owner->id,
            'shift_number' => 'SHF-001',
            'status' => 'open',
            'opening_cash' => 0,
            'opened_at' => now(),
        ]);

        $salesService = app(SalesTransactionService::class);

        // 1. Exclusive tax checkout: 100,000 + 11% = 111,000 (tax_amount = 11,000)
        $txExc = $salesService->create([
            'branch_id' => $branch->id,
            'status' => 'completed',
            'items' => [
                ['product_variant_unit_id' => $excPvu->id, 'quantity' => 1],
            ],
            'payments' => [
                ['payment_method' => 'cash', 'amount' => 111000],
            ],
        ]);
        $this->assertEquals(11000.0, (float) $txExc->tax_amount);
        $this->assertEquals(111000.0, (float) $txExc->grand_total);

        // 2. Inclusive tax checkout: 111,000 already includes 11% => tax_amount = 11,000, grand_total = 111,000
        $txInc = $salesService->create([
            'branch_id' => $branch->id,
            'status' => 'completed',
            'items' => [
                ['product_variant_unit_id' => $incPvu->id, 'quantity' => 1],
            ],
            'payments' => [
                ['payment_method' => 'cash', 'amount' => 111000],
            ],
        ]);
        $this->assertEquals(11000.0, (float) $txInc->tax_amount);
        $this->assertEquals(111000.0, (float) $txInc->grand_total);
    }
}
