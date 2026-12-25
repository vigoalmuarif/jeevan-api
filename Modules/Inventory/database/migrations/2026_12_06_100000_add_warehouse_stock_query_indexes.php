<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Composite & partial indexes untuk mengoptimalkan performa menu Stok Produk
 * (filtering gudang/status stok, sorting mutasi terakhir, reverse-lookup cabang dari gudang,
 * serta agregasi In-Transit transfer dan On-Order PO tanpa sequential scan).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('warehouse_stocks')) {
            Schema::table('warehouse_stocks', function (Blueprint $table) {
                $table->index(
                    ['merchant_id', 'warehouse_id', 'quantity'],
                    'warehouse_stocks_merchant_warehouse_qty_index'
                );
                $table->index(
                    ['merchant_id', 'last_mutated_at'],
                    'warehouse_stocks_merchant_last_mutated_index'
                );
            });
        }

        if (Schema::hasTable('branch_warehouses')) {
            Schema::table('branch_warehouses', function (Blueprint $table) {
                $table->index(
                    ['merchant_id', 'warehouse_id', 'is_active'],
                    'branch_warehouses_merchant_warehouse_active_index'
                );
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            if (Schema::hasTable('stock_transfers')) {
                DB::statement("
                    CREATE INDEX IF NOT EXISTS stock_transfers_shipped_to_wh_partial_idx
                    ON stock_transfers (merchant_id, to_warehouse_id)
                    WHERE status = 'shipped' AND deleted_at IS NULL
                ");
            }

            if (Schema::hasTable('purchase_orders')) {
                DB::statement("
                    CREATE INDEX IF NOT EXISTS purchase_orders_open_wh_partial_idx
                    ON purchase_orders (merchant_id, warehouse_id)
                    WHERE status IN ('approved', 'partially_received') AND deleted_at IS NULL
                ");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS stock_transfers_shipped_to_wh_partial_idx');
            DB::statement('DROP INDEX IF EXISTS purchase_orders_open_wh_partial_idx');
        }

        if (Schema::hasTable('branch_warehouses')) {
            Schema::table('branch_warehouses', function (Blueprint $table) {
                $table->dropIndex('branch_warehouses_merchant_warehouse_active_index');
            });
        }

        if (Schema::hasTable('warehouse_stocks')) {
            Schema::table('warehouse_stocks', function (Blueprint $table) {
                $table->dropIndex('warehouse_stocks_merchant_warehouse_qty_index');
                $table->dropIndex('warehouse_stocks_merchant_last_mutated_index');
            });
        }
    }
};
