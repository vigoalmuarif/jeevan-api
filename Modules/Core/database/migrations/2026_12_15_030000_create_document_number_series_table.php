<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_number_series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('module', 24);
            $table->string('name', 100);
            $table->string('prefix', 16);
            $table->string('separator', 4)->default('-');
            $table->string('date_format', 16)->default('Ymd');
            $table->string('reset_period', 16)->default('daily');
            $table->unsignedTinyInteger('padding_length')->default(6);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['merchant_id', 'document_type'], 'doc_series_merchant_type_unique');
            $table->index(['merchant_id', 'module', 'document_type'], 'doc_series_merchant_module_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_number_series');
    }
};
