<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('name', 120);
            $table->string('paper_size', 30);
            $table->string('layout_variant', 30)->default('classic');
            $table->json('config')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['merchant_id', 'document_type', 'is_default'], 'pt_merchant_doc_default_idx');
            $table->index(['merchant_id', 'document_type', 'is_active'], 'pt_merchant_doc_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_templates');
    }
};
