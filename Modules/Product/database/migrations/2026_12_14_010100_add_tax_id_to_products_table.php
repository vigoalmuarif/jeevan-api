<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('tax_id')
                ->nullable()
                ->after('is_taxable')
                ->constrained('taxes')
                ->nullOnDelete();

            $table->index(['merchant_id', 'tax_id'], 'products_merchant_tax_idx');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_merchant_tax_idx');
            $table->dropConstrainedForeignId('tax_id');
        });
    }
};
