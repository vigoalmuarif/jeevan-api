<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cash_categories')) {
            Schema::create('cash_categories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->string('code', 30)->nullable();
                $table->string('name', 100);
                $table->string('direction', 10); // in | out
                $table->string('classification', 32); // operating_expense | other_income | non_operating
                $table->string('external_account_code', 40)->nullable();
                $table->string('description', 255)->nullable();
                $table->boolean('is_system')->default(false);
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->unsignedBigInteger('deleted_by')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['merchant_id', 'direction', 'is_active'], 'cash_categories_merchant_dir_active_idx');
                $table->index(['merchant_id', 'classification'], 'cash_categories_merchant_class_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_categories');
    }
};
