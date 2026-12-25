<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reason_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name', 120);
            $table->string('category', 32);
            $table->boolean('requires_note')->default(false);
            $table->boolean('requires_approval')->default(false);
            $table->boolean('affects_inventory')->default(false);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('description', 255)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['merchant_id', 'code'], 'reason_codes_merchant_code_unique');
            $table->index(['merchant_id', 'category', 'is_active', 'sort_order'], 'reason_codes_merchant_cat_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reason_codes');
    }
};
