<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('promotions')) {
            Schema::create('promotions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->string('code', 50);
                $table->string('name', 150);
                $table->text('description')->nullable();
                $table->string('promo_type', 30); // item_discount | order_discount | bxgy | mix_match
                $table->string('trigger_mode', 20)->default('automatic'); // automatic | voucher_only
                $table->string('discount_type', 20)->nullable(); // percentage | fixed
                $table->decimal('discount_value', 15, 2)->default(0);
                $table->decimal('max_discount_amount', 15, 2)->nullable();
                $table->decimal('min_order_amount', 15, 2)->nullable();
                $table->decimal('min_order_qty', 15, 4)->nullable();
                $table->json('rules')->nullable();
                $table->integer('priority')->default(10);
                $table->string('stacking_mode', 20)->default('exclusive'); // exclusive | stackable
                $table->boolean('allow_manual_discount_stacking')->default(true);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->json('active_days')->nullable(); // ISO-8601 1..7 (Mon..Sun)
                $table->string('active_time_start', 5)->nullable(); // HH:MM in merchant timezone
                $table->string('active_time_end', 5)->nullable(); // HH:MM in merchant timezone
                $table->unsignedInteger('max_uses_total')->nullable();
                $table->unsignedInteger('used_count')->default(0);
                $table->unsignedInteger('max_uses_per_customer')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['merchant_id', 'code', 'deleted_at'], 'promotions_merchant_code_unique');
                $table->index(['merchant_id', 'is_active', 'trigger_mode'], 'promotions_merchant_active_trigger_idx');
                $table->index(['merchant_id', 'promo_type', 'priority'], 'promotions_merchant_type_priority_idx');
            });
        }

        if (! Schema::hasTable('promotion_scopes')) {
            Schema::create('promotion_scopes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('promotion_id')->constrained('promotions')->cascadeOnDelete();
                $table->string('scope_type', 30); // branch | order_type | price_list
                $table->string('scope_value', 60);
                $table->string('mode', 10)->default('include'); // include | exclude
                $table->timestamps();

                $table->index(['merchant_id', 'promotion_id', 'scope_type'], 'promotion_scopes_lookup_idx');
            });
        }

        if (! Schema::hasTable('promotion_targets')) {
            Schema::create('promotion_targets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('promotion_id')->constrained('promotions')->cascadeOnDelete();
                $table->string('role', 20)->default('buy_condition'); // buy_condition | get_reward
                $table->string('target_type', 30); // all | product | product_variant | category | brand
                $table->unsignedBigInteger('target_id')->nullable();
                $table->timestamps();

                $table->index(['merchant_id', 'promotion_id', 'role'], 'promotion_targets_lookup_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_targets');
        Schema::dropIfExists('promotion_scopes');
        Schema::dropIfExists('promotions');
    }
};
