<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Enums\CashTransactionType;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Services\CashLedgerService;
use Modules\Merchant\Models\Merchant;
use Modules\User\Models\User;
use Tests\TestCase;

class CashLedgerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();
        Cache::flush();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        Cache::flush();
        parent::tearDown();
    }

    public function test_records_manual_cash_in_out_updates_balances_and_voids_cleanly(): void
    {
        $owner = User::query()->findOrFail(10);

        // 1. Kas Masuk 500.000 ke Kas Toko (saldo awal 1.000.000 -> 1.500.000)
        $inRes = $this->actingAs($owner, 'merchant')
            ->postJson('/api/cash-transactions', [
                'cash_bank_account_id' => 1,
                'transaction_type' => 'cash_in',
                'category' => 'Setoran Modal',
                'amount' => 500000,
                'description' => 'Tambahan modal kas harian',
            ])
            ->assertCreated()
            ->assertJsonPath('data.direction', 'in')
            ->assertJsonPath('data.balance_before', 1000000)
            ->assertJsonPath('data.balance_after', 1500000);

        $inTxId = (int) $inRes->json('data.id');

        // 2. Kas Keluar 200.000 (1.500.000 -> 1.300.000)
        $this->actingAs($owner, 'merchant')
            ->postJson('/api/cash-transactions', [
                'cash_bank_account_id' => 1,
                'transaction_type' => 'cash_out',
                'category' => 'Operasional',
                'amount' => 200000,
                'description' => 'Bayar listrik toko',
            ])
            ->assertCreated()
            ->assertJsonPath('data.direction', 'out')
            ->assertJsonPath('data.balance_after', 1300000);

        // 3. Void Kas Masuk 500.000 -> saldo kembali 800.000
        $this->actingAs($owner, 'merchant')
            ->postJson("/api/cash-transactions/{$inTxId}/void", [
                'reason' => 'Salah input nominal setoran',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided');

        $bal = (float) DB::table('cash_bank_accounts')->where('id', 1)->value('current_balance');
        $this->assertEquals(800000.0, $bal);
    }

    public function test_atomic_transfer_between_accounts_and_paired_void_reversal(): void
    {
        $owner = User::query()->findOrFail(10);

        // Transfer 400.000 dari Kas Toko (1.000.000) ke BCA (5.000.000)
        $transferRes = $this->actingAs($owner, 'merchant')
            ->postJson('/api/cash-transactions/transfer', [
                'from_account_id' => 1,
                'to_account_id' => 2,
                'amount' => 400000,
                'description' => 'Setor kas ke rekening BCA',
            ])
            ->assertCreated()
            ->assertJsonPath('data.out_transaction.balance_after', 600000)
            ->assertJsonPath('data.in_transaction.balance_after', 5400000);

        $outTxId = (int) $transferRes->json('data.out_transaction.id');

        // Void salah satu sisi transfer -> KEDUA sisi otomatis dibalikkan!
        $this->actingAs($owner, 'merchant')
            ->postJson("/api/cash-transactions/{$outTxId}/void", [
                'reason' => 'Salah rekening tujuan',
            ])
            ->assertOk();

        $this->assertEquals(1000000.0, (float) DB::table('cash_bank_accounts')->where('id', 1)->value('current_balance'));
        $this->assertEquals(5000000.0, (float) DB::table('cash_bank_accounts')->where('id', 2)->value('current_balance'));
    }

    public function test_blocks_direct_void_of_system_purchase_refund_and_reverses_via_reference(): void
    {
        $owner = User::query()->findOrFail(10);
        $merchant = Merchant::query()->findOrFail(1);
        MerchantContext::set($merchant);

        $ledger = app(CashLedgerService::class);
        $tx = DB::transaction(fn () => $ledger->recordMutation(
            accountId: 1,
            direction: 'in',
            type: CashTransactionType::PurchaseRefund,
            amount: 350000,
            referenceType: 'purchase_return',
            referenceId: 77,
            referenceNumber: 'PR-20261231-0001',
            description: 'Refund retur pembelian',
        ));

        $this->assertEquals(1350000.0, (float) DB::table('cash_bank_accounts')->where('id', 1)->value('current_balance'));

        // Direct void from Cash Ledger MUST be rejected 422
        $this->actingAs($owner, 'merchant')
            ->postJson("/api/cash-transactions/{$tx->id}/void", ['reason' => 'Coba void langsung'])
            ->assertUnprocessable();

        // System reverseByReference (called from PurchaseReturnService::void()) restores balance
        MerchantContext::set($merchant);
        $reversedCount = DB::transaction(fn () => $ledger->reverseByReference('purchase_return', 77, 'Void retur pembelian'));
        $this->assertSame(1, $reversedCount);
        $this->assertEquals(1000000.0, (float) DB::table('cash_bank_accounts')->where('id', 1)->value('current_balance'));
    }

    public function test_enforces_merchant_isolation_and_csv_export_formula_safety(): void
    {
        $ownerA = User::query()->findOrFail(10);
        $ownerB = User::query()->findOrFail(20);

        $this->actingAs($ownerA, 'merchant')
            ->postJson('/api/cash-transactions', [
                'cash_bank_account_id' => 1,
                'transaction_type' => 'cash_in',
                'amount' => 100000,
                'description' => '=CMD|calc',
            ])
            ->assertCreated();

        $txB = $this->actingAs($ownerB, 'merchant')
            ->postJson('/api/cash-transactions', [
                'cash_bank_account_id' => 3,
                'transaction_type' => 'cash_in',
                'amount' => 999000,
                'description' => 'Kas Rahasia Merchant B',
            ])
            ->assertCreated();

        $txBId = (int) $txB->json('data.id');

        // Merchant A cannot see or void Merchant B's transactions
        $listA = $this->actingAs($ownerA, 'merchant')
            ->getJson('/api/cash-transactions')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->assertNotContains($txBId, collect($listA->json('data'))->pluck('id')->all());

        $this->actingAs($ownerA, 'merchant')
            ->postJson("/api/cash-transactions/{$txBId}/void", ['reason' => 'Coba void merchant lain'])
            ->assertNotFound();

        // CSV Export neutralizes formula & excludes Merchant B
        $csvRes = $this->actingAs($ownerA, 'merchant')
            ->get('/api/cash-transactions/export')
            ->assertOk();

        $body = (string) $csvRes->getContent();
        $this->assertStringContainsString('"\'=CMD|calc"', $body);
        $this->assertStringNotContainsString('Kas Rahasia Merchant B', $body);
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('status')->default('active');
            $table->string('timezone')->default('Asia/Jakarta');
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
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->string('active_session_id', 100)->nullable();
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

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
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
            $table->decimal('current_balance', 15, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('cash_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('cash_bank_account_id');
            $table->string('transaction_number', 40);
            $table->string('direction', 10);
            $table->string('transaction_type', 32);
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
    }

    private function seedFixtures(): void
    {
        $now = Carbon::now('UTC');

        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Warung Madura 45', 'slug' => 'warung-45', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Toko Sebelah', 'slug' => 'toko-sebelah', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('roles')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'owner', 'guard_name' => 'merchant'],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'owner', 'guard_name' => 'merchant'],
        ]);

        DB::table('users')->insert([
            ['id' => 10, 'merchant_id' => 1, 'name' => 'Owner A', 'email' => 'owner@w45.test', 'password' => Hash::make('secret123'), 'is_active' => true],
            ['id' => 20, 'merchant_id' => 2, 'name' => 'Owner B', 'email' => 'owner@sebelah.test', 'password' => Hash::make('secret123'), 'is_active' => true],
        ]);

        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => User::class, 'model_id' => 10, 'merchant_id' => 1],
            ['role_id' => 2, 'model_type' => User::class, 'model_id' => 20, 'merchant_id' => 2],
        ]);

        DB::table('cash_bank_accounts')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'KAS-01', 'name' => 'Kas Toko Utama', 'account_type' => 'cash', 'opening_balance' => 1000000, 'current_balance' => 1000000, 'is_default' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'code' => 'BCA-01', 'name' => 'Bank BCA Bisnis', 'account_type' => 'bank', 'opening_balance' => 5000000, 'current_balance' => 5000000, 'is_default' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 2, 'code' => 'KAS-B', 'name' => 'Kas Merchant B', 'account_type' => 'cash', 'opening_balance' => 2000000, 'current_balance' => 2000000, 'is_default' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }
}
