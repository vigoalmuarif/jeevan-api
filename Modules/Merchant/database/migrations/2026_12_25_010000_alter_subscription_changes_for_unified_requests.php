<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_changes', function (Blueprint $table) {
            if (! Schema::hasColumn('subscription_changes', 'merchant_id')) {
                $table->unsignedBigInteger('merchant_id')->nullable()->after('id');
                $table->foreign('merchant_id')->references('id')->on('merchants')->onDelete('cascade');
                $table->index(['merchant_id', 'status']);
            }

            if (! Schema::hasColumn('subscription_changes', 'request_type')) {
                $table->string('request_type', 32)->default('plan_change')->after('subscription_id');
            }

            if (! Schema::hasColumn('subscription_changes', 'billing_cycle')) {
                $table->string('billing_cycle', 16)->nullable()->after('change_type');
            }

            if (! Schema::hasColumn('subscription_changes', 'addon_id')) {
                $table->unsignedBigInteger('addon_id')->nullable()->after('billing_cycle');
                $table->foreign('addon_id')->references('id')->on('addons')->nullOnDelete();
            }

            if (! Schema::hasColumn('subscription_changes', 'quantity')) {
                $table->unsignedInteger('quantity')->nullable()->after('addon_id');
            }

            if (! Schema::hasColumn('subscription_changes', 'industry_package_id')) {
                $table->unsignedBigInteger('industry_package_id')->nullable()->after('quantity');
                $table->foreign('industry_package_id')->references('id')->on('industry_packages')->nullOnDelete();
            }

            if (! Schema::hasColumn('subscription_changes', 'estimated_price')) {
                $table->decimal('estimated_price', 15, 2)->nullable()->after('industry_package_id');
            }

            if (! Schema::hasColumn('subscription_changes', 'currency')) {
                $table->string('currency', 3)->default('IDR')->after('estimated_price');
            }

            if (! Schema::hasColumn('subscription_changes', 'requested_by')) {
                $table->unsignedBigInteger('requested_by')->nullable()->after('applied_at');
                $table->foreign('requested_by')->references('id')->on('users')->nullOnDelete();
            }

            if (! Schema::hasColumn('subscription_changes', 'notes')) {
                $table->text('notes')->nullable()->after('requested_by');
            }

            if (! Schema::hasColumn('subscription_changes', 'metadata')) {
                $table->json('metadata')->nullable()->after('notes');
            }

            if (! Schema::hasColumn('subscription_changes', 'reviewed_by')) {
                $table->unsignedBigInteger('reviewed_by')->nullable()->after('metadata');
            }

            if (! Schema::hasColumn('subscription_changes', 'reviewed_at')) {
                $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            }

            if (! Schema::hasColumn('subscription_changes', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable()->after('reviewed_at');
            }
        });

        // Make plan-specific columns nullable & expand status to support 'rejected'
        Schema::table('subscription_changes', function (Blueprint $table) {
            $table->unsignedBigInteger('from_plan_id')->nullable()->change();
            $table->unsignedBigInteger('to_plan_id')->nullable()->change();
            $table->string('change_type', 32)->nullable()->change();
            $table->string('status', 32)->default('pending')->change();
            $table->timestamp('effective_at')->nullable()->change();
        });

        // Backfill merchant_id from subscriptions for any existing rows
        if (Schema::hasTable('subscriptions')) {
            DB::table('subscription_changes')
                ->whereNull('merchant_id')
                ->orderBy('id')
                ->chunkById(100, function ($rows) {
                    foreach ($rows as $row) {
                        $merchantId = DB::table('subscriptions')
                            ->where('id', $row->subscription_id)
                            ->value('merchant_id');

                        if ($merchantId) {
                            DB::table('subscription_changes')
                                ->where('id', $row->id)
                                ->update(['merchant_id' => $merchantId]);
                        }
                    }
                });
        }
    }

    public function down(): void
    {
        Schema::table('subscription_changes', function (Blueprint $table) {
            foreach (['merchant_id', 'addon_id', 'industry_package_id', 'requested_by'] as $fkCol) {
                if (Schema::hasColumn('subscription_changes', $fkCol)) {
                    $table->dropForeign([$fkCol]);
                }
            }

            $columns = array_filter([
                'merchant_id',
                'request_type',
                'billing_cycle',
                'addon_id',
                'quantity',
                'industry_package_id',
                'estimated_price',
                'currency',
                'requested_by',
                'notes',
                'metadata',
                'reviewed_by',
                'reviewed_at',
                'rejection_reason',
            ], fn (string $col) => Schema::hasColumn('subscription_changes', $col));

            if (! empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
