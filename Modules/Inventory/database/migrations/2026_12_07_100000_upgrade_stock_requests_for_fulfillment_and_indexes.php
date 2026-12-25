<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_requests', function (Blueprint $table) {
            $table->index(['merchant_id', 'status', 'request_date'], 'stock_requests_merchant_status_date_idx');
            $table->index(['merchant_id', 'destination_warehouse_id', 'status'], 'stock_requests_merchant_dest_status_idx');
        });

        if (! Schema::hasColumn('stock_request_items', 'procured_base_quantity')) {
            Schema::table('stock_request_items', function (Blueprint $table) {
                $table->decimal('procured_base_quantity', 20, 4)
                    ->default(0)
                    ->after('transferred_base_quantity');
            });
        }

        if (Schema::hasTable('purchase_requests') && ! Schema::hasColumn('purchase_requests', 'stock_request_id')) {
            Schema::table('purchase_requests', function (Blueprint $table) {
                $table->foreignId('stock_request_id')
                    ->nullable()
                    ->after('warehouse_id')
                    ->constrained('stock_requests')
                    ->nullOnDelete();
                $table->index(['merchant_id', 'stock_request_id'], 'purchase_requests_merchant_stock_request_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('purchase_requests') && Schema::hasColumn('purchase_requests', 'stock_request_id')) {
            Schema::table('purchase_requests', function (Blueprint $table) {
                $table->dropIndex('purchase_requests_merchant_stock_request_idx');
                $table->dropConstrainedForeignId('stock_request_id');
            });
        }

        if (Schema::hasColumn('stock_request_items', 'procured_base_quantity')) {
            Schema::table('stock_request_items', function (Blueprint $table) {
                $table->dropColumn('procured_base_quantity');
            });
        }

        Schema::table('stock_requests', function (Blueprint $table) {
            $table->dropIndex('stock_requests_merchant_status_date_idx');
            $table->dropIndex('stock_requests_merchant_dest_status_idx');
        });
    }
};
