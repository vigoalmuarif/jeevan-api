<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_devices')) {
            Schema::create('pos_devices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->string('code', 32);
                $table->string('name', 100);
                $table->string('status', 20)->default('pending'); // pending, active, suspended, revoked

                // Provisioned credential & one-time pairing (stored as SHA-256 hash only)
                $table->string('token_hash', 64)->nullable()->unique();
                $table->string('token_prefix', 16)->nullable();
                $table->string('pairing_code_hash', 64)->nullable()->index();
                $table->timestamp('pairing_code_expires_at')->nullable();

                // Observability & anti-clone binding
                $table->json('device_fingerprint_meta')->nullable();
                $table->string('last_user_agent', 512)->nullable();
                $table->string('last_ip_address', 45)->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->foreignId('active_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('active_session_id', 128)->nullable()->index();
                $table->timestamp('active_session_touched_at')->nullable();

                // Lifecycle audit
                $table->timestamp('activated_at')->nullable();
                $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('revoked_at')->nullable();
                $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('revoke_reason', 255)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['merchant_id', 'code'], 'pos_devices_merchant_code_unique');
                $table->index(['merchant_id', 'status'], 'pos_devices_merchant_status_idx');
                $table->index(['merchant_id', 'branch_id', 'status'], 'pos_devices_merchant_branch_status_idx');
            });
        }

        if (! Schema::hasTable('pos_device_events')) {
            Schema::create('pos_device_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('pos_device_id')->constrained('pos_devices')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('event_type', 40);
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['merchant_id', 'pos_device_id', 'created_at'], 'pos_device_events_lookup_idx');
            });
        }

        if (Schema::hasTable('cashier_shifts') && ! Schema::hasColumn('cashier_shifts', 'pos_device_id')) {
            Schema::table('cashier_shifts', function (Blueprint $table) {
                $table->foreignId('pos_device_id')->nullable()->after('branch_id')->constrained('pos_devices')->nullOnDelete();
                $table->index(['merchant_id', 'pos_device_id', 'status'], 'cashier_shifts_merchant_device_status_idx');
            });
        }

        if (Schema::hasTable('sales_transactions') && ! Schema::hasColumn('sales_transactions', 'pos_device_id')) {
            Schema::table('sales_transactions', function (Blueprint $table) {
                $table->foreignId('pos_device_id')->nullable()->after('cashier_shift_id')->constrained('pos_devices')->nullOnDelete();
                $table->index(['merchant_id', 'pos_device_id', 'sold_at'], 'sales_transactions_merchant_device_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales_transactions') && Schema::hasColumn('sales_transactions', 'pos_device_id')) {
            Schema::table('sales_transactions', function (Blueprint $table) {
                $table->dropIndex('sales_transactions_merchant_device_idx');
                $table->dropConstrainedForeignId('pos_device_id');
            });
        }

        if (Schema::hasTable('cashier_shifts') && Schema::hasColumn('cashier_shifts', 'pos_device_id')) {
            Schema::table('cashier_shifts', function (Blueprint $table) {
                $table->dropIndex('cashier_shifts_merchant_device_status_idx');
                $table->dropConstrainedForeignId('pos_device_id');
            });
        }

        Schema::dropIfExists('pos_device_events');
        Schema::dropIfExists('pos_devices');
    }
};
