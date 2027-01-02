<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_template_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('scope_type', 20);
            $table->unsignedBigInteger('scope_id');
            $table->foreignId('print_template_id')->constrained('print_templates')->cascadeOnDelete();
            $table->json('overrides')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(
                ['merchant_id', 'document_type', 'scope_type', 'scope_id'],
                'pta_merchant_doc_scope_unique',
            );
            $table->index(['merchant_id', 'scope_type', 'scope_id'], 'pta_merchant_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_template_assignments');
    }
};
