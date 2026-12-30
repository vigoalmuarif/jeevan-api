<?php

namespace Modules\User\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Abstracts\BaseService;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Services\LimitResolver;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Modules\Permission\Models\Role;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;

class UserService extends BaseService
{
    public function __construct(
        private readonly LimitResolver $limitResolver,
        private readonly ?SingleSessionService $singleSessionService = null,
    ) {}

    public function list(array $filters = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));

        $query = User::query()
            ->where('merchant_id', $merchantId)
            ->with(['roles', 'branches', 'warehouses'])
            ->when(
                isset($filters['search']) && trim((string) $filters['search']) !== '',
                function ($q) use ($filters) {
                    $term = trim((string) $filters['search']);
                    $q->where(function ($inner) use ($term) {
                        $inner->where('name', 'like', "%{$term}%")
                            ->orWhere('username', 'like', "%{$term}%")
                            ->orWhere('email', 'like', "%{$term}%")
                            ->orWhere('phone', 'like', "%{$term}%");
                    });
                }
            )
            ->when(
                isset($filters['is_active']) && $filters['is_active'] !== '',
                fn ($q) => $q->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN))
            )
            ->when(
                isset($filters['role']) && trim((string) $filters['role']) !== '',
                fn ($q) => $q->whereHas('roles', fn ($rq) => $rq
                    ->where('roles.name', trim((string) $filters['role']))
                    ->where('roles.merchant_id', $merchantId)
                )
            )
            ->when(
                isset($filters['branch_id']) && is_numeric($filters['branch_id']),
                function ($q) use ($filters) {
                    $branchId = (int) $filters['branch_id'];
                    $q->where(function ($inner) use ($branchId) {
                        $inner->where('is_all_branches', true)
                            ->orWhereHas('branches', fn ($bq) => $bq->where('branches.id', $branchId));
                    });
                }
            );

        $allowedSorts = ['name', 'username', 'email', 'last_login_at', 'created_at', 'is_active'];
        $rawSort = isset($filters['sort']) ? trim((string) $filters['sort']) : '';
        $direction = str_starts_with($rawSort, '-') ? 'desc' : 'asc';
        $sortColumn = ltrim($rawSort, '-');

        if ($sortColumn !== '' && in_array($sortColumn, $allowedSorts, true)) {
            $query->orderBy($sortColumn, $direction);
        } else {
            $query->latest('id');
        }

        return $query->paginate($perPage);
    }

    /**
     * @return array{used:int,limit:int,remaining:int|null,is_unlimited:bool}
     */
    public function quotaSummary(): array
    {
        $merchant = MerchantContext::getOrFail();
        $used = User::query()
            ->where('merchant_id', $merchant->id)
            ->count();

        $limit = $this->limitResolver->getEffectiveLimit($merchant, 'max_users');
        $isUnlimited = $limit <= 0;

        return [
            'used' => $used,
            'limit' => $limit,
            'remaining' => $isUnlimited ? null : max(0, $limit - $used),
            'is_unlimited' => $isUnlimited,
        ];
    }

    /**
     * Daftar opsi role milik merchant aktif untuk dropdown Manajemen Staf.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function roleOptions(): Collection
    {
        $merchantId = MerchantContext::id();

        return Role::forMerchant($merchantId)
            ->with('permissions:id,name')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get()
            ->map(function (Role $role) {
                $permNames = $role->permissions->pluck('name')->all();
                $canUsePos = $role->name === 'owner'
                    || count(array_intersect($permNames, ['sales.create', 'sales.void', 'sales.shift.manage'])) > 0;

                return [
                    'id' => $role->id,
                    'name' => $role->name,
                    'display_name' => $role->display_name ?? Str::title(str_replace('_', ' ', $role->name)),
                    'description' => $role->description,
                    'is_default' => (bool) $role->is_default,
                    'can_use_pos' => $canUsePos,
                ];
            })
            ->values();
    }

    public function findOrFail(int $userId): User
    {
        return User::query()
            ->where('merchant_id', MerchantContext::id())
            ->with(['roles', 'branches', 'warehouses'])
            ->findOrFail($userId);
    }

    public function create(array $data): User
    {
        $this->ensureWithinUserQuota();

        return DB::transaction(function () use ($data) {
            $user = User::create([
                'merchant_id' => MerchantContext::id(),
                'name' => trim((string) $data['name']),
                'username' => Str::lower(Str::slug((string) $data['username'], '_')),
                'email' => Str::lower(trim((string) $data['email'])),
                'phone' => isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null,
                'password' => Hash::make((string) $data['password']),
                'is_active' => $data['is_active'] ?? true,
                'is_all_branches' => $data['is_all_branches'] ?? false,
            ]);

            if (! empty($data['role'])) {
                $this->assignRole($user, (string) $data['role']);
            }

            if (! $user->is_all_branches && ! empty($data['branch_ids'])) {
                $this->syncBranches($user, $data['branch_ids']);
            }
            if (! $user->is_all_branches && ! empty($data['warehouse_ids'])) {
                $this->syncWarehouses($user, $data['warehouse_ids']);
            }

            return $user->load(['roles', 'branches', 'warehouses']);
        });
    }

    public function update(int $userId, array $data): User
    {
        $user = $this->findOrFail($userId);

        $targetActive = (bool) $data['is_active'];
        $targetRole = isset($data['role']) ? (string) $data['role'] : null;

        if (! $targetActive) {
            $this->ensureNotSelfAction($user, 'Anda tidak dapat menonaktifkan akun Anda sendiri.');
            $this->ensureNotLastOwner($user, 'Tidak dapat menonaktifkan satu-satunya akun Owner aktif.');
        }

        if ($targetRole !== null && $targetRole !== 'owner') {
            $this->ensureNotLastOwner($user, 'Tidak dapat mengubah role satu-satunya akun Owner aktif.');
        }

        return DB::transaction(function () use ($user, $data, $targetActive, $targetRole) {
            $updates = [
                'name' => trim((string) $data['name']),
                'phone' => isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null,
                'is_active' => $targetActive,
                'is_all_branches' => (bool) ($data['is_all_branches'] ?? false),
            ];

            if (array_key_exists('username', $data) && $data['username'] !== null) {
                $updates['username'] = Str::lower(Str::slug((string) $data['username'], '_'));
            }

            if (array_key_exists('email', $data) && $data['email'] !== null) {
                $updates['email'] = Str::lower(trim((string) $data['email']));
            }

            $user->update($updates);

            if ($targetRole !== null && $targetRole !== '') {
                $this->assignRole($user, $targetRole);
            }

            if ($user->is_all_branches) {
                $user->branches()->detach();
                $user->warehouses()->detach();
            } else {
                if (array_key_exists('branch_ids', $data)) {
                    $this->syncBranches($user, $data['branch_ids'] ?? []);
                }
                if (array_key_exists('warehouse_ids', $data)) {
                    $this->syncWarehouses($user, $data['warehouse_ids'] ?? []);
                }
            }

            // Jika role baru tidak memiliki akses POS, matikan PIN POS secara otomatis
            $user->unsetRelation('roles');
            if ($user->pos_pin_enabled && ! $user->canUsePos()) {
                $user->pos_pin_enabled = false;
                $user->save();
            }

            if (! $targetActive) {
                $this->sessionService()->forceLogoutUser($user, SingleSessionService::REASON_ACCOUNT_DISABLED);
            }

            return $user->load(['roles', 'branches', 'warehouses']);
        });
    }

    public function delete(int $userId): void
    {
        $user = $this->findOrFail($userId);

        $this->ensureNotSelfAction($user, 'Anda tidak dapat menghapus akun Anda sendiri.');
        $this->ensureNotLastOwner($user, 'Tidak dapat menghapus satu-satunya akun Owner aktif.');

        $this->sessionService()->forceLogoutUser($user, SingleSessionService::REASON_ACCOUNT_DISABLED);
        $user->delete();
    }

    public function resetPassword(int $userId, string $password): void
    {
        $user = $this->findOrFail($userId);

        $user->update([
            'password' => Hash::make($password),
        ]);

        $this->sessionService()->forceLogoutUser($user, SingleSessionService::REASON_FORCE_LOGGED_OUT);
    }

    public function forceLogout(int $userId): User
    {
        $user = $this->findOrFail($userId);

        $this->ensureNotSelfAction($user, 'Gunakan tombol Keluar untuk mengakhiri sesi Anda sendiri.');

        $this->sessionService()->forceLogoutUser($user, SingleSessionService::REASON_FORCE_LOGGED_OUT);

        return $user->fresh(['roles', 'branches', 'warehouses']);
    }

    /**
     * Atur, ubah, atau nonaktifkan PIN POS 6 digit untuk staf yang memiliki akses POS/Owner.
     *
     * @param  array{enabled:bool,pin?:string|null,clear_pin?:bool|null}  $data
     */
    public function updatePosPin(int $userId, array $data): User
    {
        $user = $this->findOrFail($userId);

        if (! $user->canUsePos()) {
            throw ValidationException::withMessages([
                'pin' => 'Hanya staf dengan peran Owner atau izin Kasir/POS yang dapat memiliki PIN POS.',
            ]);
        }

        $enabled = (bool) $data['enabled'];
        $pin = isset($data['pin']) && trim((string) $data['pin']) !== '' ? trim((string) $data['pin']) : null;
        $clearPin = (bool) ($data['clear_pin'] ?? false);

        if ($enabled) {
            if (! $user->hasPosPin() && $pin === null) {
                throw ValidationException::withMessages([
                    'pin' => 'PIN 6 digit wajib diisi saat mengaktifkan PIN POS pertama kali.',
                ]);
            }

            if ($pin !== null) {
                $user->pos_pin = Hash::make($pin);
                $user->pos_pin_updated_at = now();
            }

            $user->pos_pin_enabled = true;
        } else {
            $user->pos_pin_enabled = false;
            if ($clearPin) {
                $user->pos_pin = null;
                $user->pos_pin_updated_at = now();
            }
        }

        $user->save();

        return $user->load(['roles', 'branches', 'warehouses']);
    }

    // -------------------------------------------------------
    // Helpers
    // -------------------------------------------------------

    public function assignRole(User $user, string $roleName): void
    {
        $merchantId = MerchantContext::id();

        $role = Role::forMerchant($merchantId)
            ->where('name', $roleName)
            ->where('guard_name', 'merchant')
            ->firstOrFail();

        $registrar = app(PermissionRegistrar::class);
        $previousTeamId = $registrar->getPermissionsTeamId();

        try {
            $registrar->setPermissionsTeamId($merchantId);
            $user->syncRoles([$role]);
        } finally {
            $registrar->setPermissionsTeamId($previousTeamId);
        }
    }

    public function syncBranches(User $user, array $branchIds): void
    {
        $merchantId = MerchantContext::id();
        $uniqueIds = array_values(array_unique(array_map('intval', $branchIds)));

        $validBranchIds = Branch::where('merchant_id', $merchantId)
            ->whereIn('id', $uniqueIds)
            ->pluck('id')
            ->toArray();

        if (count($validBranchIds) !== count($uniqueIds)) {
            throw ValidationException::withMessages([
                'branch_ids' => 'Terdapat cabang yang tidak valid untuk merchant ini.',
            ]);
        }

        $pivotData = [];
        foreach ($validBranchIds as $branchId) {
            $pivotData[$branchId] = ['merchant_id' => $merchantId];
        }

        $user->branches()->sync($pivotData);
    }

    public function syncWarehouses(User $user, array $warehouseIds): void
    {
        $merchantId = MerchantContext::id();
        $uniqueIds = array_values(array_unique(array_map('intval', $warehouseIds)));

        $validWarehouseIds = Warehouse::where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereIn('id', $uniqueIds)
            ->pluck('id')
            ->toArray();

        if (count($validWarehouseIds) !== count($uniqueIds)) {
            throw ValidationException::withMessages([
                'warehouse_ids' => 'Terdapat gudang yang tidak valid atau nonaktif.',
            ]);
        }

        $pivotData = [];
        foreach ($validWarehouseIds as $whId) {
            $pivotData[$whId] = ['merchant_id' => $merchantId];
        }

        $user->warehouses()->sync($pivotData);
    }

    private function sessionService(): SingleSessionService
    {
        return $this->singleSessionService ?? app(SingleSessionService::class);
    }

    private function ensureWithinUserQuota(): void
    {
        $quota = $this->quotaSummary();
        if (! $quota['is_unlimited'] && $quota['used'] >= $quota['limit']) {
            throw ValidationException::withMessages([
                'user' => "Kuota staf paket Anda sudah mencapai batas maksimal ({$quota['used']}/{$quota['limit']}).",
            ]);
        }
    }

    private function ensureNotSelfAction(User $user, string $message): void
    {
        $actingUser = request()->user('merchant');
        if ($actingUser !== null && (int) $user->id === (int) $actingUser->id) {
            throw ValidationException::withMessages([
                'user' => $message,
            ]);
        }
    }

    private function ensureNotLastOwner(User $user, string $message): void
    {
        $merchantId = MerchantContext::id();
        $registrar = app(PermissionRegistrar::class);
        $previousTeamId = $registrar->getPermissionsTeamId();

        try {
            $registrar->setPermissionsTeamId($merchantId);
            $isOwner = $user->hasRole('owner');
        } finally {
            $registrar->setPermissionsTeamId($previousTeamId);
        }

        if (! $isOwner) {
            return;
        }

        $activeOwnerCount = User::query()
            ->where('users.merchant_id', $merchantId)
            ->where('users.is_active', true)
            ->whereHas('roles', fn ($q) => $q
                ->where('roles.name', 'owner')
                ->where('roles.merchant_id', $merchantId)
            )
            ->count();

        if ($activeOwnerCount <= 1) {
            throw ValidationException::withMessages([
                'user' => $message,
            ]);
        }
    }
}
