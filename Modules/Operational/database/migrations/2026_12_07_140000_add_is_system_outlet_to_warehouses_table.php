<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('warehouses', 'is_system_outlet')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $table->boolean('is_system_outlet')->default(false)->after('type');
                $table->index(['merchant_id', 'is_system_outlet'], 'warehouses_merchant_system_outlet_idx');
            });
        }

        // Backfill aman & driver-agnostic untuk lokasi stok outlet bawaan cabang.
        if (Schema::hasTable('branch_warehouses') && Schema::hasTable('branches')) {
            $warehouseCountsByBranch = DB::table('branch_warehouses')
                ->select('branch_id', DB::raw('COUNT(*) as total'))
                ->groupBy('branch_id')
                ->pluck('total', 'branch_id');

            $primaryRows = DB::table('branch_warehouses as bw')
                ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                ->join('warehouses as w', 'w.id', '=', 'bw.warehouse_id')
                ->where('bw.is_primary', true)
                ->where('w.type', 'storage')
                ->whereNull('w.deleted_at')
                ->whereNull('b.deleted_at')
                ->select([
                    'w.id as warehouse_id',
                    'w.merchant_id',
                    'w.name as warehouse_name',
                    'w.code as warehouse_code',
                    'b.id as branch_id',
                    'b.name as branch_name',
                    'b.code as branch_code',
                ])
                ->get();

            foreach ($primaryRows as $row) {
                $expectedDefaultName = 'Gudang '.$row->branch_name;
                $expectedDefaultCodePrefix = 'WH-'.strtoupper((string) $row->branch_code).'-001';
                $branchWarehouseCount = (int) ($warehouseCountsByBranch->get($row->branch_id) ?? 0);

                $matchesDefaultPattern =
                    $row->warehouse_name === $expectedDefaultName
                    || str_starts_with(strtoupper((string) $row->warehouse_code), $expectedDefaultCodePrefix)
                    || $branchWarehouseCount === 1;

                if (! $matchesDefaultPattern) {
                    continue;
                }

                $updates = [
                    'is_system_outlet' => true,
                    'updated_at' => now(),
                ];

                // Rapikan nama "Gudang <Nama Cabang>" -> "<Nama Cabang>" bila belum dipakai gudang lain di merchant yang sama.
                if ($row->warehouse_name === $expectedDefaultName) {
                    $candidateNames = [
                        $row->branch_name,
                        $row->branch_name.' (Outlet)',
                    ];

                    foreach ($candidateNames as $candidate) {
                        $conflict = DB::table('warehouses')
                            ->where('merchant_id', $row->merchant_id)
                            ->where('id', '!=', $row->warehouse_id)
                            ->where('name', $candidate)
                            ->exists();

                        if (! $conflict) {
                            $updates['name'] = $candidate;
                            $updates['slug'] = Str::slug($candidate).'-'.$row->warehouse_id;
                            break;
                        }
                    }
                }

                DB::table('warehouses')
                    ->where('id', $row->warehouse_id)
                    ->update($updates);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('warehouses', 'is_system_outlet')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $table->dropIndex('warehouses_merchant_system_outlet_idx');
                $table->dropColumn('is_system_outlet');
            });
        }
    }
};
