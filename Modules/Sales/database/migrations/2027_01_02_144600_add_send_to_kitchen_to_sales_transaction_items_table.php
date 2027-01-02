<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_transaction_items', function (Blueprint $table) {
            if (! Schema::hasColumn('sales_transaction_items', 'send_to_kitchen')) {
                $afterCol = Schema::hasColumn('sales_transaction_items', 'is_held_for_kitchen')
                    ? 'is_held_for_kitchen'
                    : 'notes';
                $table->boolean('send_to_kitchen')->default(true)->after($afterCol);
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales_transaction_items', function (Blueprint $table) {
            if (Schema::hasColumn('sales_transaction_items', 'send_to_kitchen')) {
                $table->dropColumn('send_to_kitchen');
            }
        });
    }
};
