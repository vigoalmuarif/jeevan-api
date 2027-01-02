<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_import_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('mode', 32)->default('create_only');
            $table->string('status', 32)->default('uploaded');

            $table->string('original_filename', 255);
            $table->string('file_path', 500);
            $table->string('error_report_path', 500)->nullable();

            $table->json('options')->nullable();
            $table->json('summary')->nullable();

            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('failed_rows_count')->default(0);
            $table->text('failure_message')->nullable();

            $table->timestamp('validated_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['merchant_id', 'created_at']);
            $table->index(['merchant_id', 'status']);
        });

        Schema::create('product_import_errors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('product_import_job_id')->constrained('product_import_jobs')->cascadeOnDelete();

            $table->string('sheet_name', 64);
            $table->unsignedInteger('row_number')->default(0);
            $table->string('column_name', 64)->nullable();
            $table->string('identifier', 255)->nullable();
            $table->text('message');

            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_import_job_id', 'sheet_name', 'row_number'], 'product_import_errors_job_sheet_row_idx');
            $table->index(['merchant_id', 'product_import_job_id'], 'product_import_errors_merchant_job_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_import_errors');
        Schema::dropIfExists('product_import_jobs');
    }
};
