<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('cash_bank_account_id')->nullable()->constrained('cash_bank_accounts')->nullOnDelete();
            $table->string('code', 32);
            $table->string('name', 100);
            $table->string('category', 30)->default('cash');
            $table->string('scope', 20)->default('both');
            $table->decimal('mdr_rate', 5, 2)->default(0);
            $table->decimal('fixed_fee', 15, 2)->default(0);
            $table->boolean('requires_reference')->default(false);
            $table->boolean('is_default_sales')->default(false);
            $table->boolean('is_default_purchase')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['merchant_id', 'code'], 'payment_methods_merchant_code_unique');
            $table->index(['merchant_id', 'is_active', 'scope'], 'payment_methods_merchant_active_scope_idx');
            $table->index(['merchant_id', 'cash_bank_account_id'], 'payment_methods_merchant_account_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};
