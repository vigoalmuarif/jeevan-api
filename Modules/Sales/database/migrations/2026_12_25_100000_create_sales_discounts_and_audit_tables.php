<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales_discounts')) {
            Schema::create('sales_discounts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->string('code', 50);
                $table->string('name', 120);
                $table->text('description')->nullable();
                $table->string('scope', 20)->default('both'); // item | order | both
                $table->string('discount_type', 20)->default('percentage'); // percentage | fixed
                $table->decimal('discount_value', 15, 2)->default(0);
                $table->decimal('max_discount_amount', 15, 2)->nullable();
                $table->decimal('min_order_amount', 15, 2)->nullable();
                $table->boolean('requires_pin')->default(false);
                $table->boolean('requires_reason')->default(false);
                $table->json('branch_ids')->nullable();
                $table->json('order_types')->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('sort_order')->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['merchant_id', 'code', 'deleted_at'], 'sales_discounts_merchant_code_unique');
                $table->index(['merchant_id', 'is_active', 'scope'], 'sales_discounts_merchant_active_scope_idx');
            });
        }

        if (! Schema::hasTable('sales_transaction_discounts')) {
            Schema::create('sales_transaction_discounts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('sales_transaction_id')->constrained('sales_transactions')->cascadeOnDelete();
                $table->foreignId('sales_transaction_item_id')->nullable()->constrained('sales_transaction_items')->cascadeOnDelete();
                $table->string('source_type', 30); // manual_ad_hoc | manual_preset | promotion | voucher | bundle
                $table->unsignedBigInteger('source_id')->nullable();
                $table->string('source_code', 80)->nullable();
                $table->string('name', 150);
                $table->string('scope', 20); // item | order
                $table->string('discount_type', 20); // percentage | fixed
                $table->decimal('discount_value', 15, 2)->default(0);
                $table->decimal('discount_amount', 15, 2)->default(0);
                $table->unsignedBigInteger('reason_code_id')->nullable();
                $table->string('reason_note', 255)->nullable();
                $table->unsignedBigInteger('authorized_by')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['merchant_id', 'sales_transaction_id'], 'sales_tx_discounts_merchant_tx_idx');
                $table->index(['merchant_id', 'source_type', 'source_id'], 'sales_tx_discounts_source_idx');
            });
        }

        if (Schema::hasTable('sales_transaction_items') && ! Schema::hasColumn('sales_transaction_items', 'order_discount_allocated')) {
            Schema::table('sales_transaction_items', function (Blueprint $table) {
                $table->decimal('order_discount_allocated', 15, 2)->default(0)->after('discount_amount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales_transaction_items') && Schema::hasColumn('sales_transaction_items', 'order_discount_allocated')) {
            Schema::table('sales_transaction_items', function (Blueprint $table) {
                $table->dropColumn('order_discount_allocated');
            });
        }

        Schema::dropIfExists('sales_transaction_discounts');
        Schema::dropIfExists('sales_discounts');
    }
};
