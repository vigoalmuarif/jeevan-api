<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_type', 32);
            $table->string('period_key', 16);
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->timestamps();

            $table->unique(['merchant_id', 'document_type', 'period_key'], 'purchase_doc_sequences_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_document_sequences');
    }
};
