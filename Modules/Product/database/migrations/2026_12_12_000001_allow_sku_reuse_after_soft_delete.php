<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SKU_INDEX = 'product_variants_merchant_id_sku_unique';

    private const ACTIVE_SKU_INDEX = 'product_variants_active_sku_unique';

    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            Schema::table('product_variants', function ($table): void {
                $table->dropUnique(self::SKU_INDEX);
            });
        } elseif (DB::getDriverName() === 'pgsql') {
            DB::statement(
                'ALTER TABLE product_variants DROP CONSTRAINT IF EXISTS '.self::SKU_INDEX
            );
        } else {
            DB::statement('DROP INDEX IF EXISTS '.self::SKU_INDEX);
        }

        $now = now();
        $archivedProductIds = DB::table('products')
            ->whereNotNull('deleted_at')
            ->select('id');

        DB::table('product_variants')
            ->whereIn('product_id', $archivedProductIds)
            ->whereNull('deleted_at')
            ->update(['deleted_at' => $now, 'updated_at' => $now]);

        DB::statement(
            'CREATE UNIQUE INDEX '.self::ACTIVE_SKU_INDEX.
            ' ON product_variants (merchant_id, sku)'.
            ' WHERE deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::ACTIVE_SKU_INDEX);

        if (DB::getDriverName() === 'mysql' || DB::getDriverName() === 'pgsql') {
            Schema::table('product_variants', function ($table): void {
                $table->unique(['merchant_id', 'sku'], self::SKU_INDEX);
            });
        } else {
            DB::statement(
                'CREATE UNIQUE INDEX '.self::SKU_INDEX.
                ' ON product_variants (merchant_id, sku)'
            );
        }
    }
};
