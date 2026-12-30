<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('purchase_returns') && ! Schema::hasColumn('purchase_returns', 'refund_cash_bank_account_id')) {
            Schema::table('purchase_returns', function (Blueprint $table) {
                $table->foreignId('refund_cash_bank_account_id')
                    ->nullable()
                    ->after('refund_method')
                    ->constrained('cash_bank_accounts')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('purchase_returns') && Schema::hasColumn('purchase_returns', 'refund_cash_bank_account_id')) {
            Schema::table('purchase_returns', function (Blueprint $table) {
                $table->dropConstrainedForeignId('refund_cash_bank_account_id');
            });
        }
    }
};
