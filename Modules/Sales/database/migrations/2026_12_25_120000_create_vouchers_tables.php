<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vouchers')) {
            Schema::create('vouchers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('promotion_id')->constrained('promotions')->cascadeOnDelete();
                $table->string('name', 150);
                $table->text('description')->nullable();
                $table->string('code_type', 20)->default('public_single'); // public_single | unique_batch
                $table->string('public_code', 50)->nullable();
                $table->string('code_prefix', 20)->nullable();
                $table->unsignedInteger('total_quota')->nullable();
                $table->unsignedInteger('used_count')->default(0);
                $table->unsignedInteger('per_customer_limit')->nullable();
                $table->boolean('allow_promo_stacking')->default(false);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['merchant_id', 'is_active', 'code_type'], 'vouchers_merchant_active_type_idx');
                $table->index(['merchant_id', 'public_code'], 'vouchers_merchant_public_code_idx');
            });
        }

        if (! Schema::hasTable('voucher_codes')) {
            Schema::create('voucher_codes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('voucher_id')->constrained('vouchers')->cascadeOnDelete();
                $table->string('code', 64);
                $table->string('status', 20)->default('available'); // available | redeemed | voided
                $table->unsignedBigInteger('redeemed_by_customer_id')->nullable();
                $table->unsignedBigInteger('redeemed_transaction_id')->nullable();
                $table->timestamp('redeemed_at')->nullable();
                $table->timestamps();

                $table->unique(['merchant_id', 'code'], 'voucher_codes_merchant_code_unique');
                $table->index(['merchant_id', 'voucher_id', 'status'], 'voucher_codes_lookup_idx');
            });
        }

        if (! Schema::hasTable('voucher_redemptions')) {
            Schema::create('voucher_redemptions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('voucher_id')->constrained('vouchers')->cascadeOnDelete();
                $table->unsignedBigInteger('voucher_code_id')->nullable();
                $table->foreignId('sales_transaction_id')->constrained('sales_transactions')->cascadeOnDelete();
                $table->unsignedBigInteger('customer_id')->nullable();
                $table->string('code_used', 64);
                $table->decimal('discount_amount', 15, 2)->default(0);
                $table->string('status', 20)->default('redeemed'); // redeemed | restored
                $table->timestamp('redeemed_at');
                $table->timestamp('restored_at')->nullable();
                $table->timestamps();

                $table->index(['merchant_id', 'voucher_id', 'customer_id', 'status'], 'voucher_redemptions_customer_idx');
                $table->index(['merchant_id', 'sales_transaction_id', 'status'], 'voucher_redemptions_tx_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_redemptions');
        Schema::dropIfExists('voucher_codes');
        Schema::dropIfExists('vouchers');
    }
};
