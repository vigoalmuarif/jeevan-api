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
        if (Schema::hasTable('purchase_orders')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                if (! Schema::hasColumn('purchase_orders', 'closed_at')) {
                    $table->timestamp('closed_at')->nullable()->after('cancel_reason');
                }
                if (! Schema::hasColumn('purchase_orders', 'closed_by')) {
                    $table->foreignId('closed_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('purchase_orders', 'close_reason')) {
                    $table->string('close_reason', 255)->nullable()->after('closed_by');
                }
            });

            if (DB::getDriverName() === 'pgsql') {
                DB::statement('CREATE INDEX IF NOT EXISTS purchase_orders_merchant_expected_date_index ON purchase_orders (merchant_id, expected_date) WHERE deleted_at IS NULL');
                DB::statement('CREATE INDEX IF NOT EXISTS purchase_orders_merchant_created_at_index ON purchase_orders (merchant_id, created_at) WHERE deleted_at IS NULL');
            } else {
                Schema::table('purchase_orders', function (Blueprint $table) {
                    if (! Schema::hasIndex('purchase_orders', 'purchase_orders_merchant_expected_date_index')) {
                        $table->index(['merchant_id', 'expected_date'], 'purchase_orders_merchant_expected_date_index');
                    }
                    if (! Schema::hasIndex('purchase_orders', 'purchase_orders_merchant_created_at_index')) {
                        $table->index(['merchant_id', 'created_at'], 'purchase_orders_merchant_created_at_index');
                    }
                });
            }
        }

        if (DB::getDriverName() === 'pgsql') {
            if (Schema::hasTable('purchase_order_items')) {
                DB::statement(<<<'SQL'
                DO $$
                BEGIN
                    IF NOT EXISTS (
                        SELECT 1 FROM pg_constraint WHERE conname = 'purchase_order_items_received_lte_base_check'
                    ) THEN
                        ALTER TABLE purchase_order_items
                            ADD CONSTRAINT purchase_order_items_received_lte_base_check
                            CHECK (received_base_quantity <= base_quantity);
                    END IF;
                END
                $$;
                SQL);
            }

            if (Schema::hasTable('roles')) {
                if (Schema::hasTable('purchase_approval_rules')) {
                    DB::statement('UPDATE purchase_approval_rules SET role_id = NULL WHERE role_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM roles WHERE roles.id = purchase_approval_rules.role_id)');
                    DB::statement(<<<'SQL'
                    DO $$
                    BEGIN
                        IF NOT EXISTS (
                            SELECT 1 FROM pg_constraint WHERE conname = 'purchase_approval_rules_role_id_foreign'
                        ) THEN
                            ALTER TABLE purchase_approval_rules
                                ADD CONSTRAINT purchase_approval_rules_role_id_foreign
                                FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE SET NULL;
                        END IF;
                    END
                    $$;
                    SQL);
                }

                if (Schema::hasTable('purchase_approval_steps')) {
                    DB::statement('UPDATE purchase_approval_steps SET role_id = NULL WHERE role_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM roles WHERE roles.id = purchase_approval_steps.role_id)');
                    DB::statement(<<<'SQL'
                    DO $$
                    BEGIN
                        IF NOT EXISTS (
                            SELECT 1 FROM pg_constraint WHERE conname = 'purchase_approval_steps_role_id_foreign'
                        ) THEN
                            ALTER TABLE purchase_approval_steps
                                ADD CONSTRAINT purchase_approval_steps_role_id_foreign
                                FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE SET NULL;
                        END IF;
                    END
                    $$;
                    SQL);
                }
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (Schema::hasTable('purchase_approval_steps')) {
                DB::statement('ALTER TABLE purchase_approval_steps DROP CONSTRAINT IF EXISTS purchase_approval_steps_role_id_foreign');
            }
            if (Schema::hasTable('purchase_approval_rules')) {
                DB::statement('ALTER TABLE purchase_approval_rules DROP CONSTRAINT IF EXISTS purchase_approval_rules_role_id_foreign');
            }
            if (Schema::hasTable('purchase_order_items')) {
                DB::statement('ALTER TABLE purchase_order_items DROP CONSTRAINT IF EXISTS purchase_order_items_received_lte_base_check');
            }
            if (Schema::hasTable('purchase_orders')) {
                DB::statement('DROP INDEX IF EXISTS purchase_orders_merchant_expected_date_index');
                DB::statement('DROP INDEX IF EXISTS purchase_orders_merchant_created_at_index');
            }
        } elseif (Schema::hasTable('purchase_orders')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                if (Schema::hasIndex('purchase_orders', 'purchase_orders_merchant_expected_date_index')) {
                    $table->dropIndex('purchase_orders_merchant_expected_date_index');
                }
                if (Schema::hasIndex('purchase_orders', 'purchase_orders_merchant_created_at_index')) {
                    $table->dropIndex('purchase_orders_merchant_created_at_index');
                }
            });
        }

        if (Schema::hasTable('purchase_orders')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                if (Schema::hasColumn('purchase_orders', 'closed_by')) {
                    $table->dropConstrainedForeignId('closed_by');
                }
                if (Schema::hasColumn('purchase_orders', 'close_reason')) {
                    $table->dropColumn('close_reason');
                }
                if (Schema::hasColumn('purchase_orders', 'closed_at')) {
                    $table->dropColumn('closed_at');
                }
            });
        }
    }
};
