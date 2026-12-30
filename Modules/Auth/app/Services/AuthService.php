<?php

namespace Modules\Auth\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Hash;
use Modules\Auth\Transformers\AuthBranchResource;
use Modules\Auth\Transformers\AuthMerchantResource;
use Modules\Auth\Transformers\AuthSubscriptionResource;
use Modules\Auth\Transformers\AuthUserResource;
use Modules\Core\Abstracts\BaseService;
use Modules\Core\Traits\ApiResponse;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Services\MerchantService;
use Modules\Operational\Models\Branch;
use Modules\Permission\Services\PermissionCatalogService;
use Modules\Sales\Models\PosDevice;
use Modules\Sales\Services\PosDeviceResolver;
use Modules\User\Models\User;
use Modules\User\Services\SingleSessionService;

class AuthService extends BaseService
{
    use ApiResponse;

    public function __construct(
        private readonly MerchantService $merchantService,
        private readonly PermissionCatalogService $permissionCatalogService,
        private readonly ?SingleSessionService $singleSessionService = null,
        private readonly ?PosDeviceResolver $posDeviceResolver = null,
    ) {}

    public function login(array $request)
    {

        // Cari user
        $user = User::where(function ($query) use ($request) {
            $query->where('username', $request['username']);
        })
            ->first();

        // Validasi kredensial
        if (! $user || ! Hash::check($request['password'], $user->password)) {
            throw new AuthenticationException('Email atau password salah');
        }

        $accessible = $this->getAccessible($user);

        auth()->guard('merchant')->login($user);

        $httpRequest = request();
        if ($httpRequest->hasSession()) {
            $httpRequest->session()->regenerate();
        }

        $user->last_login_at = now();
        $user->save();

        $posDeviceId = isset($accessible['pos_device']['is_registered'], $accessible['pos_device']['id'])
            && $accessible['pos_device']['is_registered'] === true
            ? (int) $accessible['pos_device']['id']
            : null;

        $this->sessionService()->registerLoginSession($user, $httpRequest, $posDeviceId);

        if ($posDeviceId !== null && class_exists(PosDevice::class)) {
            $device = PosDevice::withoutGlobalScopes()->find($posDeviceId);
            if ($device) {
                $this->deviceResolver()->touchDeviceActivity($device, $httpRequest, $user);
            }
        }

        return $accessible;
    }

    public function sessionCheck(Request $request): array
    {
        /** @var User $user */
        $user = $request->user('merchant');
        $merchant = $user->merchant_id ? $user->merchant : null;

        return [
            'authenticated' => true,
            'user_id' => (int) $user->id,
            'pos_device' => $this->resolvePosDevicePayload($user, $merchant, $request),
        ];
    }

    public function logout(Request $request): void
    {
        /** @var User|null $user */
        $user = $request->user('merchant');
        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;

        if ($user instanceof User) {
            $this->sessionService()->clearLoginSession($user, $currentSessionId);
        }

        if ($request->hasSession()) {
            session()->forget('branch_id');
            auth()->guard('merchant')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        } else {
            auth()->guard('merchant')->logout();
        }
    }

    // -------------------------------------------------------
    //  Helpers
    // -------------------------------------------------------

    public function getAccessible(User $user)
    {
        $merchant = null;
        $branch = null;
        $roles = null;
        $modules = null;

        // Cek status user
        if (! $user->isActive()) {
            throw new AuthorizationException('Whopps! Akun kamu udah gak aktif 😭');
        }

        // ketika baru daftar gak punya merchant & branch, lewati flow ini
        if ($user->merchant_id) {
            // Ambil merchant yang bisa diakses
            $merchant = $this->getAccessibleMerchant($user);

            // Ambil branch yang bisa diakses
            $branch = $this->getAccessibleBranches($user);

            // Ambil roles yang bisa diakses
            $roles = $this->getAccessibleRoles($user);

            // Ambil roles yang bisa diakses
            $modules = $this->getAccessibleModules($merchant);
        }

        return $this->buildAuthPayload(
            $user,
            $merchant,
            $branch,
            $roles,
            $modules
        );
    }

    public function getAccessibleMerchant(User $user)
    {
        $user = $user->load('merchant');

        // Cek status merchant
        if (in_array($user->merchant->status, ['inactive', 'suspended'])) {
            throw new AuthorizationException('Whopps! Merchant udah gak atif 😭');
        }

        $this->merchantService->resolveMerchantContext($user);

        return $user->merchant;
    }

    private function getAccessibleBranches(User $user): ?Branch
    {
        $user->load('currentActiveBranch');

        if ($user->is_all_branches) {
            return Branch::where('merchant_id', $user->merchant_id)
                ->where('is_active', true)
                ->orderByDesc('is_main')
                ->orderBy('id')
                ->first();
        }

        if ($user->current_active_branch) {
            $activeBranch = $user->currentActiveBranch;
            if ($activeBranch && $activeBranch->is_active && (int) $activeBranch->merchant_id === (int) $user->merchant_id) {
                return $activeBranch;
            }
        }

        // Cari cabang aktif yang di-assign langsung ke user
        $branch = $user->branches()
            ->where('branches.merchant_id', $user->merchant_id)
            ->where('branches.is_active', true)
            ->first();

        // Fallback untuk staf gudang yang hanya di-assign ke gudang (tanpa branch_ids langsung)
        if (! $branch) {
            $warehouse = $user->warehouses()
                ->where('warehouses.merchant_id', $user->merchant_id)
                ->where('warehouses.is_active', true)
                ->with('branch')
                ->first();

            if ($warehouse) {
                if ($warehouse->branch && $warehouse->branch->is_active) {
                    $branch = $warehouse->branch;
                } else {
                    $branch = Branch::where('merchant_id', $user->merchant_id)
                        ->where('is_active', true)
                        ->orderByDesc('is_main')
                        ->orderBy('id')
                        ->first();
                }
            }
        }

        if (! $branch) {
            throw new AuthorizationException('Anda tidak memiliki akses ke cabang/gudang aktif mana pun.');
        }

        $user->current_active_branch = $branch->id;
        $user->save();

        return $branch;
    }

    public function getAccessibleRoles(User $user)
    {
        $user = $user->load('roles');

        // Cek status merchant
        if ($user->roles->count() === 0) {
            throw new AuthorizationException('Whopps! Kamu gak punya role akses 😭');
        }

        return $user?->roles;
    }

    public function getAccessibleModules(Merchant $merchant)
    {
        $merchant = $merchant->load('activeModules');

        // Cek status merchant
        if ($merchant->activeModules->count() === 0) {
            throw new AuthorizationException('Whopps! Merchant gak punya modul aktif 😭');
        }

        return $merchant?->activeModules?->pluck('code')->values();
    }

    public function getAccessibleMenus(Merchant $merchant)
    {
        $merchant = $merchant->load('activeModules');

        return $merchant->activeModules;
    }

    public function buildAuthPayload(
        User $user,
        ?Merchant $merchant,
        ?Branch $branch,
        ?SupportCollection $roles,
        ?SupportCollection $modules
    ): array {

        $merchant = $merchant ? $merchant?->load(['primaryIndustryPackage', 'activeSubscription', 'activeSubscription.plan']) : null;

        // $this->permissionCatalogService->forget();
        $permissions = $user->hasRole('owner') || $user->is_owner
            ? $this->permissionCatalogService?->allNames()
            : $user?->getAllPermissions()?->pluck('name')->values();

        $posDevice = $this->resolvePosDevicePayload($user, $merchant, request());

        // Jika login dari perangkat kasir terdaftar (mis. Kasir 1) dan user punya akses cabang perangkat,
        // arahkan active_branch otomatis mengikuti cabang milik perangkat fisik tersebut.
        if (
            $merchant !== null
            && ! empty($posDevice['is_registered'])
            && ! empty($posDevice['branch_id'])
            && $user->canAccessBranch((int) $posDevice['branch_id'])
        ) {
            $deviceBranch = Branch::query()
                ->where('merchant_id', $merchant->id)
                ->where('id', (int) $posDevice['branch_id'])
                ->where('is_active', true)
                ->first();

            if ($deviceBranch) {
                $branch = $deviceBranch;
            }
        }

        return [
            'needs_setup_wizard' => ! ($merchant && $branch && $modules && $roles),
            'user' => AuthUserResource::make($user),
            'merchant' => $merchant ? AuthMerchantResource::make($merchant) : null,
            'active_branch' => $branch ? AuthBranchResource::make($branch) : null,
            'industry_name' => $merchant ? $merchant?->primaryIndustryPackage?->name : null,
            'subscription' => $merchant ? AuthSubscriptionResource::make($merchant) : null,
            'is_all_branches' => $user->is_all_branches,
            'roles' => $roles ? $roles?->pluck('name')->values() : [],
            'permissions' => $permissions,
            'modules' => $modules ?? [],
            'pos_device' => $posDevice,
        ];
    }

    private function resolvePosDevicePayload(User $user, ?Merchant $merchant, Request $request): array
    {
        $resolver = $this->deviceResolver();
        $resolution = $resolver->resolveForRequest(
            request: $request,
            merchant: $merchant,
            user: $user,
            strictSecurityChecks: false,
        );

        return $resolver->serializeResolution($resolution);
    }

    private function sessionService(): SingleSessionService
    {
        return $this->singleSessionService ?? app(SingleSessionService::class);
    }

    private function deviceResolver(): PosDeviceResolver
    {
        return $this->posDeviceResolver ?? app(PosDeviceResolver::class);
    }
}
