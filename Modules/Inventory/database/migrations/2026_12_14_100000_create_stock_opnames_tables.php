<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_number', 40);
            $table->string('session_group_code', 40)->nullable();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->date('opname_date');
            $table->string('opname_type', 20)->default('full');
            $table->string('count_mode', 20)->default('guided');
            $table->string('reconciliation_mode', 30)->default('delta_from_count_time');
            $table->json('scope_filters')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['merchant_id', 'document_number'], 'stock_opnames_merchant_doc_unique');
            $table->index(['merchant_id', 'status', 'opname_date'], 'stock_opnames_merchant_status_date_idx');
            $table->index(['merchant_id', 'warehouse_id', 'status'], 'stock_opnames_merchant_wh_status_idx');
            $table->index(['merchant_id', 'session_group_code'], 'stock_opnames_merchant_group_idx');
        });

        Schema::create('stock_opname_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->decimal('conversion_rate', 15, 4)->default(1);
            $table->boolean('is_batch_tracked')->default(false);
            $table->decimal('system_quantity', 15, 4)->default(0);
            $table->decimal('system_avg_cost', 18, 4)->default(0);
            $table->decimal('counted_unit_quantity', 15, 4)->nullable();
            $table->decimal('counted_base_quantity', 15, 4)->nullable();
            $table->decimal('variance_base_quantity', 15, 4)->nullable();
            $table->decimal('posted_delta_quantity', 15, 4)->nullable();
            $table->decimal('variance_value', 18, 4)->nullable();
            $table->boolean('has_batch_drift')->default(false);
            $table->decimal('unbatched_system_quantity', 15, 4)->default(0);
            $table->string('count_status', 20)->default('pending');
            $table->timestamp('counted_at')->nullable();
            $table->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recount_note', 255)->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['stock_opname_id', 'product_variant_id'], 'stock_opname_items_unique_variant');
            $table->index(['merchant_id', 'stock_opname_id', 'count_status'], 'stock_opname_items_opname_status_idx');
            $table->index(['merchant_id', 'product_variant_id'], 'stock_opname_items_variant_idx');
        });

        Schema::create('stock_opname_item_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('stock_opname_item_id')->constrained('stock_opname_items')->cascadeOnDelete();
            $table->foreignId('stock_batch_id')->nullable()->constrained('stock_batches')->nullOnDelete();
            $table->string('batch_number', 80)->nullable();
            $table->date('expiry_date');
            $table->decimal('system_quantity', 15, 4)->default(0);
            $table->decimal('counted_quantity', 15, 4)->nullable();
            $table->decimal('variance_quantity', 15, 4)->nullable();
            $table->boolean('is_new_batch')->default(false);
            $table->string('expired_action', 20)->default('keep_expired');
            $table->foreignId('writeoff_id')->nullable()->constrained('stock_expiry_writeoffs')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['stock_opname_item_id', 'expiry_date'], 'stock_opname_item_batches_unique_expiry');
            $table->index(['merchant_id', 'stock_opname_item_id'], 'stock_opname_item_batches_item_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_opname_item_batches');
        Schema::dropIfExists('stock_opname_items');
        Schema::dropIfExists('stock_opnames');
    }
};
