<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name', 100);
            $table->decimal('rate', 5, 2);
            $table->string('type', 20)->default('exclusive');
            $table->string('scope', 20)->default('both');
            $table->boolean('is_default_sales')->default(false);
            $table->boolean('is_default_purchase')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['merchant_id', 'code'], 'taxes_merchant_code_unique');
            $table->index(['merchant_id', 'is_active', 'scope'], 'taxes_merchant_active_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taxes');
    }
};
