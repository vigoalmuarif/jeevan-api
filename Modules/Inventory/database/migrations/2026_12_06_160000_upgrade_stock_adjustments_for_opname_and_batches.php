<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Upgrade dokumen Penyesuaian Stok untuk mendukung:
 * 1. Mode Stock Opname (Physical Count: system_quantity & counted_quantity)
 * 2. Integrasi Batch & Kedaluwarsa pada item penyesuaian masuk (batch_number & expiry_date)
 * 3. Composite indexes berawalan merchant_id untuk query list & filter harian.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_adjustments')) {
            Schema::table('stock_adjustments', function (Blueprint $table) {
                if (! Schema::hasColumn('stock_adjustments', 'adjustment_mode')) {
                    $table->string('adjustment_mode', 20)->default('delta')->after('reason');
                }

                $table->index(
                    ['merchant_id', 'warehouse_id', 'adjustment_date'],
                    'stock_adjustments_merchant_wh_date_index'
                );
                $table->index(
                    ['merchant_id', 'reason', 'status'],
                    'stock_adjustments_merchant_reason_status_index'
                );
            });
        }

        if (Schema::hasTable('stock_adjustment_items')) {
            Schema::table('stock_adjustment_items', function (Blueprint $table) {
                if (! Schema::hasColumn('stock_adjustment_items', 'system_quantity')) {
                    $table->decimal('system_quantity', 18, 4)->nullable()->after('unit_id');
                }
                if (! Schema::hasColumn('stock_adjustment_items', 'counted_quantity')) {
                    $table->decimal('counted_quantity', 18, 4)->nullable()->after('system_quantity');
                }
                if (! Schema::hasColumn('stock_adjustment_items', 'batch_number')) {
                    $table->string('batch_number', 80)->nullable()->after('unit_cost');
                }
                if (! Schema::hasColumn('stock_adjustment_items', 'expiry_date')) {
                    $table->date('expiry_date')->nullable()->after('batch_number');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('stock_adjustment_items')) {
            Schema::table('stock_adjustment_items', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['system_quantity', 'counted_quantity', 'batch_number', 'expiry_date'],
                    fn (string $col) => Schema::hasColumn('stock_adjustment_items', $col)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('stock_adjustments')) {
            Schema::table('stock_adjustments', function (Blueprint $table) {
                $table->dropIndex('stock_adjustments_merchant_wh_date_index');
                $table->dropIndex('stock_adjustments_merchant_reason_status_index');
                if (Schema::hasColumn('stock_adjustments', 'adjustment_mode')) {
                    $table->dropColumn('adjustment_mode');
                }
            });
        }
    }
};
