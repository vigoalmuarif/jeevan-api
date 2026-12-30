<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cash_bank_accounts') && ! Schema::hasColumn('cash_bank_accounts', 'current_balance')) {
            Schema::table('cash_bank_accounts', function (Blueprint $table) {
                $table->decimal('current_balance', 15, 2)->default(0)->after('opening_balance');
            });

            DB::table('cash_bank_accounts')->update([
                'current_balance' => DB::raw('opening_balance'),
            ]);
        }

        if (! Schema::hasTable('cash_transactions')) {
            Schema::create('cash_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->foreignId('cash_bank_account_id')->constrained('cash_bank_accounts')->restrictOnDelete();
                $table->string('transaction_number', 40);
                $table->string('direction', 10); // in | out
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
                $table->foreignId('counterparty_account_id')->nullable()->constrained('cash_bank_accounts')->nullOnDelete();
                $table->string('description', 500)->nullable();
                $table->string('status', 20)->default('posted'); // posted | voided
                $table->timestamp('voided_at')->nullable();
                $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('void_reason', 255)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['merchant_id', 'transaction_number'], 'cash_transactions_merchant_number_unique');
                $table->index(['merchant_id', 'cash_bank_account_id', 'transacted_at'], 'cash_transactions_account_date_idx');
                $table->index(['merchant_id', 'reference_type', 'reference_id'], 'cash_transactions_reference_idx');
                $table->index(['merchant_id', 'transfer_group_code'], 'cash_transactions_transfer_group_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_transactions');

        if (Schema::hasTable('cash_bank_accounts') && Schema::hasColumn('cash_bank_accounts', 'current_balance')) {
            Schema::table('cash_bank_accounts', function (Blueprint $table) {
                $table->dropColumn('current_balance');
            });
        }
    }
};
