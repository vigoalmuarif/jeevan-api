<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('table_reservations')) {
            Schema::create('table_reservations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->foreignId('dining_table_id')->nullable()->constrained('dining_tables')->nullOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->string('reservation_code', 32);
                $table->string('guest_name', 120);
                $table->string('guest_phone', 30)->nullable();
                $table->string('guest_email', 120)->nullable();
                $table->unsignedSmallInteger('guest_count')->default(2);
                $table->timestamp('reserved_at');
                $table->unsignedSmallInteger('duration_minutes')->default(90);
                $table->timestamp('ends_at');
                $table->string('status', 20)->default('confirmed');
                $table->decimal('deposit_amount', 15, 2)->default(0);
                $table->string('deposit_status', 20)->default('none');
                $table->string('notes', 500)->nullable();
                $table->foreignId('sales_transaction_id')->nullable()->constrained('sales_transactions')->nullOnDelete();
                $table->timestamp('seated_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancellation_reason', 255)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['merchant_id', 'reservation_code'], 'table_reservations_code_unique');
                $table->index(['merchant_id', 'branch_id', 'reserved_at', 'status'], 'table_reservations_branch_schedule_idx');
                $table->index(['merchant_id', 'dining_table_id', 'reserved_at', 'ends_at'], 'table_reservations_table_overlap_idx');
            });
        }

        if (! Schema::hasTable('table_waitlists')) {
            Schema::create('table_waitlists', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->foreignId('dining_table_id')->nullable()->constrained('dining_tables')->nullOnDelete();
                $table->string('queue_number', 20);
                $table->string('guest_name', 120);
                $table->string('guest_phone', 30)->nullable();
                $table->unsignedSmallInteger('guest_count')->default(2);
                $table->unsignedSmallInteger('estimated_wait_minutes')->nullable();
                $table->string('status', 20)->default('waiting');
                $table->string('notes', 255)->nullable();
                $table->timestamp('notified_at')->nullable();
                $table->timestamp('seated_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['merchant_id', 'branch_id', 'status', 'created_at'], 'table_waitlists_branch_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('table_waitlists');
        Schema::dropIfExists('table_reservations');
    }
};
