<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dining_tables')) {
            Schema::table('dining_tables', function (Blueprint $table) {
                if (! Schema::hasColumn('dining_tables', 'qr_token')) {
                    $table->string('qr_token', 64)->nullable()->unique()->after('is_active');
                }
                if (! Schema::hasColumn('dining_tables', 'qr_enabled')) {
                    $table->boolean('qr_enabled')->default(true)->after('qr_token');
                }
            });
        }

        if (! Schema::hasTable('qr_order_requests')) {
            Schema::create('qr_order_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->foreignId('dining_table_id')->constrained('dining_tables')->cascadeOnDelete();
                $table->string('order_code', 32);
                $table->string('guest_name', 120)->nullable();
                $table->string('guest_phone', 30)->nullable();
                $table->unsignedSmallInteger('guest_count')->default(1);
                $table->string('status', 20)->default('pending');
                $table->json('items_payload');
                $table->decimal('estimated_total', 15, 2)->default(0);
                $table->string('notes', 500)->nullable();
                $table->foreignId('sales_transaction_id')->nullable()->constrained('sales_transactions')->nullOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('rejected_at')->nullable();
                $table->string('rejection_reason', 255)->nullable();
                $table->timestamps();

                $table->unique(['merchant_id', 'order_code'], 'qr_order_requests_code_unique');
                $table->index(['merchant_id', 'branch_id', 'status', 'created_at'], 'qr_order_requests_branch_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('qr_order_requests');

        if (Schema::hasTable('dining_tables')) {
            Schema::table('dining_tables', function (Blueprint $table) {
                if (Schema::hasColumn('dining_tables', 'qr_enabled')) {
                    $table->dropColumn('qr_enabled');
                }
                if (Schema::hasColumn('dining_tables', 'qr_token')) {
                    $table->dropUnique(['qr_token']);
                    $table->dropColumn('qr_token');
                }
            });
        }
    }
};
