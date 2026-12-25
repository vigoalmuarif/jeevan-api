<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Composite indexes berawalan merchant_id untuk Log Mutasi Global, Kartu Stok (Bin Card),
 * dan telusur referensi dokumen pada stock_mutations, serta aktivasi trigger append-only
 * khusus PostgreSQL sebagai pengaman keras integritas buku besar stok.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_mutations')) {
            return;
        }

        Schema::table('stock_mutations', function (Blueprint $table) {
            // Log Mutasi Global & filter rentang tanggal (ORDER BY mutated_at DESC, id DESC)
            $table->index(
                ['merchant_id', 'mutated_at', 'id'],
                'stock_mutations_merchant_mutated_id_index'
            );

            // Filter mutasi per gudang + rentang tanggal
            $table->index(
                ['merchant_id', 'warehouse_id', 'mutated_at', 'id'],
                'stock_mutations_merchant_wh_mutated_id_index'
            );

            // Audit 1 produk/varian lintas seluruh gudang berdasarkan waktu
            $table->index(
                ['merchant_id', 'product_variant_id', 'mutated_at', 'id'],
                'stock_mutations_merchant_variant_mutated_id_index'
            );

            // Telusur referensi dokumen berawalan merchant_id (termasuk lookup void/reversal)
            $table->index(
                ['merchant_id', 'reference_type', 'reference_id'],
                'stock_mutations_merchant_ref_index'
            );
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION prevent_stock_mutation_change() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'stock_mutations bersifat append-only (% tidak diizinkan)', TG_OP;
END;
$$ LANGUAGE plpgsql;
SQL);

            DB::unprepared('DROP TRIGGER IF EXISTS stock_mutations_append_only ON stock_mutations');

            DB::unprepared(<<<'SQL'
CREATE TRIGGER stock_mutations_append_only
BEFORE UPDATE OR DELETE ON stock_mutations
FOR EACH ROW EXECUTE FUNCTION prevent_stock_mutation_change();
SQL);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('stock_mutations')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS stock_mutations_append_only ON stock_mutations');
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_stock_mutation_change()');
        }

        Schema::table('stock_mutations', function (Blueprint $table) {
            $table->dropIndex('stock_mutations_merchant_mutated_id_index');
            $table->dropIndex('stock_mutations_merchant_wh_mutated_id_index');
            $table->dropIndex('stock_mutations_merchant_variant_mutated_id_index');
            $table->dropIndex('stock_mutations_merchant_ref_index');
        });
    }
};
