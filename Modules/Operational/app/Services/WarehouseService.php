<?php

namespace Modules\Operational\Services;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Abstracts\BaseService;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\Merchant\Services\LimitResolver;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Spatie\QueryBuilder\AllowedFilter;

class WarehouseService extends BaseService
{
    public function __construct(protected Warehouse $model) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $config = new DataTableConfig(
            allowedFields: [
                'id',
                'code',
                'name',
                'type',
                'phone',
                'address',
                'is_active',
                'created_at',
            ],
            allowedFilters: [
                AllowedFilter::exact('is_active'),
                AllowedFilter::callback('branch_id', fn ($query, $value) => $query->whereHas(
                    'branches',
                    fn ($branches) => $branches->where('branches.id', $value)
                )),
            ],
            with: ['branches:id,name,code', 'regions:id,name,code,type'],
            allowedSorts: ['name', 'code', 'created_at'],
            searchableColumns: ['name', 'code', 'phone', 'address'],
            defaultSort: '-created_at',
        );

        $query = $this->model->newQuery();
        if (! $request->boolean('include_outlets') && Schema::hasColumn('warehouses', 'is_system_outlet')) {
            $query->where('warehouses.is_system_outlet', false);
        }

        return ServerSideTable::paginate($query, $config, $request);
    }

    public function getOptions(): Collection
    {
        $hasSystemOutletCol = Schema::hasColumn('warehouses', 'is_system_outlet');
        $columns = [
            'w.id', 'w.name', 'w.code', 'w.type', 'w.is_active', 'wr.region_id',
            'b.id as owner_branch_id', 'b.name as owner_branch_name', 'b.code as owner_branch_code',
            'bw.is_primary',
        ];
        if ($hasSystemOutletCol) {
            $columns[] = 'w.is_system_outlet';
        }

        return DB::table('warehouses as w')
            ->leftJoin('warehouse_regions as wr', function ($join) {
                $join->on('wr.warehouse_id', '=', 'w.id')
                    ->where('wr.merchant_id', '=', MerchantContext::id());
            })
            ->leftJoin('branch_warehouses as bw', function ($join) {
                $join->on('bw.warehouse_id', '=', 'w.id')
                    ->where('bw.merchant_id', '=', MerchantContext::id());
            })
            ->leftJoin('branches as b', function ($join) {
                $join->on('b.id', '=', 'bw.branch_id')
                    ->whereNull('b.deleted_at');
            })
            ->where('w.merchant_id', MerchantContext::id())
            ->whereNull('w.deleted_at')
            ->orderBy('w.name')
            ->get($columns)
            ->groupBy('id')
            ->map(function ($rows) use ($hasSystemOutletCol) {
                $first = $rows->first();

                return [
                    'id' => (int) $first->id,
                    'name' => $first->name,
                    'code' => $first->code,
                    'type' => $first->type ?? 'storage',
                    'is_system_outlet' => $hasSystemOutletCol ? (bool) ($first->is_system_outlet ?? false) : false,
                    'is_primary' => (bool) ($first->is_primary ?? false),
                    'is_active' => (bool) $first->is_active,
                    'region_ids' => $rows->pluck('region_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
                    'owner_branch_id' => $first->owner_branch_id ? (int) $first->owner_branch_id : null,
                    'owner_branch_name' => $first->owner_branch_name,
                    'owner_branch_code' => $first->owner_branch_code,
                ];
            });
    }

    public function create(array $data): Warehouse
    {
        return DB::transaction(function () use ($data): Warehouse {
            $merchantId = (int) MerchantContext::id();
            $this->enforcePhysicalWarehouseLimit($merchantId);

            $attributes = [
                'merchant_id' => $merchantId,
                'name' => $data['name'],
                'slug' => uniqueSlug('warehouses', $data['name']),
                'code' => strtoupper($data['code']),
                'type' => empty($data['branch_id']) ? 'distribution_center' : 'storage',
                'address' => $data['address'] ?? null,
                'phone' => $data['phone'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ];
            if (Schema::hasColumn('warehouses', 'is_system_outlet')) {
                $attributes['is_system_outlet'] = false;
            }

            $warehouse = Warehouse::query()->create($attributes);

            $this->syncRegions($warehouse, $data['region_ids']);

            if (! empty($data['branch_id'])) {
                $branch = Branch::where('merchant_id', $merchantId)
                    ->where('id', $data['branch_id'])
                    ->whereNull('deleted_at')
                    ->firstOrFail();

                if ($branch->region_id && ! in_array((int) $branch->region_id, array_map('intval', $data['region_ids']), true)) {
                    throw ValidationException::withMessages([
                        'region_ids' => 'Regional gudang harus mencakup regional milik cabang ('.($branch->region?->name ?? 'Regional Cabang').').',
                    ]);
                }

                $isPrimary = ! empty($data['is_primary']);
                $hasPrimary = DB::table('branch_warehouses')
                    ->where('merchant_id', $merchantId)
                    ->where('branch_id', $branch->id)
                    ->where('is_primary', true)
                    ->exists();

                if (! $hasPrimary) {
                    $isPrimary = true;
                }

                if ($isPrimary) {
                    DB::table('branch_warehouses')
                        ->where('merchant_id', $merchantId)
                        ->where('branch_id', $branch->id)
                        ->update(['is_primary' => false]);

                    $branch->warehouses()->attach($warehouse->id, [
                        'merchant_id' => $merchantId,
                        'is_primary' => true,
                        'is_active' => true,
                    ]);

                    $branch->update(['primary_warehouse_id' => $warehouse->id]);
                } else {
                    $branch->warehouses()->attach($warehouse->id, [
                        'merchant_id' => $merchantId,
                        'is_primary' => false,
                        'is_active' => true,
                    ]);
                }
            }

            return $warehouse->load(['branches:id,name,code', 'regions:id,name,code,type']);
        });
    }

    public function createDefaultForBranch(Branch $branch): Warehouse
    {
        // Kepemilikan cabang disimpan pada pivot branch_warehouses.
        $hasSystemOutletCol = Schema::hasColumn('warehouses', 'is_system_outlet');
        $existing = $hasSystemOutletCol
            ? $branch->warehouses()->where('warehouses.is_system_outlet', true)->first()
            : $branch->warehouses()->wherePivot('is_primary', true)->first();

        if ($existing) {
            return $existing;
        }

        $name = $this->resolveUniqueOutletName($branch);

        $attributes = [
            'merchant_id' => $branch->merchant_id,   // sama dengan cabangnya, tidak boleh dari input luar
            'slug' => $this->uniqueOutletSlug($name, (int) $branch->merchant_id),
            'code' => $this->generateOutletCode($branch),
            'name' => $name,
            'type' => 'storage',
            'address' => $branch->address,
            'phone' => $branch->phone,
            'is_active' => (bool) ($branch->is_active ?? true),
        ];
        if ($hasSystemOutletCol) {
            $attributes['is_system_outlet'] = true;
        }

        $warehouse = Warehouse::create($attributes);

        if ($branch->region_id) {
            $this->syncRegions($warehouse, [(int) $branch->region_id]);
        }

        return $warehouse;
    }

    public function syncSystemOutletForBranch(Branch $branch): ?Warehouse
    {
        if (! Schema::hasColumn('warehouses', 'is_system_outlet')) {
            return $branch->warehouses()->wherePivot('is_primary', true)->first();
        }

        $outlet = $branch->warehouses()
            ->where('warehouses.is_system_outlet', true)
            ->first();

        if (! $outlet) {
            return null;
        }

        $name = $this->resolveUniqueOutletName($branch, $outlet->id);

        $outlet->update([
            'name' => $name,
            'slug' => $this->uniqueOutletSlug($name, (int) $branch->merchant_id, $outlet->id),
            'address' => $branch->address,
            'phone' => $branch->phone,
            'is_active' => (bool) ($branch->is_active ?? true),
        ]);

        if ($branch->region_id) {
            $merchantId = (int) $branch->merchant_id;
            $outlet->regions()->sync([(int) $branch->region_id => ['merchant_id' => $merchantId]]);
        }

        return $outlet->refresh();
    }

    public function countPhysicalWarehouses(?int $merchantId = null): int
    {
        $merchantId ??= (int) MerchantContext::id();
        $query = Warehouse::query()
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at');

        if (Schema::hasColumn('warehouses', 'is_system_outlet')) {
            $query->where('is_system_outlet', false);
        }

        return $query->count();
    }

    public function update(
        Warehouse $warehouse,
        array $data
    ): Warehouse {
        if ($warehouse->isSystemOutlet()) {
            throw ValidationException::withMessages([
                'warehouse' => 'Lokasi Stok Outlet dikelola otomatis melalui menu Cabang dan tidak dapat diubah dari menu Gudang.',
            ]);
        }

        return DB::transaction(function () use ($warehouse, $data) {
            $merchantId = (int) MerchantContext::id();

            // Cegah nonaktifkan gudang utama cabang aktif
            if (array_key_exists('is_active', $data) && ! $data['is_active']) {
                $isPrimaryForActiveBranch = DB::table('branch_warehouses as bw')
                    ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                    ->where('bw.merchant_id', $merchantId)
                    ->where('bw.warehouse_id', $warehouse->id)
                    ->where('bw.is_primary', true)
                    ->where('b.is_active', true)
                    ->whereNull('b.deleted_at')
                    ->exists();

                if ($isPrimaryForActiveBranch) {
                    throw ValidationException::withMessages([
                        'is_active' => 'Gudang utama cabang aktif tidak dapat dinonaktifkan. Pindahkan status gudang utama cabang ke gudang lain terlebih dahulu.',
                    ]);
                }
            }

            $updatePayload = [
                'name' => $data['name'],
                'slug' => Str::slug($data['name']),
                'code' => strtoupper($data['code']),
                'address' => $data['address'] ?? null,
                'phone' => $data['phone'] ?? null,
                'is_active' => $data['is_active'],
            ];
            if (array_key_exists('branch_id', $data)) {
                $updatePayload['type'] = empty($data['branch_id']) ? 'distribution_center' : 'storage';
            }

            $warehouse->update($updatePayload);

            $this->syncRegions($warehouse, $data['region_ids']);

            // Sinkronisasi cabang pemilik jika branch_id diberikan dalam payload
            if (array_key_exists('branch_id', $data)) {
                $currentPivot = DB::table('branch_warehouses')
                    ->where('merchant_id', $merchantId)
                    ->where('warehouse_id', $warehouse->id)
                    ->first();

                $newBranchId = $data['branch_id'] ? (int) $data['branch_id'] : null;
                $isPrimary = ! empty($data['is_primary']);

                if ($currentPivot && $currentPivot->branch_id !== $newBranchId) {
                    if ($currentPivot->is_primary) {
                        throw ValidationException::withMessages([
                            'branch_id' => 'Gudang ini adalah gudang utama cabang saat ini. Tunjuk gudang utama pengganti di cabang tersebut sebelum memindahkan atau melepas gudang ini.',
                        ]);
                    }

                    DB::table('branch_warehouses')
                        ->where('merchant_id', $merchantId)
                        ->where('warehouse_id', $warehouse->id)
                        ->delete();
                }

                if ($newBranchId) {
                    $branch = Branch::where('merchant_id', $merchantId)
                        ->where('id', $newBranchId)
                        ->whereNull('deleted_at')
                        ->firstOrFail();

                    if ($branch->region_id && ! in_array((int) $branch->region_id, array_map('intval', $data['region_ids']), true)) {
                        throw ValidationException::withMessages([
                            'region_ids' => 'Regional gudang harus mencakup regional milik cabang ('.($branch->region?->name ?? 'Regional Cabang').').',
                        ]);
                    }

                    if ($isPrimary) {
                        DB::table('branch_warehouses')
                            ->where('merchant_id', $merchantId)
                            ->where('branch_id', $branch->id)
                            ->where('warehouse_id', '!=', $warehouse->id)
                            ->update(['is_primary' => false]);

                        DB::table('branch_warehouses')->updateOrInsert(
                            ['merchant_id' => $merchantId, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id],
                            ['is_primary' => true, 'is_active' => true, 'updated_at' => now()]
                        );

                        $branch->update(['primary_warehouse_id' => $warehouse->id]);
                    } else {
                        if ($currentPivot && $currentPivot->branch_id === $newBranchId && $currentPivot->is_primary) {
                            throw ValidationException::withMessages([
                                'is_primary' => 'Cabang wajib memiliki satu gudang utama. Untuk menggantinya, pilih gudang lain sebagai gudang utama di menu Cabang.',
                            ]);
                        }

                        DB::table('branch_warehouses')->updateOrInsert(
                            ['merchant_id' => $merchantId, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id],
                            ['is_primary' => false, 'is_active' => true, 'updated_at' => now()]
                        );
                    }
                }
            }

            return $warehouse->refresh()->load(['branches:id,name,code', 'regions:id,name,code,type']);
        });
    }

    private function syncRegions(Warehouse $warehouse, array $regionIds): void
    {
        $merchantId = (int) MerchantContext::id();
        $regionIds = array_values(array_unique(array_map('intval', $regionIds)));
        $validCount = DB::table('regions')
            ->where('merchant_id', $merchantId)
            ->whereIn('id', $regionIds)
            ->where('is_active', true)
            ->count();

        if ($validCount !== count($regionIds)) {
            throw ValidationException::withMessages([
                'region_ids' => 'Satu atau lebih regional tidak aktif atau bukan milik merchant ini.',
            ]);
        }

        $branchesOutsideRegions = DB::table('branch_warehouses as bw')
            ->join('branches as b', 'b.id', '=', 'bw.branch_id')
            ->where('bw.merchant_id', $merchantId)
            ->where('bw.warehouse_id', $warehouse->id)
            ->where('b.merchant_id', $merchantId)
            ->whereNull('b.deleted_at')
            ->where(function ($query) use ($regionIds) {
                $query->WhereNotIn('b.region_id', $regionIds);
            })
            ->count();

        if ($branchesOutsideRegions > 0) {
            throw ValidationException::withMessages([
                'region_ids' => 'Regional gudang tidak dapat diubah karena masih digunakan cabang di luar regional yang dipilih.',
            ]);
        }

        $warehouse->regions()->sync(collect($regionIds)->mapWithKeys(
            fn (int $regionId) => [$regionId => ['merchant_id' => $merchantId]]
        )->all());
    }

    public function delete(Warehouse $warehouse): void
    {
        if ($warehouse->isSystemOutlet()) {
            throw ValidationException::withMessages([
                'warehouse' => 'Lokasi Stok Outlet dikelola otomatis melalui menu Cabang dan tidak dapat dihapus dari menu Gudang.',
            ]);
        }

        $this->ensureNotMainWarehouse($warehouse);
        $this->ensureNoInventory($warehouse);

        $warehouse->delete();
    }

    // -------------------------------------------------------
    // Private Helpers
    // -------------------------------------------------------

    private function ensureNotMainWarehouse(
        Warehouse $warehouse
    ): void {
        if (DB::table('branch_warehouses')
            ->where('merchant_id', MerchantContext::id())
            ->where('warehouse_id', $warehouse->id)
            ->where('is_primary', true)
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'warehouse' => '👑 Mau lengser boleh, tapi mahkotanya dipindahin dulu yaa',
            ]);
        }
    }

    private function ensureNoInventory(
        Warehouse $warehouse
    ): void {
        $hasStock = DB::table('warehouse_stocks')
            ->where('merchant_id', MerchantContext::id())
            ->where('warehouse_id', $warehouse->id)
            ->where('quantity', '!=', 0)
            ->exists();

        if ($hasStock) {
            throw ValidationException::withMessages([
                'warehouse' => 'Gudang masih memiliki saldo stok barang. Kosongkan atau transfer stok terlebih dahulu sebelum menghapus.',
            ]);
        }

        $hasOpenTransfer = DB::table('stock_transfers')
            ->where('merchant_id', MerchantContext::id())
            ->where(function ($query) use ($warehouse) {
                $query->where('from_warehouse_id', $warehouse->id)
                    ->orWhere('to_warehouse_id', $warehouse->id);
            })
            ->whereIn('status', ['draft', 'shipped'])
            ->exists();

        if ($hasOpenTransfer) {
            throw ValidationException::withMessages([
                'warehouse' => 'Gudang masih terlibat transfer stok aktif. Selesaikan atau batalkan transfer terlebih dahulu sebelum menghapus.',
            ]);
        }
    }

    private function generateOutletCode(Branch $branch): string
    {
        $base = 'OUT-'.strtoupper($branch->code);
        $code = $base;
        $sequence = 2;

        while (
            Warehouse::withTrashed()
                ->where('merchant_id', $branch->merchant_id)
                ->where('code', $code)
                ->exists()
        ) {
            $code = sprintf('%s-%d', $base, $sequence);
            $sequence++;
        }

        return $code;
    }

    private function resolveUniqueOutletName(Branch $branch, ?int $ignoreWarehouseId = null): string
    {
        $candidates = [
            $branch->name,
            $branch->name.' (Outlet)',
        ];

        foreach ($candidates as $candidate) {
            $exists = Warehouse::withTrashed()
                ->where('merchant_id', $branch->merchant_id)
                ->where('name', $candidate)
                ->when($ignoreWarehouseId, fn ($q) => $q->where('id', '!=', $ignoreWarehouseId))
                ->exists();

            if (! $exists) {
                return $candidate;
            }
        }

        $seq = 2;
        while (true) {
            $candidate = sprintf('%s (Outlet %d)', $branch->name, $seq);
            $exists = Warehouse::withTrashed()
                ->where('merchant_id', $branch->merchant_id)
                ->where('name', $candidate)
                ->when($ignoreWarehouseId, fn ($q) => $q->where('id', '!=', $ignoreWarehouseId))
                ->exists();

            if (! $exists) {
                return $candidate;
            }
            $seq++;
        }
    }

    private function uniqueOutletSlug(string $name, int $merchantId, ?int $ignoreWarehouseId = null): string
    {
        $base = Str::slug($name) ?: 'outlet';
        $slug = $base;
        $suffix = 2;

        while (
            Warehouse::withTrashed()
                ->where('merchant_id', $merchantId)
                ->when($ignoreWarehouseId, fn ($q) => $q->where('id', '!=', $ignoreWarehouseId))
                ->where('slug', $slug)
                ->exists()
        ) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    private function enforcePhysicalWarehouseLimit(int $merchantId): void
    {
        if (
            ! Schema::hasTable('subscriptions')
            || ! Schema::hasTable('plans')
            || ! Schema::hasTable('plan_limits')
        ) {
            return;
        }

        $merchant = MerchantContext::get();
        if (! $merchant) {
            return;
        }

        $limit = app(LimitResolver::class)
            ->getEffectiveLimit($merchant, 'max_warehouses');

        if ($limit !== -1 && $this->countPhysicalWarehouses($merchantId) >= $limit) {
            throw ValidationException::withMessages([
                'warehouse' => "Batas maksimal gudang fisik paket Anda ({$limit} gudang) telah tercapai. Upgrade paket atau tambahkan add-on gudang.",
            ]);
        }
    }
}
