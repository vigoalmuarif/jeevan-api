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
        if (! Schema::hasTable('goods_receipts')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX IF NOT EXISTS goods_receipts_merchant_branch_index ON goods_receipts (merchant_id, branch_id) WHERE deleted_at IS NULL');
            DB::statement('CREATE INDEX IF NOT EXISTS goods_receipts_merchant_grand_total_index ON goods_receipts (merchant_id, grand_total) WHERE deleted_at IS NULL');
            DB::statement('CREATE INDEX IF NOT EXISTS goods_receipts_merchant_created_at_index ON goods_receipts (merchant_id, created_at) WHERE deleted_at IS NULL');
            DB::statement("CREATE INDEX IF NOT EXISTS goods_receipts_merchant_uninvoiced_supplier_index ON goods_receipts (merchant_id, supplier_id, receipt_date) WHERE status = 'posted' AND purchase_invoice_id IS NULL AND deleted_at IS NULL");

            return;
        }

        Schema::table('goods_receipts', function (Blueprint $table) {
            if (! Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_branch_index')) {
                $table->index(['merchant_id', 'branch_id'], 'goods_receipts_merchant_branch_index');
            }
            if (! Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_grand_total_index')) {
                $table->index(['merchant_id', 'grand_total'], 'goods_receipts_merchant_grand_total_index');
            }
            if (! Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_created_at_index')) {
                $table->index(['merchant_id', 'created_at'], 'goods_receipts_merchant_created_at_index');
            }
            if (! Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_uninvoiced_supplier_index')) {
                $table->index(['merchant_id', 'supplier_id', 'receipt_date'], 'goods_receipts_merchant_uninvoiced_supplier_index');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('goods_receipts')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS goods_receipts_merchant_branch_index');
            DB::statement('DROP INDEX IF EXISTS goods_receipts_merchant_grand_total_index');
            DB::statement('DROP INDEX IF EXISTS goods_receipts_merchant_created_at_index');
            DB::statement('DROP INDEX IF EXISTS goods_receipts_merchant_uninvoiced_supplier_index');

            return;
        }

        Schema::table('goods_receipts', function (Blueprint $table) {
            if (Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_branch_index')) {
                $table->dropIndex('goods_receipts_merchant_branch_index');
            }
            if (Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_grand_total_index')) {
                $table->dropIndex('goods_receipts_merchant_grand_total_index');
            }
            if (Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_created_at_index')) {
                $table->dropIndex('goods_receipts_merchant_created_at_index');
            }
            if (Schema::hasIndex('goods_receipts', 'goods_receipts_merchant_uninvoiced_supplier_index')) {
                $table->dropIndex('goods_receipts_merchant_uninvoiced_supplier_index');
            }
        });
    }
};
