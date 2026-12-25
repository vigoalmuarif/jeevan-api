<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Composite index untuk mempercepat agregasi sisa kuantitas retur (getReturnedQuantities),
 * daftar GR yang masih dapat diretur (getReturnableReceipts), serta alokasi otomatis retur
 * saat posting faktur pembelian (PurchaseInvoiceService::post).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('purchase_returns')) {
            Schema::table('purchase_returns', function (Blueprint $table) {
                $table->index(
                    ['merchant_id', 'goods_receipt_id', 'status'],
                    'purchase_returns_merchant_receipt_status_index'
                );
            });
        }

        if (Schema::hasTable('purchase_return_items')) {
            Schema::table('purchase_return_items', function (Blueprint $table) {
                $table->index(
                    ['merchant_id', 'goods_receipt_item_id'],
                    'purchase_return_items_merchant_gr_item_index'
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('purchase_returns')) {
            Schema::table('purchase_returns', function (Blueprint $table) {
                $table->dropIndex('purchase_returns_merchant_receipt_status_index');
            });
        }

        if (Schema::hasTable('purchase_return_items')) {
            Schema::table('purchase_return_items', function (Blueprint $table) {
                $table->dropIndex('purchase_return_items_merchant_gr_item_index');
            });
        }
    }
};
