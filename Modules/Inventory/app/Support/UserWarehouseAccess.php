<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Resolusi akses cabang dan gudang user (termasuk assignment langsung ke Gudang Pusat / DC via `user_warehouses`).
 */
class UserWarehouseAccess
{
    /**
     * @return list<int>|null null berarti user punya akses semua cabang & gudang merchant.
     */
    public function accessibleBranchIds(int $merchantId, ?Authenticatable $user = null): ?array
    {
        $user ??= $this->resolveUser();
        if (! $user) {
            return null;
        }

        if ((bool) ($user->is_all_branches ?? false)) {
            return null;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
            return null;
        }

        if (! $this->tableExists('user_branches')) {
            return [];
        }

        return DB::table('user_branches')
            ->where('merchant_id', $merchantId)
            ->where('user_id', $user->getAuthIdentifier())
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<int> ID gudang yang ditugaskan langsung ke user via `user_warehouses`.
     */
    public function directWarehouseIds(int $merchantId, ?Authenticatable $user = null): array
    {
        $user ??= $this->resolveUser();
        if (! $user || ! $this->tableExists('user_warehouses')) {
            return [];
        }

        return DB::table('user_warehouses as uw')
            ->join('warehouses as w', 'w.id', '=', 'uw.warehouse_id')
            ->where('uw.merchant_id', $merchantId)
            ->where('uw.user_id', $user->getAuthIdentifier())
            ->where('w.merchant_id', $merchantId)
            ->where('w.is_active', true)
            ->whereNull('w.deleted_at')
            ->pluck('uw.warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<int>|null null berarti akses semua gudang merchant.
     */
    public function accessibleWarehouseIds(int $merchantId, ?Authenticatable $user = null): ?array
    {
        $user ??= $this->resolveUser();
        $branchIds = $this->accessibleBranchIds($merchantId, $user);
        if ($branchIds === null) {
            return null;
        }

        $branchWarehouseIds = [];
        if ($branchIds !== [] && $this->tableExists('branch_warehouses')) {
            $branchWarehouseIds = DB::table('branch_warehouses as bw')
                ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                ->where('bw.merchant_id', $merchantId)
                ->where('bw.is_active', true)
                ->where('b.merchant_id', $merchantId)
                ->whereNull('b.deleted_at')
                ->whereIn('b.id', $branchIds)
                ->pluck('bw.warehouse_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $directIds = $this->directWarehouseIds($merchantId, $user);

        return array_values(array_unique(array_merge($branchWarehouseIds, $directIds)));
    }

    public function canAccessWarehouse(int $merchantId, int $warehouseId, ?Authenticatable $user = null): bool
    {
        $warehouseIds = $this->accessibleWarehouseIds($merchantId, $user);
        if ($warehouseIds === null) {
            return true;
        }

        return in_array($warehouseId, $warehouseIds, true);
    }

    /**
     * @param  list<int>|null  $accessibleWarehouseIds
     */
    public function hasDistributionCenterAccess(int $merchantId, ?array $accessibleWarehouseIds): bool
    {
        if ($accessibleWarehouseIds === null) {
            return true;
        }

        if ($accessibleWarehouseIds === [] || ! $this->columnExists('warehouses', 'type')) {
            return false;
        }

        return DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->whereIn('id', $accessibleWarehouseIds)
            ->where('type', 'distribution_center')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * @param  list<string>  $permissions
     */
    public function userHasAnyPermission(?Authenticatable $user, array $permissions): bool
    {
        $user ??= $this->resolveUser();
        if (! $user) {
            return true;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
            return true;
        }

        if (! method_exists($user, 'can')) {
            return false;
        }

        foreach ($permissions as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }

    private function resolveUser(): ?Authenticatable
    {
        return auth()->guard('merchant')->user() ?? auth()->user();
    }

    private function tableExists(string $table): bool
    {
        if ($table === 'user_warehouses') {
            return Schema::hasTable($table);
        }

        if (DB::getDriverName() === 'pgsql') {
            return true;
        }

        return Schema::hasTable($table);
    }

    private function columnExists(string $table, string $column): bool
    {
        if (DB::getDriverName() === 'pgsql') {
            return true;
        }

        return Schema::hasTable($table) && Schema::hasColumn($table, $column);
    }
}
