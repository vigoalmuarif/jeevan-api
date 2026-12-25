<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->foreignId('payment_method_id')
                ->nullable()
                ->after('payment_method')
                ->constrained('payment_methods')
                ->nullOnDelete();
            $table->foreignId('cash_bank_account_id')
                ->nullable()
                ->after('payment_method_id')
                ->constrained('cash_bank_accounts')
                ->nullOnDelete();
            $table->string('payment_method_name', 100)->nullable()->after('cash_bank_account_id');

            $table->index(['merchant_id', 'payment_method_id'], 'purchase_payments_merchant_method_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->dropIndex('purchase_payments_merchant_method_id_idx');
            $table->dropConstrainedForeignId('cash_bank_account_id');
            $table->dropConstrainedForeignId('payment_method_id');
            $table->dropColumn('payment_method_name');
        });
    }
};
