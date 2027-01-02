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
use Modules\Core\Models\CashBankAccount;
use Modules\Core\Models\CashTransaction;
use Modules\Core\Models\PrintTemplate;
use Modules\Inventory\Models\StockOpname;
use Modules\Inventory\Models\StockRequest;
use Modules\Inventory\Models\StockTransfer;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\MerchantModule;
use Modules\Merchant\Models\Module;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DocumentPdfTest extends TestCase
{
    private Module $inventoryModule;

    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires isolated in-memory SQLite database.');
        }

        $this->createSchema();
        $this->seedPermissionsAndModules();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        $tables = [
            'stock_opname_items',
            'stock_opnames',
            'stock_transfer_items',
            'stock_transfers',
            'stock_request_items',
            'stock_requests',
            'cash_transactions',
            'cash_bank_accounts',
            'print_template_assignments',
            'print_templates',
            'warehouses',
            'branches',
            'model_has_permissions',
            'model_has_roles',
            'role_has_permissions',
            'permissions',
            'roles',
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
            $table->string('ulid')->nullable()->unique();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('name');
            $table->string('email');
            $table->string('signature_path', 255)->nullable();
            $table->string('signature_title', 80)->nullable();
            $table->string('password');
            $table->boolean('is_active')->default(true);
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

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
            $table->primary(['merchant_id', 'role_id', 'model_id', 'model_type']);
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
            $table->primary(['merchant_id', 'permission_id', 'model_id', 'model_type']);
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system_outlet')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('print_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('name', 120);
            $table->string('paper_size', 30);
            $table->string('layout_variant', 30)->default('classic');
            $table->json('config')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('print_template_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('scope_type', 20);
            $table->unsignedBigInteger('scope_id');
            $table->foreignId('print_template_id')->constrained('print_templates')->cascadeOnDelete();
            $table->json('overrides')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('cash_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('type')->default('cash');
            $table->decimal('current_balance', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('cash_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('cash_bank_account_id')->constrained('cash_bank_accounts')->cascadeOnDelete();
            $table->unsignedBigInteger('counterparty_account_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('transaction_number')->nullable();
            $table->string('transaction_type')->default('manual_in');
            $table->string('direction')->default('in');
            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('balance_before', 15, 2)->default(0);
            $table->decimal('balance_after', 15, 2)->default(0);
            $table->string('category')->nullable();
            $table->text('description')->nullable();
            $table->string('reference_number')->nullable();
            $table->timestamp('transacted_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_number');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('destination_warehouse_id')->nullable();
            $table->unsignedBigInteger('source_warehouse_id')->nullable();
            $table->date('request_date')->nullable();
            $table->date('expected_date')->nullable();
            $table->string('status')->default('draft');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stock_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('stock_request_id')->constrained('stock_requests')->cascadeOnDelete();
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->decimal('unit_quantity', 15, 4)->default(1);
            $table->decimal('conversion_rate', 15, 6)->default(1);
            $table->decimal('base_quantity', 15, 4)->default(1);
            $table->decimal('approved_base_quantity', 15, 4)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_number');
            $table->unsignedBigInteger('stock_request_id')->nullable();
            $table->unsignedBigInteger('from_warehouse_id')->nullable();
            $table->unsignedBigInteger('to_warehouse_id')->nullable();
            $table->date('transfer_date')->nullable();
            $table->string('status')->default('draft');
            $table->text('notes')->nullable();
            $table->text('receive_notes')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->unsignedBigInteger('shipped_by')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->decimal('unit_quantity', 15, 4)->default(1);
            $table->decimal('conversion_rate', 15, 6)->default(1);
            $table->decimal('base_quantity', 15, 4)->default(1);
            $table->decimal('received_base_quantity', 15, 4)->nullable();
            $table->decimal('variance_base_quantity', 15, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_number');
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->date('opname_date')->nullable();
            $table->string('opname_type')->default('full');
            $table->string('count_mode')->default('guided');
            $table->string('reconciliation_mode')->default('delta_from_count_time');
            $table->string('status')->default('draft');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stock_opname_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->cascadeOnDelete();
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->decimal('system_quantity', 15, 4)->default(0);
            $table->decimal('counted_base_quantity', 15, 4)->nullable();
            $table->decimal('variance_base_quantity', 15, 4)->nullable();
            $table->decimal('variance_value', 15, 4)->nullable();
            $table->timestamps();
        });
    }

    private function seedPermissionsAndModules(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'core.setting.view',
            'inventory.transfer.view',
            'inventory.request.view',
            'inventory.opname.view',
        ] as $perm) {
            Permission::query()->create(['name' => $perm, 'guard_name' => 'merchant']);
        }

        $this->inventoryModule = Module::query()->create([
            'code' => 'inventory',
            'name' => 'Inventory',
            'category' => 'core',
            'is_active' => true,
        ]);
    }

    /**
     * @return array{merchant: Merchant, owner: User, staff: User, branch: Branch, whFrom: Warehouse, whTo: Warehouse}
     */
    private function createFixture(string $suffix, bool $enableInventory = true): array
    {
        $merchant = Merchant::query()->create([
            'ulid' => (string) Str::ulid(),
            'name' => "Merchant {$suffix}",
            'slug' => "merchant-{$suffix}",
            'email' => "owner-{$suffix}@example.com",
            'status' => 'active',
        ]);

        MerchantModule::query()->create([
            'merchant_id' => $merchant->id,
            'module_id' => $this->inventoryModule->id,
            'is_active' => $enableInventory,
            'source' => 'override',
        ]);

        Cache::flush();

        $owner = User::query()->create([
            'ulid' => (string) Str::ulid(),
            'merchant_id' => $merchant->id,
            'name' => "Owner {$suffix}",
            'email' => "owner-{$suffix}@example.com",
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);

        $staff = User::query()->create([
            'ulid' => (string) Str::ulid(),
            'merchant_id' => $merchant->id,
            'name' => "Staff {$suffix}",
            'email' => "staff-{$suffix}@example.com",
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);

        setPermissionsTeamId($merchant->id);
        $ownerRole = Role::query()->create([
            'merchant_id' => $merchant->id,
            'name' => 'owner',
            'guard_name' => 'merchant',
        ]);
        $owner->assignRole($ownerRole);

        $branch = Branch::query()->create([
            'merchant_id' => $merchant->id,
            'code' => "BR-{$suffix}",
            'name' => "Cabang {$suffix}",
            'is_main' => true,
            'is_active' => true,
        ]);

        $whFrom = Warehouse::query()->create([
            'merchant_id' => $merchant->id,
            'code' => "WH-{$suffix}-1",
            'name' => "Gudang Pusat {$suffix}",
            'is_active' => true,
        ]);

        $whTo = Warehouse::query()->create([
            'merchant_id' => $merchant->id,
            'code' => "WH-{$suffix}-2",
            'name' => "Gudang Outlet {$suffix}",
            'is_active' => true,
        ]);

        return compact('merchant', 'owner', 'staff', 'branch', 'whFrom', 'whTo');
    }

    public function test_cash_voucher_and_inventory_pdfs_stream_valid_pdf_and_enforce_isolation(): void
    {
        $a = $this->createFixture('a');
        $b = $this->createFixture('b');

        // Custom merchant print template for cash_voucher (A5 landscape)
        $tpl = new PrintTemplate([
            'document_type' => 'cash_voucher',
            'name' => 'Bukti Kas A5',
            'paper_size' => 'a5_landscape',
            'layout_variant' => 'modern',
            'config' => [
                'branding' => ['footer_lines' => ['Arsip Kasir & Finance']],
                'signatures' => ['Kasir', 'Finance'],
            ],
            'is_default' => true,
            'is_active' => true,
        ]);
        $tpl->merchant_id = $a['merchant']->id;
        $tpl->save();

        // Seed Cash Transaction in Merchant A & B
        $accountA = new CashBankAccount(['code' => 'KAS-1', 'name' => 'Kas Utama A', 'type' => 'cash']);
        $accountA->merchant_id = $a['merchant']->id;
        $accountA->save();

        $cashTxA = new CashTransaction([
            'cash_bank_account_id' => $accountA->id,
            'branch_id' => $a['branch']->id,
            'transaction_number' => 'CASH-20270102-001',
            'transaction_type' => 'cash_in',
            'direction' => 'in',
            'amount' => 500000,
            'balance_before' => 1000000,
            'balance_after' => 1500000,
            'description' => 'Setoran Modal Kasir',
            'transacted_at' => now(),
            'created_by' => $a['owner']->id,
        ]);
        $cashTxA->merchant_id = $a['merchant']->id;
        $cashTxA->save();

        $accountB = new CashBankAccount(['code' => 'KAS-B', 'name' => 'Kas B', 'type' => 'cash']);
        $accountB->merchant_id = $b['merchant']->id;
        $accountB->save();

        $cashTxB = new CashTransaction([
            'cash_bank_account_id' => $accountB->id,
            'transaction_number' => 'CASH-B-001',
            'transaction_type' => 'cash_out',
            'direction' => 'out',
            'amount' => 100000,
            'balance_before' => 500000,
            'balance_after' => 400000,
            'transacted_at' => now(),
        ]);
        $cashTxB->merchant_id = $b['merchant']->id;
        $cashTxB->save();

        // Seed Inventory docs in Merchant A & B
        $transferA = new StockTransfer([
            'document_number' => 'TRF-20270102-001',
            'from_warehouse_id' => $a['whFrom']->id,
            'to_warehouse_id' => $a['whTo']->id,
            'transfer_date' => now()->toDateString(),
            'notes' => 'Kirim rutin mingguan',
        ]);
        $transferA->merchant_id = $a['merchant']->id;
        $transferA->save();

        $requestA = new StockRequest([
            'document_number' => 'SR-20270102-001',
            'branch_id' => $a['branch']->id,
            'source_warehouse_id' => $a['whFrom']->id,
            'destination_warehouse_id' => $a['whTo']->id,
            'request_date' => now()->toDateString(),
            'notes' => 'Stok menipis',
        ]);
        $requestA->merchant_id = $a['merchant']->id;
        $requestA->save();

        $opnameA = new StockOpname([
            'document_number' => 'OPN-20270102-001',
            'warehouse_id' => $a['whFrom']->id,
            'opname_date' => now()->toDateString(),
            'notes' => 'Opname bulanan',
        ]);
        $opnameA->merchant_id = $a['merchant']->id;
        $opnameA->save();

        $transferB = new StockTransfer([
            'document_number' => 'TRF-B-001',
            'from_warehouse_id' => $b['whFrom']->id,
            'to_warehouse_id' => $b['whTo']->id,
            'transfer_date' => now()->toDateString(),
        ]);
        $transferB->merchant_id = $b['merchant']->id;
        $transferB->save();

        $headersA = ['X-Merchant-Id' => (string) $a['merchant']->id];

        // 1. Cash Voucher PDF -> 200 application/pdf
        $cashResp = $this->actingAs($a['owner'], 'merchant')
            ->withHeaders($headersA)
            ->get("/api/cash-transactions/{$cashTxA->id}/pdf");
        $cashResp->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $cashResp->getContent());

        // 2. Stock Transfer PDF -> 200 application/pdf
        $trfResp = $this->actingAs($a['owner'], 'merchant')
            ->withHeaders($headersA)
            ->get("/api/stock-transfers/{$transferA->id}/pdf?download=1");
        $trfResp->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $trfResp->getContent());

        // 3. Stock Request PDF -> 200 application/pdf
        $reqResp = $this->actingAs($a['owner'], 'merchant')
            ->withHeaders($headersA)
            ->get("/api/stock-requests/{$requestA->id}/pdf");
        $reqResp->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $reqResp->getContent());

        // 4. Stock Opname PDF -> 200 application/pdf
        $opnResp = $this->actingAs($a['owner'], 'merchant')
            ->withHeaders($headersA)
            ->get("/api/stock-opnames/{$opnameA->id}/pdf");
        $opnResp->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $opnResp->getContent());

        // 5. Cross-merchant isolation -> 404
        $this->actingAs($a['owner'], 'merchant')
            ->withHeaders($headersA)
            ->get("/api/cash-transactions/{$cashTxB->id}/pdf")
            ->assertNotFound();

        $this->actingAs($a['owner'], 'merchant')
            ->withHeaders($headersA)
            ->get("/api/stock-transfers/{$transferB->id}/pdf")
            ->assertNotFound();

        // 6. Staff without permissions -> 403
        $this->actingAs($a['staff'], 'merchant')
            ->withHeaders($headersA)
            ->get("/api/stock-transfers/{$transferA->id}/pdf")
            ->assertForbidden();

        // 7. Module disabled -> 403 MODULE_NOT_ENTITLED
        $disabled = $this->createFixture('disabled', enableInventory: false);
        $this->actingAs($disabled['owner'], 'merchant')
            ->withHeaders(['X-Merchant-Id' => (string) $disabled['merchant']->id, 'Accept' => 'application/json'])
            ->get("/api/stock-transfers/{$transferA->id}/pdf")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }
}
