<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('code', 32);
            $table->string('name', 120);
            $table->string('account_type', 20)->default('cash');
            $table->string('bank_name', 80)->nullable();
            $table->string('account_number', 60)->nullable();
            $table->string('account_holder', 120)->nullable();
            $table->string('currency', 10)->default('IDR');
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['merchant_id', 'code'], 'cash_bank_accounts_merchant_code_unique');
            $table->index(['merchant_id', 'is_active', 'account_type'], 'cash_bank_accounts_merchant_active_type_idx');
            $table->index(['merchant_id', 'branch_id'], 'cash_bank_accounts_merchant_branch_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_bank_accounts');
    }
};
