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
use Modules\Core\Models\CashBankAccount;
use Modules\Core\Models\PaymentMethod;
use Modules\Core\Services\CashBankAccountService;
use Modules\Core\Services\PaymentMethodService;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\MerchantModule;
use Modules\Merchant\Models\Module;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Modules\Partner\Models\Supplier;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\ProductVariantUnit;
use Modules\Product\Models\Unit;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\PurchaseInvoice;
use Modules\Purchase\Services\PurchasePaymentService;
use Modules\Sales\Services\SalesTransactionService;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PaymentMasterTest extends TestCase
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
            'purchase_payment_allocations',
            'purchase_payments',
            'purchase_invoices',
            'purchase_document_sequences',
            'suppliers',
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
            'product_variant_units',
            'product_unit_conversions',
            'product_variants',
            'products',
            'units',
            'payment_methods',
            'cash_bank_accounts',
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

        Schema::create('cash_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('code', 32);
            $table->string('name', 120);
            $table->string('account_type', 20)->default('cash');
            $table->string('bank_name', 80)->nullable();
            $table->string('account_number', 60)->nullable();
            $table->string('account_holder', 120)->nullable();
            $table->string('currency', 10)->default('IDR');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['merchant_id', 'code'], 'cash_bank_accounts_merchant_code_unique');
        });

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('cash_bank_account_id')->nullable();
            $table->string('code', 32);
            $table->string('name', 100);
            $table->string('category', 30)->default('cash');
            $table->string('scope', 20)->default('both');
            $table->decimal('mdr_rate', 5, 2)->default(0);
            $table->decimal('fixed_fee', 15, 2)->default(0);
            $table->boolean('requires_reference')->default(false);
            $table->boolean('is_default_sales')->default(false);
            $table->boolean('is_default_purchase')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['merchant_id', 'code'], 'payment_methods_merchant_code_unique');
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

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('type')->default('product');
            $table->string('name');
            $table->string('slug')->nullable();
            $table->boolean('track_stock')->default(false);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('can_be_purchased')->default(true);
            $table->boolean('is_taxable')->default(false);
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->boolean('is_active')->default(true);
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
            $table->timestamp('opened_at')->nullable();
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
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->unsignedBigInteger('cash_bank_account_id')->nullable();
            $table->string('payment_method', 30);
            $table->string('payment_method_name', 100)->nullable();
            $table->decimal('amount', 15, 2);
            $table->decimal('mdr_rate', 5, 2)->default(0);
            $table->decimal('fee_amount', 15, 2)->default(0);
            $table->string('reference_number', 100)->nullable();
            $table->timestamp('paid_at');
            $table->timestamps();
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->integer('payment_term_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_type', 32);
            $table->string('period_key', 16);
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->timestamps();
            $table->unique(['merchant_id', 'document_type', 'period_key'], 'purchase_doc_seq_unique');
        });

        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('invoice_type', 20)->default('goods');
            $table->string('document_number', 50);
            $table->unsignedBigInteger('supplier_id');
            $table->string('supplier_invoice_number', 50);
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->string('status', 20)->default('posted');
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('rounding_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('paid_amount', 18, 4)->default(0);
            $table->decimal('balance_amount', 18, 4)->storedAs('grand_total - paid_amount');
            $table->string('payment_status', 10)->default('unpaid');
            $table->text('notes')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number', 50);
            $table->unsignedBigInteger('supplier_id');
            $table->date('payment_date');
            $table->string('payment_method', 30);
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->unsignedBigInteger('cash_bank_account_id')->nullable();
            $table->string('payment_method_name', 100)->nullable();
            $table->decimal('amount', 18, 4);
            $table->string('reference_number', 50)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 10)->default('posted');
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_payment_id');
            $table->unsignedBigInteger('purchase_invoice_id');
            $table->decimal('amount', 18, 4);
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

    private function createMerchantWithOwner(string $name): array
    {
        $merchant = Merchant::create([
            'ulid' => (string) Str::ulid(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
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

    public function test_cash_bank_account_crud_branch_filter_and_delete_protection(): void
    {
        [$merchant, $owner] = $this->createMerchantWithOwner('Toko Akun');
        $branchA = Branch::create(['merchant_id' => $merchant->id, 'name' => 'Cabang A', 'code' => 'CBA', 'is_main' => true, 'is_active' => true]);
        $branchB = Branch::create(['merchant_id' => $merchant->id, 'name' => 'Cabang B', 'code' => 'CBB', 'is_main' => false, 'is_active' => true]);

        // Seed defaults idempotent
        $this->actingAs($owner, 'merchant')->postJson('/api/cash-bank-accounts/seed-defaults')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
        $this->actingAs($owner, 'merchant')->postJson('/api/cash-bank-accounts/seed-defaults')->assertStatus(200);
        $this->assertSame(2, CashBankAccount::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->count());

        // Create branch-specific account
        $createRes = $this->actingAs($owner, 'merchant')->postJson('/api/cash-bank-accounts', [
            'code' => 'kas-cba',
            'name' => 'Kas Laci Cabang A',
            'account_type' => 'cash',
            'branch_id' => $branchA->id,
            'opening_balance' => 500000,
            'is_default' => true,
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.code', 'KAS-CBA')
            ->assertJsonPath('data.is_default', true);
        $kasCbaId = (int) $createRes->json('data.id');

        // Previous default KAS-UTAMA cleared
        $kasUtama = CashBankAccount::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->where('code', 'KAS-UTAMA')->firstOrFail();
        $this->assertFalse($kasUtama->is_default);

        // Duplicate code rejected (422)
        $this->actingAs($owner, 'merchant')->postJson('/api/cash-bank-accounts', [
            'code' => 'KAS-CBA',
            'name' => 'Duplikat',
            'account_type' => 'cash',
        ])->assertStatus(422);

        // Inactive default rejected (422)
        $this->actingAs($owner, 'merchant')->postJson('/api/cash-bank-accounts', [
            'code' => 'INACT-ACC',
            'name' => 'Inactive',
            'account_type' => 'bank',
            'is_active' => false,
            'is_default' => true,
        ])->assertStatus(422);

        // Options filtered by branchB returns global accounts only (excludes branchA)
        $optB = $this->actingAs($owner, 'merchant')->getJson("/api/cash-bank-accounts/options?branch_id={$branchB->id}")->assertStatus(200);
        $optCodesB = collect($optB->json('data'))->pluck('code')->all();
        $this->assertContains('KAS-UTAMA', $optCodesB);
        $this->assertContains('BANK-UTAMA', $optCodesB);
        $this->assertNotContains('KAS-CBA', $optCodesB);

        // Link payment method to KAS-CBA -> delete blocked (422)
        $this->actingAs($owner, 'merchant')->postJson('/api/payment-methods', [
            'code' => 'TUNAI-CBA',
            'name' => 'Tunai Cabang A',
            'category' => 'cash',
            'scope' => 'sales',
            'cash_bank_account_id' => $kasCbaId,
        ])->assertStatus(201);

        $listRes = $this->actingAs($owner, 'merchant')->getJson('/api/cash-bank-accounts?search=KAS-CBA')->assertStatus(200);
        $this->assertSame(1, $listRes->json('data.0.payment_methods_count'));

        $this->actingAs($owner, 'merchant')->deleteJson("/api/cash-bank-accounts/{$kasCbaId}")->assertStatus(422);

        // Unused account BANK-UTAMA can be deleted
        $bankUtama = CashBankAccount::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->where('code', 'BANK-UTAMA')->firstOrFail();
        $this->actingAs($owner, 'merchant')->deleteJson("/api/cash-bank-accounts/{$bankUtama->id}")->assertStatus(204);
    }

    public function test_payment_method_crud_seed_defaults_and_validations(): void
    {
        [$merchant, $owner] = $this->createMerchantWithOwner('Toko Metode');

        $seedRes = $this->actingAs($owner, 'merchant')->postJson('/api/payment-methods/seed-defaults');
        $seedRes->assertStatus(200)->assertJsonCount(5, 'data');

        // Idempotent
        $this->actingAs($owner, 'merchant')->postJson('/api/payment-methods/seed-defaults')->assertStatus(200);
        $this->assertSame(5, PaymentMethod::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->count());

        $qris = PaymentMethod::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->where('code', 'QRIS')->firstOrFail();
        $this->assertNotNull($qris->cash_bank_account_id);

        // Purchase-scoped options exclude QRIS (sales-only) and include CASH & TRANSFER
        $optPurchase = $this->actingAs($owner, 'merchant')->getJson('/api/payment-methods/options?scope=purchase')->assertStatus(200);
        $purchaseCodes = collect($optPurchase->json('data'))->pluck('code')->all();
        $this->assertContains('CASH', $purchaseCodes);
        $this->assertContains('TRANSFER', $purchaseCodes);
        $this->assertNotContains('QRIS', $purchaseCodes);

        // Invalid scope + default rejected (422)
        $this->actingAs($owner, 'merchant')->postJson('/api/payment-methods', [
            'code' => 'GIRO-SUP',
            'name' => 'Giro Supplier',
            'category' => 'giro',
            'scope' => 'purchase',
            'is_default_sales' => true,
        ])->assertStatus(422);

        // Create second QRIS method (multiple methods per category)
        $qrisBcaRes = $this->actingAs($owner, 'merchant')->postJson('/api/payment-methods', [
            'code' => 'qris-bca',
            'name' => 'QRIS BCA',
            'category' => 'qris',
            'scope' => 'sales',
            'mdr_rate' => 0.7,
            'fixed_fee' => 0,
            'requires_reference' => true,
        ])->assertStatus(201);
        $qrisBcaId = (int) $qrisBcaRes->json('data.id');

        // Set default sales -> QRIS BCA
        $this->actingAs($owner, 'merchant')
            ->postJson("/api/payment-methods/{$qrisBcaId}/set-default", ['target' => 'sales'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_default_sales', true);

        $cash = PaymentMethod::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->where('code', 'CASH')->firstOrFail();
        $this->assertFalse($cash->is_default_sales);

        // Update & delete
        $this->actingAs($owner, 'merchant')
            ->patchJson("/api/payment-methods/{$qrisBcaId}", ['mdr_rate' => 0.85])
            ->assertStatus(200)
            ->assertJsonPath('data.mdr_rate', 0.85);

        $this->actingAs($owner, 'merchant')->deleteJson("/api/payment-methods/{$qrisBcaId}")->assertStatus(204);
    }

    public function test_auth_permission_cross_merchant_isolation_and_module_entitlement(): void
    {
        [$merchantA, $ownerA] = $this->createMerchantWithOwner('Merchant A');
        [$merchantB, $ownerB] = $this->createMerchantWithOwner('Merchant B');

        // Unauthenticated -> 401
        $this->getJson('/api/cash-bank-accounts')->assertStatus(401);
        $this->getJson('/api/payment-methods')->assertStatus(401);

        // Staff permission tests on Merchant A
        $staff = User::create([
            'merchant_id' => $merchantA->id,
            'name' => 'Staff A',
            'username' => 'staff_a',
            'email' => 'staff@a.test',
            'password' => Hash::make('password123'),
            'is_active' => true,
            'is_owner' => false,
        ]);

        $this->actingAs($staff, 'merchant')->getJson('/api/payment-methods')->assertStatus(403);

        app(PermissionRegistrar::class)->setPermissionsTeamId($merchantA->id);
        $viewerRole = Role::create(['merchant_id' => $merchantA->id, 'name' => 'viewer', 'guard_name' => 'merchant']);
        $viewerRole->givePermissionTo('core.setting.view');
        $staff->assignRole($viewerRole);

        $this->actingAs($staff, 'merchant')->getJson('/api/cash-bank-accounts')->assertStatus(200);
        $this->actingAs($staff, 'merchant')->getJson('/api/payment-methods')->assertStatus(200);
        $this->actingAs($staff, 'merchant')->postJson('/api/payment-methods/seed-defaults')->assertStatus(403);

        // Owner A seeds defaults
        $this->actingAs($ownerA, 'merchant')->postJson('/api/payment-methods/seed-defaults')->assertStatus(200);
        $accountA = CashBankAccount::query()->withoutGlobalScopes()->where('merchant_id', $merchantA->id)->firstOrFail();
        $methodA = PaymentMethod::query()->withoutGlobalScopes()->where('merchant_id', $merchantA->id)->firstOrFail();

        // Owner B can also seed identical codes (KAS-UTAMA, CASH)
        $this->actingAs($ownerB, 'merchant')->postJson('/api/payment-methods/seed-defaults')->assertStatus(200);

        // Cross-merchant isolation: Owner B gets 404 on Merchant A resources & 422 linking Merchant A's account
        $this->actingAs($ownerB, 'merchant')->getJson("/api/cash-bank-accounts/{$accountA->id}")->assertStatus(404);
        $this->actingAs($ownerB, 'merchant')->patchJson("/api/cash-bank-accounts/{$accountA->id}", ['name' => 'Hack'])->assertStatus(404);
        $this->actingAs($ownerB, 'merchant')->deleteJson("/api/cash-bank-accounts/{$accountA->id}")->assertStatus(404);

        $this->actingAs($ownerB, 'merchant')->getJson("/api/payment-methods/{$methodA->id}")->assertStatus(404);
        $this->actingAs($ownerB, 'merchant')->patchJson("/api/payment-methods/{$methodA->id}", ['name' => 'Hack'])->assertStatus(404);
        $this->actingAs($ownerB, 'merchant')->deleteJson("/api/payment-methods/{$methodA->id}")->assertStatus(404);

        $this->actingAs($ownerB, 'merchant')->postJson('/api/payment-methods', [
            'code' => 'STEAL-ACC',
            'name' => 'Steal Account',
            'category' => 'bank_transfer',
            'scope' => 'both',
            'cash_bank_account_id' => $accountA->id,
        ])->assertStatus(422);

        // Disable setting module on Merchant B -> 403 MODULE_NOT_ENTITLED
        MerchantModule::query()
            ->where('merchant_id', $merchantB->id)
            ->where('module_id', $this->settingModule->id)
            ->update(['is_active' => false]);
        Cache::forget("merchant:{$merchantB->id}:entitlements");

        $this->actingAs($ownerB, 'merchant')
            ->getJson('/api/payment-methods')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
        $this->actingAs($ownerB, 'merchant')
            ->getJson('/api/cash-bank-accounts')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    public function test_sales_and_purchase_integrations_snapshot_payment_method_and_fees(): void
    {
        [$merchant, $owner] = $this->createMerchantWithOwner('Toko Integrasi');
        [$otherMerchant] = $this->createMerchantWithOwner('Toko Lain');

        MerchantContext::set($otherMerchant);
        $otherMethod = app(PaymentMethodService::class)->create([
            'code' => 'OTHER-CASH',
            'name' => 'Tunai Lain',
            'category' => 'cash',
            'scope' => 'both',
        ]);

        MerchantContext::set($merchant);
        $this->actingAs($owner, 'merchant');

        $account = app(CashBankAccountService::class)->create([
            'code' => 'BCA-01',
            'name' => 'BCA Toko',
            'account_type' => 'bank',
            'bank_name' => 'BCA',
        ]);

        $qrisBca = app(PaymentMethodService::class)->create([
            'code' => 'QRIS-BCA',
            'name' => 'QRIS BCA',
            'category' => 'qris',
            'scope' => 'sales',
            'cash_bank_account_id' => $account->id,
            'mdr_rate' => 0.70,
            'fixed_fee' => 0,
            'requires_reference' => true,
        ]);

        $transferBca = app(PaymentMethodService::class)->create([
            'code' => 'TRF-BCA',
            'name' => 'Transfer BCA',
            'category' => 'bank_transfer',
            'scope' => 'purchase',
            'cash_bank_account_id' => $account->id,
        ]);

        // Setup Sales prerequisites
        $unit = Unit::create(['merchant_id' => $merchant->id, 'name' => 'Pcs', 'code' => 'PCS']);
        $warehouse = Warehouse::create([
            'merchant_id' => $merchant->id,
            'name' => 'Outlet',
            'code' => 'OUT-MAIN',
            'type' => 'storage',
            'is_system_outlet' => true,
            'is_active' => true,
        ]);
        $branch = Branch::create([
            'merchant_id' => $merchant->id,
            'name' => 'Main',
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
        $product = Product::create([
            'merchant_id' => $merchant->id,
            'name' => 'Kopi Latte',
            'track_stock' => false,
            'can_be_sold' => true,
            'is_active' => true,
        ]);
        $variant = ProductVariant::create([
            'merchant_id' => $merchant->id,
            'product_id' => $product->id,
            'sku' => 'LATTE-01',
            'is_default' => true,
            'is_active' => true,
        ]);
        $pvu = ProductVariantUnit::create([
            'merchant_id' => $merchant->id,
            'product_variant_id' => $variant->id,
            'unit_id' => $unit->id,
            'conversion_value' => 1,
            'is_base' => true,
            'default_price' => 100000,
            'is_active' => true,
        ]);
        DB::table('branch_active_products')->insert([
            'merchant_id' => $merchant->id,
            'branch_id' => $branch->id,
            'product_variant_id' => $variant->id,
        ]);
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

        // Enforce requires_reference = true on QRIS BCA
        try {
            $salesService->create([
                'branch_id' => $branch->id,
                'status' => 'completed',
                'items' => [['product_variant_unit_id' => $pvu->id, 'quantity' => 1]],
                'payments' => [[
                    'payment_method_id' => $qrisBca->id,
                    'amount' => 100000,
                ]],
            ]);
            $this->fail('Expected ValidationException when reference_number is missing for requires_reference payment method.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payments.0.reference_number', $e->errors());
        }

        $tx = $salesService->create([
            'branch_id' => $branch->id,
            'status' => 'completed',
            'items' => [['product_variant_unit_id' => $pvu->id, 'quantity' => 1]],
            'payments' => [[
                'payment_method_id' => $qrisBca->id,
                'amount' => 100000,
                'reference_number' => 'QR-8899',
            ]],
        ]);

        $salesPayment = $tx->payments->firstOrFail();
        $this->assertSame('qris', $salesPayment->payment_method->value);
        $this->assertSame($qrisBca->id, (int) $salesPayment->payment_method_id);
        $this->assertSame($account->id, (int) $salesPayment->cash_bank_account_id);
        $this->assertSame('QRIS BCA', $salesPayment->payment_method_name);
        $this->assertEquals(0.70, (float) $salesPayment->mdr_rate);
        $this->assertEquals(700.00, (float) $salesPayment->fee_amount);

        // Cross-merchant payment_method_id in Sales rejected
        try {
            $salesService->create([
                'branch_id' => $branch->id,
                'status' => 'completed',
                'items' => [['product_variant_unit_id' => $pvu->id, 'quantity' => 1]],
                'payments' => [['payment_method_id' => $otherMethod->id, 'amount' => 100000]],
            ]);
            $this->fail('Expected ValidationException for cross-merchant payment_method_id.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // PurchasePaymentService integration
        $supplier = Supplier::create([
            'merchant_id' => $merchant->id,
            'code' => 'SUP-1',
            'name' => 'PT Kopi',
            'is_active' => true,
        ]);
        $invoice = PurchaseInvoice::create([
            'merchant_id' => $merchant->id,
            'branch_id' => $branch->id,
            'document_number' => 'PI-20261215-000001',
            'supplier_id' => $supplier->id,
            'supplier_invoice_number' => 'INV-SUP-1',
            'invoice_date' => '2026-12-15',
            'grand_total' => 250000,
        ]);
        $invoice->forceFill([
            'status' => 'posted',
            'paid_amount' => 0,
            'payment_status' => 'unpaid',
        ])->save();

        $purchasePaymentService = app(PurchasePaymentService::class);
        $purchasePayment = $purchasePaymentService->create(
            [
                'supplier_id' => $supplier->id,
                'payment_date' => '2026-12-15',
                'payment_method_id' => $transferBca->id,
                'reference_number' => 'TRF-7788',
            ],
            [
                ['purchase_invoice_id' => $invoice->id, 'amount' => 250000],
            ],
        );

        $this->assertSame('transfer', $purchasePayment->payment_method->value);
        $this->assertSame($transferBca->id, (int) $purchasePayment->payment_method_id);
        $this->assertSame($account->id, (int) $purchasePayment->cash_bank_account_id);
        $this->assertSame('Transfer BCA', $purchasePayment->payment_method_name);

        // Cross-merchant payment_method_id in Purchase rejected
        try {
            $purchasePaymentService->create(
                [
                    'supplier_id' => $supplier->id,
                    'payment_date' => '2026-12-15',
                    'payment_method_id' => $otherMethod->id,
                ],
                [
                    ['purchase_invoice_id' => $invoice->id, 'amount' => 1000],
                ],
            );
            $this->fail('Expected PurchaseRuleException for cross-merchant payment_method_id.');
        } catch (PurchaseRuleException) {
            $this->addToAssertionCount(1);
        }
    }
}
