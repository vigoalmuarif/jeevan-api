<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_bundles')) {
            Schema::create('product_bundles', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->string('bundle_type', 20)->default('fixed'); // fixed | configurable
                $table->string('pricing_mode', 30)->default('fixed_price'); // fixed_price | sum_minus_discount
                $table->string('discount_type', 20)->nullable(); // percentage | fixed
                $table->decimal('discount_value', 15, 2)->default(0);
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['merchant_id', 'product_id'], 'product_bundles_merchant_product_unique');
                $table->index(['merchant_id', 'bundle_type', 'is_active'], 'product_bundles_merchant_type_active_idx');
            });
        }

        if (! Schema::hasTable('product_bundle_groups')) {
            Schema::create('product_bundle_groups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('product_bundle_id')->constrained('product_bundles')->cascadeOnDelete();
                $table->string('name', 120);
                $table->unsignedSmallInteger('min_select')->default(1);
                $table->unsignedSmallInteger('max_select')->default(1);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['merchant_id', 'product_bundle_id'], 'pbg_merchant_bundle_idx');
            });
        }

        if (! Schema::hasTable('product_bundle_items')) {
            Schema::create('product_bundle_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('product_bundle_id')->constrained('product_bundles')->cascadeOnDelete();
                $table->foreignId('product_bundle_group_id')->nullable()->constrained('product_bundle_groups')->cascadeOnDelete();
                $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();
                $table->foreignId('product_variant_unit_id')->constrained('product_variant_units')->restrictOnDelete();
                $table->decimal('quantity', 15, 4)->default(1);
                $table->decimal('upcharge_amount', 15, 2)->default(0);
                $table->boolean('is_default')->default(false);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['merchant_id', 'product_bundle_id'], 'pbi_merchant_bundle_idx');
                $table->index(['merchant_id', 'product_bundle_group_id'], 'pbi_merchant_group_idx');
                $table->index(['merchant_id', 'product_variant_id'], 'pbi_merchant_variant_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_bundle_items');
        Schema::dropIfExists('product_bundle_groups');
        Schema::dropIfExists('product_bundles');
    }
};
