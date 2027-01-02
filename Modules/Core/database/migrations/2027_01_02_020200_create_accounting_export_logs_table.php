<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounting_export_logs')) {
            Schema::create('accounting_export_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->string('preset', 32); // generic | accurate | mekari_jurnal
                $table->string('dataset', 32); // sales_daily | sales_detail | purchases | expenses_cash
                $table->date('date_from');
                $table->date('date_to');
                $table->unsignedInteger('row_count')->default(0);
                $table->decimal('total_amount', 18, 2)->default(0);
                $table->string('filename', 180);
                $table->foreignId('exported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('exported_at');
                $table->timestamps();

                $table->index(['merchant_id', 'exported_at'], 'accounting_export_logs_merchant_date_idx');
                $table->index(['merchant_id', 'preset', 'dataset', 'date_from', 'date_to'], 'accounting_export_logs_lookup_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_export_logs');
    }
};
