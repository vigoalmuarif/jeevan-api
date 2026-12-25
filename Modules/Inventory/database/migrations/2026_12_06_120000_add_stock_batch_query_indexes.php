<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Composite indexes berawalan merchant_id untuk monitoring & KPI Batch & Kedaluwarsa
 * serta Lot Traceability pada stock_mutation_batches.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_batches')) {
            Schema::table('stock_batches', function (Blueprint $table) {
                $table->index(
                    ['merchant_id', 'expiry_date', 'qty_remaining'],
                    'stock_batches_merchant_expiry_qty_index'
                );
                $table->index(
                    ['merchant_id', 'warehouse_id', 'expiry_date'],
                    'stock_batches_merchant_warehouse_expiry_index'
                );
            });
        }

        if (Schema::hasTable('stock_mutation_batches')) {
            Schema::table('stock_mutation_batches', function (Blueprint $table) {
                $table->index(
                    ['merchant_id', 'stock_batch_id'],
                    'stock_mutation_batches_merchant_batch_index'
                );
                $table->index(
                    ['merchant_id', 'stock_mutation_id'],
                    'stock_mutation_batches_merchant_mutation_index'
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('stock_mutation_batches')) {
            Schema::table('stock_mutation_batches', function (Blueprint $table) {
                $table->dropIndex('stock_mutation_batches_merchant_batch_index');
                $table->dropIndex('stock_mutation_batches_merchant_mutation_index');
            });
        }

        if (Schema::hasTable('stock_batches')) {
            Schema::table('stock_batches', function (Blueprint $table) {
                $table->dropIndex('stock_batches_merchant_expiry_qty_index');
                $table->dropIndex('stock_batches_merchant_warehouse_expiry_index');
            });
        }
    }
};
