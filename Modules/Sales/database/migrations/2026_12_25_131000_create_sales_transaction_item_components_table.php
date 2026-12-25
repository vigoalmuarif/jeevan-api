<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales_transaction_item_components')) {
            Schema::create('sales_transaction_item_components', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('sales_transaction_item_id')->constrained('sales_transaction_items')->cascadeOnDelete();
                $table->unsignedBigInteger('product_bundle_group_id')->nullable();
                $table->unsignedBigInteger('product_bundle_item_id')->nullable();
                $table->string('group_name', 120)->nullable();
                $table->unsignedBigInteger('product_id');
                $table->unsignedBigInteger('product_variant_id');
                $table->unsignedBigInteger('product_variant_unit_id');
                $table->string('product_name', 200);
                $table->string('variant_name', 150)->nullable();
                $table->string('unit_name', 60);
                $table->decimal('conversion_value', 15, 4)->default(1);
                $table->decimal('quantity', 15, 4)->default(1);
                $table->decimal('base_quantity', 15, 4)->default(1);
                $table->decimal('upcharge_amount', 15, 2)->default(0);
                $table->decimal('unit_cost', 15, 4)->default(0);
                $table->decimal('total_cogs', 15, 2)->default(0);
                $table->timestamps();

                $table->index(['merchant_id', 'sales_transaction_item_id'], 'stic_merchant_tx_item_idx');
                $table->index(['merchant_id', 'product_variant_id'], 'stic_merchant_variant_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_transaction_item_components');
    }
};
