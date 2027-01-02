<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\CashBankAccount;
use Modules\Core\Models\CashCategory;
use Modules\Merchant\Models\Merchant;
use Modules\Operational\Models\Branch;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FinanceReportingAndExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires isolated in-memory SQLite database.');
        }

        $this->createSchema();
        $this->seedPermissions();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        $tables = [
            'accounting_export_logs',
            'cash_transactions',
            'cash_categories',
            'cash_bank_accounts',
            'stock_mutations',
            'branch_warehouses',
            'warehouses',
            'purchase_invoices',
            'suppliers',
            'sales_returns',
            'sales_payments',
            'sales_transactions',
            'customers',
            'user_branches',
            'branches',
            'model_has_permissions',
            'model_has_roles',
            'role_has_permissions',
            'permissions',
            'roles',
            'subscriptions',
            'users',
            'merchants',
        ];

        Schema::disableForeignKeyConstraints();
        foreach ($tables as $t) {
            Schema::dropIfExists($t);
        }
        Schema::enableForeignKeyConstraints();

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status')->default('active');
            $table->string('timezone')->default('Asia/Jakarta');
            $table->string('currency')->default('IDR');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_all_branches')->default(true);
            $table->string('active_session_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->index(['model_id', 'model_type']);
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->index(['model_id', 'model_type']);
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('primary_warehouse_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_branches', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('branch_warehouses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_primary')->default(false);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('transaction_number');
            $table->string('status')->default('completed');
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('service_charge_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->timestamp('sold_at');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->unsignedBigInteger('sales_transaction_id');
            $table->string('payment_method')->default('cash');
            $table->decimal('amount', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('sales_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->string('status')->default('completed');
            $table->decimal('total_refund', 15, 2)->default(0);
            $table->decimal('exchange_total', 15, 2)->default(0);
            $table->decimal('total_cogs_reversed', 15, 2)->default(0);
            $table->decimal('total_cogs_exchange', 15, 2)->default(0);
            $table->timestamp('returned_at');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('document_number');
            $table->string('supplier_invoice_number')->nullable();
            $table->date('invoice_date');
            $table->string('status')->default('posted');
            $table->string('payment_status')->default('unpaid');
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('paid_amount', 18, 4)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id')->default(1);
            $table->string('mutation_type', 40);
            $table->decimal('quantity', 18, 4);
            $table->decimal('quantity_before', 18, 4)->default(0);
            $table->decimal('quantity_after', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->timestamp('mutated_at');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('cash_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('account_type', 20)->default('cash');
            $table->string('bank_name')->nullable();
            $table->string('account_number')->nullable();
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('current_balance', 15, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('cash_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('code', 30)->nullable();
            $table->string('name', 100);
            $table->string('direction', 10);
            $table->string('classification', 32);
            $table->string('external_account_code', 40)->nullable();
            $table->string('description', 255)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('cash_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('cash_bank_account_id');
            $table->string('transaction_number', 40);
            $table->string('direction', 10);
            $table->string('transaction_type', 32);
            $table->unsignedBigInteger('cash_category_id')->nullable();
            $table->string('category', 80)->nullable();
            $table->decimal('amount', 15, 2);
            $table->decimal('balance_before', 15, 2)->default(0);
            $table->decimal('balance_after', 15, 2)->default(0);
            $table->timestamp('transacted_at');
            $table->string('reference_type', 60)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 60)->nullable();
            $table->string('transfer_group_code', 40)->nullable();
            $table->unsignedBigInteger('counterparty_account_id')->nullable();
            $table->string('description', 500)->nullable();
            $table->string('status', 20)->default('posted');
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('accounting_export_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('preset', 32);
            $table->string('dataset', 32);
            $table->date('date_from');
            $table->date('date_to');
            $table->unsignedInteger('row_count')->default(0);
            $table->decimal('total_amount', 18, 2)->default(0);
            $table->string('filename', 180);
            $table->unsignedBigInteger('exported_by')->nullable();
            $table->timestamp('exported_at');
            $table->timestamps();
        });
    }

    private function seedPermissions(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['core.setting.view', 'core.setting.update', 'sales.report', 'sales.view'] as $perm) {
            Permission::create(['name' => $perm, 'guard_name' => 'merchant']);
        }
    }

    /**
     * @return array{merchant: Merchant, user: User, branch: Branch, account: CashBankAccount}
     */
    private function createMerchantFixture(string $suffix = 'a', string $roleName = 'owner', bool $isAllBranches = true): array
    {
        $merchant = Merchant::create([
            'name' => "Merchant {$suffix}",
            'slug' => "merchant-{$suffix}-".Str::random(4),
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
            'currency' => 'IDR',
        ]);

        DB::table('subscriptions')->insert([
            'merchant_id' => $merchant->id,
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::create([
            'merchant_id' => $merchant->id,
            'name' => "User {$suffix}",
            'email' => "user-{$suffix}-".Str::random(4).'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
            'is_all_branches' => $isAllBranches,
        ]);

        setPermissionsTeamId($merchant->id);
        $role = Role::create(['name' => $roleName, 'guard_name' => 'merchant', 'merchant_id' => $merchant->id]);
        $user->assignRole($role);

        $branch = new Branch;
        $branch->merchant_id = $merchant->id;
        $branch->fill(['code' => 'MAIN', 'name' => 'Cabang Utama', 'is_main' => true, 'is_active' => true]);
        $branch->save();

        $account = new CashBankAccount;
        $account->merchant_id = $merchant->id;
        $account->fill([
            'code' => '1101',
            'name' => 'Kas Utama',
            'account_type' => 'cash',
            'opening_balance' => 10000000,
            'current_balance' => 10000000,
            'is_default' => true,
            'is_active' => true,
        ]);
        $account->save();

        return compact('merchant', 'user', 'branch', 'account');
    }

    public function test_cash_category_crud_validation_and_tenant_isolation(): void
    {
        $a = $this->createMerchantFixture('a');
        $b = $this->createMerchantFixture('b');

        // Auto-seed defaults on options call
        $optRes = $this->actingAs($a['user'], 'merchant')
            ->getJson('/api/cash-categories/options?direction=out');
        $optRes->assertOk();
        $this->assertGreaterThanOrEqual(8, count($optRes->json('data')));

        // Reject invalid direction vs classification
        $this->actingAs($a['user'], 'merchant')
            ->postJson('/api/cash-categories', [
                'name' => 'Salah Arah',
                'direction' => 'in',
                'classification' => 'operating_expense',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['classification']);

        // Create valid category with external_account_code
        $createRes = $this->actingAs($a['user'], 'merchant')
            ->postJson('/api/cash-categories', [
                'code' => 'EXP-WIFI',
                'name' => 'Internet Kantor',
                'direction' => 'out',
                'classification' => 'operating_expense',
                'external_account_code' => '6110',
            ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.external_account_code', '6110')
            ->assertJsonPath('data.affects_profit_loss', true);

        $catId = (int) $createRes->json('data.id');

        // Merchant B cannot update Merchant A's category
        $this->actingAs($b['user'], 'merchant')
            ->patchJson("/api/cash-categories/{$catId}", ['name' => 'Hijacked'])
            ->assertStatus(404);

        // Merchant A creates cash transaction linked to cash_category_id
        $txRes = $this->actingAs($a['user'], 'merchant')
            ->postJson('/api/cash-transactions', [
                'cash_bank_account_id' => $a['account']->id,
                'branch_id' => $a['branch']->id,
                'transaction_type' => 'cash_out',
                'cash_category_id' => $catId,
                'amount' => 350000,
                'description' => 'Bayar WiFi bulan ini',
            ]);
        $txRes->assertStatus(201)
            ->assertJsonPath('data.cash_category_id', $catId)
            ->assertJsonPath('data.category', 'Internet Kantor')
            ->assertJsonPath('data.cash_category.external_account_code', '6110');
    }

    public function test_profit_loss_excludes_tax_and_non_operating_cash_and_includes_inventory_loss(): void
    {
        $a = $this->createMerchantFixture('a');
        $merchantId = $a['merchant']->id;
        $branchId = $a['branch']->id;

        // Seed warehouse & link to branch
        $warehouseId = DB::table('warehouses')->insertGetId([
            'merchant_id' => $merchantId,
            'code' => 'OUT-MAIN',
            'name' => 'Outlet Utama',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('branch_warehouses')->insert([
            'merchant_id' => $merchantId,
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'is_active' => true,
            'is_primary' => true,
        ]);

        // 1. Completed sale: subtotal 1.000.000, tax 110.000, grand_total 1.110.000, COGS 400.000
        DB::table('sales_transactions')->insert([
            'merchant_id' => $merchantId,
            'branch_id' => $branchId,
            'transaction_number' => 'INV-001',
            'status' => 'completed',
            'subtotal' => 1000000,
            'discount_amount' => 0,
            'service_charge_amount' => 0,
            'tax_amount' => 110000,
            'grand_total' => 1110000,
            'total_cogs' => 400000,
            'sold_at' => '2027-01-02 05:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. Sales return: net refund 100.000, COGS reversed 40.000
        DB::table('sales_returns')->insert([
            'merchant_id' => $merchantId,
            'branch_id' => $branchId,
            'status' => 'completed',
            'total_refund' => 100000,
            'exchange_total' => 0,
            'total_cogs_reversed' => 40000,
            'total_cogs_exchange' => 0,
            'returned_at' => '2027-01-02 06:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 3. Seed cash categories & record operating expense (200.000), other income (50.000), and Prive non-operating (500.000)
        $this->actingAs($a['user'], 'merchant')->postJson('/api/cash-categories/seed-defaults')->assertOk();

        $expenseCat = CashCategory::where('merchant_id', $merchantId)->where('code', 'EXP-UTIL')->firstOrFail();
        $otherIncCat = CashCategory::where('merchant_id', $merchantId)->where('code', 'INC-OTH')->firstOrFail();
        $priveCat = CashCategory::where('merchant_id', $merchantId)->where('code', 'NON-PRV')->firstOrFail();

        $this->actingAs($a['user'], 'merchant')->postJson('/api/cash-transactions', [
            'cash_bank_account_id' => $a['account']->id,
            'branch_id' => $branchId,
            'transaction_type' => 'cash_out',
            'cash_category_id' => $expenseCat->id,
            'amount' => 200000,
            'transacted_at' => '2027-01-02 07:00:00',
            'description' => 'Tagihan listrik Januari',
        ])->assertStatus(201);

        $this->actingAs($a['user'], 'merchant')->postJson('/api/cash-transactions', [
            'cash_bank_account_id' => $a['account']->id,
            'branch_id' => $branchId,
            'transaction_type' => 'cash_in',
            'cash_category_id' => $otherIncCat->id,
            'amount' => 50000,
            'transacted_at' => '2027-01-02 07:30:00',
            'description' => 'Pendapatan kardus bekas',
        ])->assertStatus(201);

        // Non-operating Prive MUST NOT reduce Net Profit
        $this->actingAs($a['user'], 'merchant')->postJson('/api/cash-transactions', [
            'cash_bank_account_id' => $a['account']->id,
            'branch_id' => $branchId,
            'transaction_type' => 'cash_out',
            'cash_category_id' => $priveCat->id,
            'amount' => 500000,
            'transacted_at' => '2027-01-02 08:00:00',
            'description' => 'Tarik prive owner',
        ])->assertStatus(201);

        // 4. Inventory expiry write-off loss: -30.000
        DB::table('stock_mutations')->insert([
            'merchant_id' => $merchantId,
            'warehouse_id' => $warehouseId,
            'product_variant_id' => 1,
            'mutation_type' => 'expiry_writeoff',
            'quantity' => -3,
            'unit_cost' => 10000,
            'total_cost' => -30000,
            'mutated_at' => '2027-01-02 08:30:00',
        ]);

        // Expected:
        // Net Sales (excl tax) = 1.000.000 - 100.000 = 900.000
        // Net COGS = 400.000 - 40.000 = 360.000
        // Gross Profit = 540.000
        // + Other Income = 50.000
        // - Operating Expense = 200.000
        // - Inventory Loss = 30.000
        // Net Profit = 360.000 (Prive 500.000 excluded, Tax 110.000 excluded)
        $res = $this->actingAs($a['user'], 'merchant')
            ->getJson('/api/finance/profit-loss?date_from=2027-01-01&date_to=2027-01-31&include_inventory_loss=1');

        $res->assertOk()
            ->assertJsonPath('data.revenue.net_sales', 900000)
            ->assertJsonPath('data.revenue.tax_collected', 110000)
            ->assertJsonPath('data.cogs.net_cogs', 360000)
            ->assertJsonPath('data.gross_profit', 540000)
            ->assertJsonPath('data.other_income.total', 50000)
            ->assertJsonPath('data.operating_expenses.total', 200000)
            ->assertJsonPath('data.inventory_losses.total', 30000)
            ->assertJsonPath('data.net_profit', 360000)
            ->assertJsonPath('data.non_operating_cash.total_out', 500000);

        // CSV Export works
        $csvRes = $this->actingAs($a['user'], 'merchant')
            ->get('/api/finance/profit-loss/export?date_from=2027-01-01&date_to=2027-01-31');
        $csvRes->assertOk();
        $this->assertStringContainsString('Laba Bersih (Net Profit)', $csvRes->getContent());
        $this->assertStringContainsString('360000.00', $csvRes->getContent());
    }

    public function test_accounting_export_presets_formula_sanitization_history_and_permissions(): void
    {
        $a = $this->createMerchantFixture('a');
        $cashier = User::create([
            'merchant_id' => $a['merchant']->id,
            'name' => 'Kasir Biasa',
            'email' => 'kasir@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
            'is_all_branches' => true,
        ]);

        // Kasir without sales.report/core.setting.view gets 403
        $this->actingAs($cashier, 'merchant')
            ->getJson('/api/finance/accounting-export/preview?preset=accurate&dataset=sales_daily')
            ->assertStatus(403);

        // Insert a sale with formula-like customer name to test csvSafe
        $customerId = DB::table('customers')->insertGetId([
            'merchant_id' => $a['merchant']->id,
            'name' => '=CMD("calc")',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $txId = DB::table('sales_transactions')->insertGetId([
            'merchant_id' => $a['merchant']->id,
            'branch_id' => $a['branch']->id,
            'customer_id' => $customerId,
            'transaction_number' => 'INV-EXP-01',
            'status' => 'completed',
            'subtotal' => 200000,
            'discount_amount' => 0,
            'service_charge_amount' => 0,
            'tax_amount' => 22000,
            'grand_total' => 222000,
            'total_cogs' => 90000,
            'sold_at' => '2027-01-02 04:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sales_payments')->insert([
            'merchant_id' => $a['merchant']->id,
            'sales_transaction_id' => $txId,
            'payment_method' => 'qris',
            'amount' => 222000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Preview Accurate Online sales_daily
        $prevRes = $this->actingAs($a['user'], 'merchant')
            ->getJson('/api/finance/accounting-export/preview?preset=accurate&dataset=sales_daily&date_from=2027-01-01&date_to=2027-01-31');
        $prevRes->assertOk()
            ->assertJsonPath('data.source_row_count', 1)
            ->assertJsonPath('data.csv_row_count', 5) // Debit Kas, Kredit Penjualan, Kredit PPN, Debit HPP, Kredit Persediaan
            ->assertJsonPath('data.total_amount', 222000);

        // Download Mekari Jurnal sales_daily & verify log recorded
        $dlRes = $this->actingAs($a['user'], 'merchant')
            ->get('/api/finance/accounting-export/download?preset=mekari_jurnal&dataset=sales_daily&date_from=2027-01-01&date_to=2027-01-31');
        $dlRes->assertOk();
        $content = $dlRes->getContent();
        $this->assertStringContainsString('*TransactionDate', $content);
        $this->assertStringContainsString('02/01/2027', $content);
        $this->assertStringContainsString('222000.00', $content);

        // Verify CSV formula injection is neutralized in sales_detail
        $detailRes = $this->actingAs($a['user'], 'merchant')
            ->get('/api/finance/accounting-export/download?preset=generic&dataset=sales_detail&date_from=2027-01-01&date_to=2027-01-31');
        $detailRes->assertOk();
        $this->assertStringContainsString("'=CMD(\"\"calc\"\")", $detailRes->getContent());

        // History endpoint shows 2 exports
        $histRes = $this->actingAs($a['user'], 'merchant')
            ->getJson('/api/finance/accounting-export/history');
        $histRes->assertOk();
        $this->assertCount(2, $histRes->json('data'));

        // Re-previewing Mekari Jurnal warns about overlapping previous export
        $warnRes = $this->actingAs($a['user'], 'merchant')
            ->getJson('/api/finance/accounting-export/preview?preset=mekari_jurnal&dataset=sales_daily&date_from=2027-01-01&date_to=2027-01-31');
        $warnRes->assertOk();
        $this->assertNotEmpty($warnRes->json('data.warnings'));
        $this->assertNotNull($warnRes->json('data.previous_export'));

        // Purchase invoices with NULL branch_id and exact local invoice_date are included
        $supplierId = DB::table('suppliers')->insertGetId([
            'merchant_id' => $a['merchant']->id,
            'name' => 'PT Bahan Baku',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('purchase_invoices')->insert([
            'merchant_id' => $a['merchant']->id,
            'branch_id' => null,
            'supplier_id' => $supplierId,
            'document_number' => 'PI-20270101-001',
            'supplier_invoice_number' => 'SUP-001',
            'invoice_date' => '2027-01-01',
            'status' => 'posted',
            'payment_status' => 'unpaid',
            'items_subtotal' => 500000,
            'discount_amount' => 0,
            'tax_amount' => 55000,
            'grand_total' => 555000,
            'paid_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $purchasePreview = $this->actingAs($a['user'], 'merchant')
            ->getJson('/api/finance/accounting-export/preview?preset=accurate&dataset=purchases&date_from=2027-01-01&date_to=2027-01-31');
        $purchasePreview->assertOk()
            ->assertJsonPath('data.source_row_count', 1)
            ->assertJsonPath('data.csv_row_count', 3) // Persediaan, PPN Masukan, Hutang Usaha
            ->assertJsonPath('data.total_amount', 555000);
    }
}
