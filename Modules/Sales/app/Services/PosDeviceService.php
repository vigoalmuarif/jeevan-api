<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Services\AddonService;
use Modules\Merchant\Services\LimitResolver;
use Modules\Sales\Enums\CashierShiftStatus;
use Modules\Sales\Enums\PosDeviceStatus;
use Modules\Sales\Models\CashierShift;
use Modules\Sales\Models\PosDevice;
use Modules\User\Models\User;

class PosDeviceService
{
    public const PAIRING_TTL_MINUTES = 15;

    private const PAIRING_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly LimitResolver $limitResolver,
        private readonly AddonService $addonService,
        private readonly PosDeviceResolver $deviceResolver,
        private readonly PosCustomerDisplayService $customerDisplayService,
    ) {}

    /**
     * Ringkasan kuota perangkat kasir (base plan + add-on extra_pos_device vs terpakai).
     *
     * @return array{used:int,base_limit:int,extra_limit:int,limit:int,remaining:?int,is_unlimited:bool,is_exceeded:bool}
     */
    public function quotaSummary(?Merchant $merchant = null): array
    {
        $merchant ??= MerchantContext::getOrFail();

        $used = $this->countQuotaConsumingDevices((int) $merchant->id);
        $plan = $merchant->activeSubscription?->plan;
        $baseLimit = $plan ? (int) $plan->getLimit('max_pos_devices') : -1;
        $hasAddonTables = Schema::hasTable('merchant_addons') && Schema::hasTable('addons');
        $extraLimit = ($baseLimit !== -1 && $hasAddonTables)
            ? (int) $this->addonService->getExtraLimit($merchant, 'max_pos_devices')
            : 0;
        $effectiveLimit = $this->limitResolver->getEffectiveLimit($merchant, 'max_pos_devices');
        $isUnlimited = $effectiveLimit === -1;

        return [
            'used' => $used,
            'base_limit' => $baseLimit,
            'extra_limit' => $extraLimit,
            'limit' => $effectiveLimit,
            'remaining' => $isUnlimited ? null : max(0, $effectiveLimit - $used),
            'is_unlimited' => $isUnlimited,
            'is_exceeded' => ! $isUnlimited && $used > $effectiveLimit,
        ];
    }

    public function list(array $filters = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);

        $with = [
            'branch:id,name,code',
            'activeUser:id,name,username',
            'activatedByUser:id,name',
            'revokedByUser:id,name',
        ];
        if (Schema::hasTable('pos_customer_displays')) {
            $with[] = 'activeCustomerDisplay';
        }

        $query = PosDevice::query()
            ->where('merchant_id', $merchantId)
            ->with($with);

        $filter = is_array($filters['filter'] ?? null) ? $filters['filter'] : [];
        $branchId = $filter['branch_id'] ?? $filters['branch_id'] ?? null;
        $status = $filter['status'] ?? $filters['status'] ?? null;
        $excludeRevoked = $filter['exclude_revoked'] ?? $filters['exclude_revoked'] ?? false;
        $rawSearch = $filter['search'] ?? $filters['search'] ?? null;

        if (! empty($branchId)) {
            $query->where('branch_id', (int) $branchId);
        }

        if (! empty($status)) {
            $query->where('status', (string) $status);
        } else {
            // Secara default tetap tampilkan semua kecuali bila filter menyembunyikan revoked
            if (filter_var($excludeRevoked, FILTER_VALIDATE_BOOLEAN)) {
                $query->where('status', '!=', PosDeviceStatus::Revoked->value);
            }
        }

        if (! empty($rawSearch)) {
            $search = mb_strtolower(trim((string) $rawSearch));
            $like = "%{$search}%";
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(code) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(notes, \'\')) LIKE ?', [$like]);
            });
        }

        $sortParam = trim((string) ($filters['sort'] ?? ''));
        $direction = str_starts_with($sortParam, '-') ? 'desc' : 'asc';
        $column = ltrim($sortParam, '-');
        $allowedSorts = ['name', 'code', 'status', 'last_seen_at', 'created_at'];

        if ($column !== '' && in_array($column, $allowedSorts, true)) {
            $query->orderBy($column, $direction)->orderBy('id');
        } else {
            $query
                ->orderByRaw("CASE status WHEN 'active' THEN 1 WHEN 'pending' THEN 2 WHEN 'suspended' THEN 3 ELSE 4 END")
                ->orderBy('code')
                ->orderBy('id');
        }

        return $query->paginate($perPage);
    }

    public function findOrFail(int $deviceId): PosDevice
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $with = [
            'branch:id,name,code',
            'activeUser:id,name,username',
            'activatedByUser:id,name',
            'revokedByUser:id,name',
            'events' => fn ($q) => $q->with('user:id,name')->limit(30),
        ];
        if (Schema::hasTable('pos_customer_displays')) {
            $with[] = 'activeCustomerDisplay';
        }

        return PosDevice::query()
            ->where('merchant_id', $merchantId)
            ->with($with)
            ->findOrFail($deviceId);
    }

    public function unbindCustomerDisplay(int $deviceId, User $actor): PosDevice
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        /** @var PosDevice $device */
        $device = PosDevice::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($deviceId);

        $this->customerDisplayService->unbindForPosDevice($device, $actor);

        return $this->findOrFail($deviceId);
    }

    /**
     * Buat slot perangkat kasir baru dan langsung terbitkan kode aktivasi pertama (15 menit).
     *
     * @return array{device:PosDevice,pairing_code:string,pairing_code_expires_at:string}
     */
    public function create(array $data, User $actor, ?Request $request = null): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $branchId = (int) $data['branch_id'];

        $this->assertValidBranch($merchantId, $branchId);

        return DB::transaction(function () use ($merchant, $merchantId, $branchId, $data, $actor, $request) {
            $this->lockMerchantAndAssertWithinQuota($merchant);

            $code = ! empty($data['code'])
                ? strtoupper(trim((string) $data['code']))
                : $this->generateNextCode($merchantId);

            $this->assertUniqueCode($merchantId, $code);

            [$plainCode, $codeHash, $expiresAt] = $this->createPairingCodeTuple($merchantId);

            $device = new PosDevice([
                'branch_id' => $branchId,
                'code' => $code,
                'name' => trim((string) $data['name']),
                'status' => PosDeviceStatus::Pending->value,
                'pairing_code_expires_at' => $expiresAt,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $device->merchant_id = $merchantId;
            $device->pairing_code_hash = $codeHash;
            $device->save();

            $this->deviceResolver->logEvent($device, (int) $actor->id, 'created', $request, [
                'code' => $device->code,
                'name' => $device->name,
                'branch_id' => $branchId,
            ]);

            return [
                'device' => $device->fresh(['branch:id,name,code', 'activeUser:id,name,username']),
                'pairing_code' => $plainCode,
                'pairing_code_expires_at' => $expiresAt->toIso8601String(),
            ];
        });
    }

    /**
     * Shortcut khusus Owner / sales.device.manage: buat slot baru dan langsung ikat ke browser saat ini.
     *
     * @return array{device:PosDevice,raw_token:string}
     */
    public function quickRegisterCurrentBrowser(array $data, Request $request, User $actor): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $branchId = (int) $data['branch_id'];

        $this->assertValidBranch($merchantId, $branchId);

        if (! $actor->canAccessBranch($branchId)) {
            throw ValidationException::withMessages([
                'branch_id' => 'Anda tidak memiliki akses ke cabang yang dipilih.',
            ]);
        }

        return DB::transaction(function () use ($merchant, $merchantId, $branchId, $data, $request, $actor) {
            $this->lockMerchantAndAssertWithinQuota($merchant);

            $code = ! empty($data['code'])
                ? strtoupper(trim((string) $data['code']))
                : $this->generateNextCode($merchantId);

            $this->assertUniqueCode($merchantId, $code);

            $rawToken = $this->generateRawDeviceToken();
            $meta = $this->deviceResolver->extractFingerprintMeta($request);

            $device = new PosDevice([
                'branch_id' => $branchId,
                'code' => $code,
                'name' => trim((string) $data['name']),
                'status' => PosDeviceStatus::Active->value,
                'token_prefix' => substr($rawToken, 0, 12),
                'device_fingerprint_meta' => $meta,
                'last_user_agent' => Str::limit((string) $request->userAgent(), 512, ''),
                'last_ip_address' => $request->ip(),
                'last_seen_at' => now(),
                'active_user_id' => $actor->id,
                'active_session_id' => $request->hasSession() ? $request->session()->getId() : null,
                'active_session_touched_at' => now(),
                'activated_at' => now(),
                'activated_by' => $actor->id,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $device->merchant_id = $merchantId;
            $device->token_hash = hash('sha256', $rawToken);
            $device->save();

            $this->deviceResolver->logEvent($device, (int) $actor->id, 'quick_registered', $request, [
                'fingerprint' => $meta,
            ]);

            return [
                'device' => $device->fresh(['branch:id,name,code', 'activeUser:id,name,username', 'activatedByUser:id,name']),
                'raw_token' => $rawToken,
            ];
        });
    }

    /**
     * Aktivasi browser fisik saat ini menggunakan kode pairing sekali pakai dari Owner/Manager.
     *
     * @return array{device:PosDevice,raw_token:string}
     */
    public function activateCurrentBrowser(string $pairingCode, Request $request, User $actor): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $normalized = $this->normalizePairingCode($pairingCode);
        if (strlen($normalized) < 6) {
            throw ValidationException::withMessages([
                'pairing_code' => 'Format kode aktivasi tidak valid.',
            ]);
        }

        $codeHash = $this->hashPairingCode((int) $merchantId, $normalized);

        return DB::transaction(function () use ($merchantId, $codeHash, $request, $actor) {
            /** @var PosDevice|null $device */
            $device = PosDevice::query()
                ->where('merchant_id', $merchantId)
                ->where('pairing_code_hash', $codeHash)
                ->lockForUpdate()
                ->first();

            if (! $device) {
                throw ValidationException::withMessages([
                    'pairing_code' => 'Kode aktivasi tidak ditemukan atau sudah digunakan.',
                ]);
            }

            if ($device->status !== PosDeviceStatus::Pending) {
                throw ValidationException::withMessages([
                    'pairing_code' => 'Perangkat ini tidak dalam status menunggu aktivasi.',
                ]);
            }

            if ($device->pairing_code_expires_at === null || $device->pairing_code_expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'pairing_code' => 'Kode aktivasi telah kedaluwarsa. Minta Owner/Manager menerbitkan kode baru.',
                ]);
            }

            if (! $actor->canAccessBranch((int) $device->branch_id)) {
                throw ValidationException::withMessages([
                    'pairing_code' => 'Akun Anda tidak memiliki akses ke cabang yang terikat pada perangkat ini.',
                ]);
            }

            $rawToken = $this->generateRawDeviceToken();
            $meta = $this->deviceResolver->extractFingerprintMeta($request);

            $device->token_hash = hash('sha256', $rawToken);
            $device->token_prefix = substr($rawToken, 0, 12);
            $device->pairing_code_hash = null;
            $device->pairing_code_expires_at = null;
            $device->status = PosDeviceStatus::Active;
            $device->device_fingerprint_meta = $meta;
            $device->last_user_agent = Str::limit((string) $request->userAgent(), 512, '');
            $device->last_ip_address = $request->ip();
            $device->last_seen_at = now();
            $device->active_user_id = $actor->id;
            $device->active_session_id = $request->hasSession() ? $request->session()->getId() : null;
            $device->active_session_touched_at = now();
            $device->activated_at = now();
            $device->activated_by = $actor->id;
            $device->updated_by = $actor->id;
            $device->save();

            $this->deviceResolver->logEvent($device, (int) $actor->id, 'activated', $request, [
                'fingerprint' => $meta,
            ]);

            return [
                'device' => $device->fresh(['branch:id,name,code', 'activeUser:id,name,username', 'activatedByUser:id,name']),
                'raw_token' => $rawToken,
            ];
        });
    }

    /**
     * Terbitkan ulang kode aktivasi untuk perangkat berstatus pending.
     *
     * @return array{device:PosDevice,pairing_code:string,pairing_code_expires_at:string}
     */
    public function regeneratePairingCode(int $deviceId, User $actor, ?Request $request = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return DB::transaction(function () use ($merchantId, $deviceId, $actor, $request) {
            /** @var PosDevice $device */
            $device = PosDevice::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($deviceId);

            if ($device->status !== PosDeviceStatus::Pending) {
                throw ValidationException::withMessages([
                    'device' => 'Kode aktivasi baru hanya dapat dibuat untuk perangkat berstatus Menunggu Aktivasi. Gunakan Reset Perangkat terlebih dahulu jika ingin mengganti perangkat fisik.',
                ]);
            }

            [$plainCode, $codeHash, $expiresAt] = $this->createPairingCodeTuple((int) $merchantId);

            $device->pairing_code_hash = $codeHash;
            $device->pairing_code_expires_at = $expiresAt;
            $device->updated_by = $actor->id;
            $device->save();

            $this->deviceResolver->logEvent($device, (int) $actor->id, 'pairing_generated', $request);

            return [
                'device' => $device->fresh(['branch:id,name,code', 'activeUser:id,name,username']),
                'pairing_code' => $plainCode,
                'pairing_code_expires_at' => $expiresAt->toIso8601String(),
            ];
        });
    }

    /**
     * Reset / Unbind perangkat fisik lama (ganti tablet / clear cache browser) TANPA menambah kuota baru.
     * Token lama langsung mati dan kode aktivasi baru langsung diterbitkan.
     *
     * @return array{device:PosDevice,pairing_code:string,pairing_code_expires_at:string}
     */
    public function unbind(int $deviceId, User $actor, ?string $reason = null, ?Request $request = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return DB::transaction(function () use ($merchantId, $deviceId, $actor, $reason, $request) {
            /** @var PosDevice $device */
            $device = PosDevice::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($deviceId);

            if ($device->status === PosDeviceStatus::Revoked) {
                throw ValidationException::withMessages([
                    'device' => 'Perangkat yang sudah dicabut permanen tidak dapat di-reset. Buat slot perangkat baru.',
                ]);
            }

            [$plainCode, $codeHash, $expiresAt] = $this->createPairingCodeTuple((int) $merchantId);

            $device->token_hash = null;
            $device->token_prefix = null;
            $device->active_session_id = null;
            $device->active_session_touched_at = null;
            $device->active_user_id = null;
            $device->device_fingerprint_meta = null;
            $device->status = PosDeviceStatus::Pending;
            $device->pairing_code_hash = $codeHash;
            $device->pairing_code_expires_at = $expiresAt;
            $device->updated_by = $actor->id;
            $device->save();

            $this->deviceResolver->logEvent($device, (int) $actor->id, 'unbound', $request, [
                'reason' => $reason,
            ]);

            $this->customerDisplayService->unbindForPosDevice($device, $actor);

            return [
                'device' => $device->fresh(['branch:id,name,code', 'activeUser:id,name,username']),
                'pairing_code' => $plainCode,
                'pairing_code_expires_at' => $expiresAt->toIso8601String(),
            ];
        });
    }

    public function update(int $deviceId, array $data, User $actor, ?Request $request = null): PosDevice
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return DB::transaction(function () use ($merchantId, $deviceId, $data, $actor, $request) {
            /** @var PosDevice $device */
            $device = PosDevice::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($deviceId);

            if ($device->status === PosDeviceStatus::Revoked) {
                throw ValidationException::withMessages([
                    'device' => 'Perangkat yang sudah dicabut permanen tidak dapat diubah.',
                ]);
            }

            if (array_key_exists('branch_id', $data) && (int) $data['branch_id'] !== (int) $device->branch_id) {
                $newBranchId = (int) $data['branch_id'];
                $this->assertValidBranch((int) $merchantId, $newBranchId);

                if (Schema::hasTable('cashier_shifts') && Schema::hasColumn('cashier_shifts', 'pos_device_id')) {
                    $hasOpenShift = CashierShift::query()
                        ->where('merchant_id', $merchantId)
                        ->where('pos_device_id', $device->id)
                        ->where('status', CashierShiftStatus::Open->value)
                        ->exists();

                    if ($hasOpenShift) {
                        throw ValidationException::withMessages([
                            'branch_id' => 'Tidak dapat memindahkan cabang perangkat saat masih ada shift kasir yang terbuka pada perangkat ini.',
                        ]);
                    }
                }

                $device->branch_id = $newBranchId;
            }

            if (array_key_exists('name', $data)) {
                $device->name = trim((string) $data['name']);
            }

            if (array_key_exists('notes', $data)) {
                $device->notes = $data['notes'] !== null && trim((string) $data['notes']) !== ''
                    ? trim((string) $data['notes'])
                    : null;
            }

            $device->updated_by = $actor->id;
            $device->save();

            $this->deviceResolver->logEvent($device, (int) $actor->id, 'updated', $request, [
                'name' => $device->name,
                'branch_id' => $device->branch_id,
            ]);

            return $device->fresh(['branch:id,name,code', 'activeUser:id,name,username', 'activatedByUser:id,name']);
        });
    }

    public function suspend(int $deviceId, User $actor, ?string $reason = null, ?Request $request = null): PosDevice
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return DB::transaction(function () use ($merchantId, $deviceId, $actor, $reason, $request) {
            /** @var PosDevice $device */
            $device = PosDevice::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($deviceId);

            if ($device->status !== PosDeviceStatus::Active) {
                throw ValidationException::withMessages([
                    'device' => 'Hanya perangkat berstatus Aktif yang dapat ditangguhkan.',
                ]);
            }

            $device->status = PosDeviceStatus::Suspended;
            $device->active_session_id = null;
            $device->active_session_touched_at = null;
            $device->updated_by = $actor->id;
            $device->save();

            $this->deviceResolver->logEvent($device, (int) $actor->id, 'suspended', $request, [
                'reason' => $reason,
            ]);

            $this->customerDisplayService->unbindForPosDevice($device, $actor);

            return $device->fresh(['branch:id,name,code', 'activeUser:id,name,username', 'activatedByUser:id,name']);
        });
    }

    public function resume(int $deviceId, User $actor, ?Request $request = null): PosDevice
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return DB::transaction(function () use ($merchantId, $deviceId, $actor, $request) {
            /** @var PosDevice $device */
            $device = PosDevice::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($deviceId);

            if ($device->status !== PosDeviceStatus::Suspended) {
                throw ValidationException::withMessages([
                    'device' => 'Hanya perangkat berstatus Ditangguhkan yang dapat diaktifkan kembali.',
                ]);
            }

            $device->status = filled($device->token_hash)
                ? PosDeviceStatus::Active
                : PosDeviceStatus::Pending;
            $device->updated_by = $actor->id;
            $device->save();

            $this->deviceResolver->logEvent($device, (int) $actor->id, 'resumed', $request);

            return $device->fresh(['branch:id,name,code', 'activeUser:id,name,username', 'activatedByUser:id,name']);
        });
    }

    /**
     * Cabut permanen perangkat kasir — langsung mematikan cookie dan membebaskan 1 slot kuota.
     */
    public function revoke(int $deviceId, User $actor, ?string $reason = null, ?Request $request = null): PosDevice
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return DB::transaction(function () use ($merchantId, $deviceId, $actor, $reason, $request) {
            /** @var PosDevice $device */
            $device = PosDevice::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($deviceId);

            if ($device->status === PosDeviceStatus::Revoked) {
                return $device->load(['branch:id,name,code', 'activeUser:id,name,username', 'revokedByUser:id,name']);
            }

            $device->status = PosDeviceStatus::Revoked;
            $device->token_hash = null;
            $device->token_prefix = null;
            $device->pairing_code_hash = null;
            $device->pairing_code_expires_at = null;
            $device->active_session_id = null;
            $device->active_session_touched_at = null;
            $device->active_user_id = null;
            $device->revoked_at = now();
            $device->revoked_by = $actor->id;
            $device->revoke_reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
            $device->updated_by = $actor->id;
            $device->save();

            $this->deviceResolver->logEvent($device, (int) $actor->id, 'revoked', $request, [
                'reason' => $device->revoke_reason,
            ]);

            $this->customerDisplayService->unbindForPosDevice($device, $actor);

            return $device->fresh(['branch:id,name,code', 'activeUser:id,name,username', 'revokedByUser:id,name']);
        });
    }

    private function lockMerchantAndAssertWithinQuota(Merchant $merchant): void
    {
        DB::table('merchants')
            ->where('id', $merchant->id)
            ->lockForUpdate()
            ->first(['id']);

        if (
            ! Schema::hasTable('subscriptions')
            || ! Schema::hasTable('plans')
            || ! Schema::hasTable('plan_limits')
        ) {
            return;
        }

        $limit = $this->limitResolver->getEffectiveLimit($merchant, 'max_pos_devices');
        if ($limit === -1) {
            return;
        }

        $used = $this->countQuotaConsumingDevices((int) $merchant->id);
        if ($used >= $limit) {
            throw ValidationException::withMessages([
                'device' => "Kuota perangkat kasir POS Anda sudah mencapai batas maksimal ({$used}/{$limit}). Ajukan add-on \"Tambahan Perangkat Kasir (POS)\" atau upgrade paket untuk menambah terminal baru.",
            ]);
        }
    }

    private function countQuotaConsumingDevices(int $merchantId): int
    {
        if (! Schema::hasTable('pos_devices')) {
            return 0;
        }

        return PosDevice::query()
            ->where('merchant_id', $merchantId)
            ->whereIn('status', PosDeviceStatus::quotaStatuses())
            ->count();
    }

    private function assertValidBranch(int $merchantId, int $branchId): void
    {
        $exists = DB::table('branches')
            ->where('id', $branchId)
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang tidak ditemukan atau tidak aktif.',
            ]);
        }
    }

    private function assertUniqueCode(int $merchantId, string $code): void
    {
        $exists = PosDevice::withoutGlobalScopes()
            ->where('merchant_id', $merchantId)
            ->where('code', $code)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'code' => "Kode perangkat {$code} sudah digunakan pada merchant ini.",
            ]);
        }
    }

    private function generateNextCode(int $merchantId): string
    {
        $existingCodes = PosDevice::withoutGlobalScopes()
            ->where('merchant_id', $merchantId)
            ->pluck('code')
            ->all();

        $maxNumber = 0;
        foreach ($existingCodes as $code) {
            if (preg_match('/^POS-(\d+)$/i', (string) $code, $matches)) {
                $maxNumber = max($maxNumber, (int) $matches[1]);
            }
        }

        $next = $maxNumber + 1;
        do {
            $candidate = sprintf('POS-%02d', $next);
            $next++;
        } while (in_array($candidate, $existingCodes, true));

        return $candidate;
    }

    private function generateRawDeviceToken(): string
    {
        return 'jvd_'.bin2hex(random_bytes(32));
    }

    /**
     * @return array{0:string,1:string,2:Carbon}
     */
    private function createPairingCodeTuple(int $merchantId): array
    {
        $alphabet = self::PAIRING_ALPHABET;
        $maxIndex = strlen($alphabet) - 1;
        $raw = '';
        for ($i = 0; $i < 8; $i++) {
            $raw .= $alphabet[random_int(0, $maxIndex)];
        }

        $formatted = substr($raw, 0, 4).'-'.substr($raw, 4, 4);
        $hash = $this->hashPairingCode($merchantId, $raw);
        $expiresAt = now()->addMinutes(self::PAIRING_TTL_MINUTES);

        return [$formatted, $hash, $expiresAt];
    }

    private function normalizePairingCode(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($code))) ?? '';
    }

    private function hashPairingCode(int $merchantId, string $normalizedCode): string
    {
        return hash('sha256', $merchantId.':'.$normalizedCode);
    }
}
