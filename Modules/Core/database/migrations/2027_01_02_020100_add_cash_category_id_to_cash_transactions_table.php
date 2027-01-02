<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cash_transactions') && ! Schema::hasColumn('cash_transactions', 'cash_category_id')) {
            Schema::table('cash_transactions', function (Blueprint $table) {
                $table->foreignId('cash_category_id')
                    ->nullable()
                    ->after('transaction_type')
                    ->constrained('cash_categories')
                    ->nullOnDelete();

                $table->index(
                    ['merchant_id', 'cash_category_id', 'transacted_at'],
                    'cash_transactions_category_date_idx'
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cash_transactions') && Schema::hasColumn('cash_transactions', 'cash_category_id')) {
            Schema::table('cash_transactions', function (Blueprint $table) {
                $table->dropIndex('cash_transactions_category_date_idx');
                $table->dropConstrainedForeignId('cash_category_id');
            });
        }
    }
};
