<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table): void {
            $table->index(
                ['merchant_id', 'from_warehouse_id', 'status'],
                'stock_transfers_merchant_from_status_idx',
            );
            $table->index(
                ['merchant_id', 'to_warehouse_id', 'status'],
                'stock_transfers_merchant_to_status_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table): void {
            $table->dropIndex('stock_transfers_merchant_from_status_idx');
            $table->dropIndex('stock_transfers_merchant_to_status_idx');
        });
    }
};
