<?php

namespace Modules\Permission\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Abstracts\BaseService;
use Modules\Core\Helpers\MerchantContext;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleService extends BaseService
{
    // -------------------------------------------------------
    // Role CRUD
    // -------------------------------------------------------

    public function list(): Collection
    {
        return Role::forMerchant(MerchantContext::id())
            ->with('permissions')
            ->withCount(['users', 'permissions'])
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();
    }

    public function paginate(array $filters = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));

        $query = Role::forMerchant($merchantId)
            ->where('guard_name', 'merchant')
            ->with('permissions')
            ->withCount(['users', 'permissions'])
            ->when(
                isset($filters['search']) && trim((string) $filters['search']) !== '',
                function ($q) use ($filters) {
                    $term = trim((string) $filters['search']);
                    $q->where(function ($inner) use ($term) {
                        $inner->where('name', 'like', "%{$term}%")
                            ->orWhere('display_name', 'like', "%{$term}%")
                            ->orWhere('description', 'like', "%{$term}%");
                    });
                }
            )
            ->when(
                isset($filters['is_default']) && $filters['is_default'] !== '',
                fn ($q) => $q->where('is_default', filter_var($filters['is_default'], FILTER_VALIDATE_BOOLEAN))
            );

        $allowedSorts = ['name', 'display_name', 'is_default', 'users_count', 'permissions_count', 'created_at'];
        $rawSort = isset($filters['sort']) ? trim((string) $filters['sort']) : '';
        $direction = str_starts_with($rawSort, '-') ? 'desc' : 'asc';
        $sortColumn = ltrim($rawSort, '-');

        if ($sortColumn !== '' && in_array($sortColumn, $allowedSorts, true)) {
            $query->orderBy($sortColumn, $direction);
        } else {
            $query->orderByDesc('is_default')->orderBy('id');
        }

        return $query->paginate($perPage);
    }

    public function findOrFail(int $roleId): Role
    {
        return Role::forMerchant(MerchantContext::id())
            ->where('guard_name', 'merchant')
            ->with('permissions')
            ->withCount(['users', 'permissions'])
            ->findOrFail($roleId);
    }

    public function create(array $data): Role
    {
        return DB::transaction(function () use ($data) {
            $role = Role::create([
                'name' => Str::lower(trim((string) $data['name'])),
                'display_name' => trim((string) $data['display_name']),
                'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : null,
                'guard_name' => 'merchant',
                'merchant_id' => MerchantContext::id(),
                'is_default' => false,
            ]);

            if (! empty($data['permissions'])) {
                $this->syncPermissions($role, $data['permissions']);
            }

            $this->forgetPermissionCache();

            return $role->load('permissions')->loadCount(['users', 'permissions']);
        });
    }

    public function update(int $roleId, array $data): Role
    {
        $role = $this->findOrFail($roleId);

        if ($role->name === 'owner') {
            throw ValidationException::withMessages([
                'role' => 'Role Owner bersifat permanen (akses penuh) dan tidak dapat diubah.',
            ]);
        }

        return DB::transaction(function () use ($role, $data) {
            $updates = [
                'display_name' => trim((string) $data['display_name']),
                'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : null,
            ];

            // Default role slug terkunci agar tidak merusak referensi sistem
            if (! $role->is_default && array_key_exists('name', $data) && $data['name'] !== null) {
                $updates['name'] = Str::lower(trim((string) $data['name']));
            }

            $role->update($updates);

            if (array_key_exists('permissions', $data)) {
                $this->syncPermissions($role, $data['permissions'] ?? []);
            }

            $this->forgetPermissionCache();

            return $role->load('permissions')->loadCount(['users', 'permissions']);
        });
    }

    public function duplicate(int $roleId): Role
    {
        $source = $this->findOrFail($roleId);
        $merchantId = MerchantContext::id();

        $baseSlug = Str::slug($source->name.'_copy', '_');
        $candidateSlug = $baseSlug;
        $suffix = 2;

        while (
            Role::forMerchant($merchantId)
                ->where('guard_name', 'merchant')
                ->where('name', $candidateSlug)
                ->exists()
        ) {
            $candidateSlug = $baseSlug.'_'.$suffix;
            $suffix++;
        }

        $permissionNames = $source->name === 'owner'
            ? Permission::where('guard_name', 'merchant')->pluck('name')->all()
            : $source->permissions->pluck('name')->all();

        return $this->create([
            'name' => $candidateSlug,
            'display_name' => trim($source->display_name.' (Salinan)'),
            'description' => $source->description,
            'permissions' => $permissionNames,
        ]);
    }

    public function delete(int $roleId): void
    {
        $role = $this->findOrFail($roleId);
        $this->ensureRoleNotDefault($role);
        $this->ensureRoleNotInUse($role);

        $role->delete();
        $this->forgetPermissionCache();
    }

    // -------------------------------------------------------
    // Permission Sync
    // -------------------------------------------------------

    public function syncPermissions(Role $role, array $permissionNames): void
    {
        $permissions = Permission::whereIn('name', $permissionNames)
            ->where('guard_name', 'merchant')
            ->get();

        $role->syncPermissions($permissions);
    }

    private function forgetPermissionCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    // -------------------------------------------------------
    // Default Roles (dipanggil saat merchant baru daftar)
    // -------------------------------------------------------

    public function createDefaultRoles(int $merchantId): void
    {
        $allPermissions = Permission::where('guard_name', 'merchant')
            ->pluck('name')
            ->toArray();

        $defaultRoles = $this->defaultRolesConfig($allPermissions);

        foreach ($defaultRoles as $config) {
            $role = Role::create([
                'name' => $config['name'],
                'display_name' => $config['display_name'],
                'description' => $config['description'],
                'guard_name' => 'merchant',
                'merchant_id' => $merchantId,
                'is_default' => true,
            ]);

            $role->syncPermissions($config['permissions']);
        }
    }

    // -------------------------------------------------------
    // Private Helpers
    // -------------------------------------------------------

    private function ensureRoleNotDefault(Role $role): void
    {
        if ($role->is_default) {
            throw ValidationException::withMessages([
                'role' => 'Role bawaan sistem tidak dapat dihapus.',
            ]);
        }
    }

    private function ensureRoleNotInUse(Role $role): void
    {
        if ($role->users()->count() > 0) {
            throw ValidationException::withMessages([
                'role' => 'Role masih digunakan oleh staf aktif sehingga tidak dapat dihapus.',
            ]);
        }
    }

    public function defaultRolesConfig(array $allPermissions): array
    {
        $filterAllowed = fn (array $desired): array => array_values(array_intersect($desired, $allPermissions));

        return [
            [
                'name' => 'owner',
                'display_name' => 'Owner',
                'description' => 'Akses penuh ke semua fitur.',
                'permissions' => [],
            ],
            [
                'name' => 'manager',
                'display_name' => 'Manager',
                'description' => 'Akses ke semua fitur kecuali pengaturan kritis.',
                'permissions' => array_values(array_filter(
                    $allPermissions,
                    fn ($p) => ! in_array($p, [
                        'core.setting.update',
                        'core.role.delete',
                        'core.user.delete',
                    ], true)
                )),
            ],
            [
                'name' => 'kasir',
                'display_name' => 'Kasir',
                'description' => 'Akses ke transaksi penjualan.',
                'permissions' => $filterAllowed([
                    'core.dashboard.view',
                    'product.view',
                    'product.category.view',
                    'partner.customer.view',
                    'partner.customer.create',
                    'partner.customer.update',
                    'sales.view',
                    'sales.create',
                    'sales.discount',
                ]),
            ],
            [
                'name' => 'staff_outlet',
                'display_name' => 'Staf Outlet',
                'description' => 'Operasional POS, permintaan stok cabang, dan penerimaan transfer.',
                'permissions' => $filterAllowed([
                    'core.dashboard.view',
                    'product.view',
                    'product.category.view',
                    'partner.customer.view',
                    'partner.customer.create',
                    'partner.customer.update',
                    'sales.view',
                    'sales.create',
                    'sales.discount',
                    'core.warehouse.view',
                    'inventory.view',
                    'inventory.movement.view',
                    'inventory.opname.view',
                    'inventory.opname.count',
                    'inventory.request.view',
                    'inventory.request.create',
                    'inventory.request.update',
                    'inventory.request.delete',
                    'inventory.request.cancel',
                    'inventory.transfer.view',
                    'inventory.transfer.receive',
                ]),
            ],
            [
                'name' => 'gudang',
                'display_name' => 'Gudang',
                'description' => 'Pengelolaan stok gudang, pemenuhan permintaan, transfer stok, penerimaan barang, dan PR.',
                'permissions' => $filterAllowed([
                    'core.dashboard.view',
                    'product.view',
                    'product.category.view',
                    'partner.supplier.view',
                    'core.warehouse.view',
                    'inventory.view',
                    'inventory.movement.view',
                    'inventory.report',
                    'inventory.threshold.view',
                    'inventory.threshold.update',
                    'inventory.adjustment.view',
                    'inventory.adjustment.create',
                    'inventory.opname.view',
                    'inventory.opname.create',
                    'inventory.opname.count',
                    'inventory.request.view',
                    'inventory.request.approve',
                    'inventory.request.cancel',
                    'inventory.transfer.view',
                    'inventory.transfer.create',
                    'inventory.transfer.update',
                    'inventory.transfer.delete',
                    'inventory.transfer.ship',
                    'inventory.transfer.receive',
                    'inventory.transfer.cancel',
                    'purchase.request.view',
                    'purchase.request.create',
                    'purchase.request.update',
                    'purchase.request.submit',
                    'purchase.request.recommend',
                    'purchase.order.view',
                    'purchase.receipt.view',
                    'purchase.receipt.create',
                    'purchase.receipt.update',
                    'purchase.receipt.post',
                    'purchase.return.view',
                    'purchase.return.create',
                ]),
            ],
            [
                'name' => 'purchasing',
                'display_name' => 'Purchasing',
                'description' => 'Pengadaan ke supplier: PR ke PO, faktur pembelian, dan retur.',
                'permissions' => $filterAllowed([
                    'core.dashboard.view',
                    'product.view',
                    'product.category.view',
                    'partner.supplier.view',
                    'partner.supplier.create',
                    'partner.supplier.update',
                    'core.warehouse.view',
                    'inventory.view',
                    'purchase.request.view',
                    'purchase.request.create',
                    'purchase.request.update',
                    'purchase.request.submit',
                    'purchase.request.convert',
                    'purchase.request.close',
                    'purchase.request.recommend',
                    'purchase.order.view',
                    'purchase.order.create',
                    'purchase.order.update',
                    'purchase.order.delete',
                    'purchase.order.cancel',
                    'purchase.order.close',
                    'purchase.receipt.view',
                    'purchase.receipt.create',
                    'purchase.receipt.update',
                    'purchase.receipt.post',
                    'purchase.invoice.view',
                    'purchase.invoice.create',
                    'purchase.invoice.update',
                    'purchase.invoice.post',
                    'purchase.return.view',
                    'purchase.return.create',
                    'purchase.return.update',
                    'purchase.return.post',
                ]),
            ],
        ];
    }
}
