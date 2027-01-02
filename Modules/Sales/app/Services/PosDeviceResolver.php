<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Helpers\SchemaCache;
use Modules\Merchant\Models\Merchant;
use Modules\Sales\Enums\PosDeviceStatus;
use Modules\Sales\Models\PosDevice;
use Modules\Sales\Models\PosDeviceEvent;
use Modules\User\Models\User;
use Modules\User\Services\SingleSessionService;
use Symfony\Component\HttpFoundation\Cookie as SymfonyCookie;

class PosDeviceResolver
{
    public const COOKIE_NAME = 'jeevan_pos_device';

    public const COOKIE_LIFETIME_MINUTES = 60 * 24 * 365; // 1 tahun

    public const LEASE_CONFLICT_WINDOW_MINUTES = 5;

    public const TOUCH_THROTTLE_SECONDS = 60;

    public function cookieName(): string
    {
        return (string) config('sales.pos_device.cookie_name', self::COOKIE_NAME);
    }

    public function makeDeviceCookie(string $rawToken): SymfonyCookie
    {
        return Cookie::make(
            name: $this->cookieName(),
            value: $rawToken,
            minutes: self::COOKIE_LIFETIME_MINUTES,
            path: (string) config('session.path', '/'),
            domain: config('session.domain'),
            secure: config('session.secure'),
            httpOnly: true,
            raw: false,
            sameSite: (string) config('session.same_site', 'lax'),
        );
    }

    public function makeForgetCookie(): SymfonyCookie
    {
        return Cookie::forget(
            name: $this->cookieName(),
            path: (string) config('session.path', '/'),
            domain: config('session.domain'),
        );
    }

    /**
     * Ekstrak metadata OS/Browser ringan dari User-Agent (tanpa versi minor agar tahan auto-update browser).
     *
     * @return array{os_family:string,browser_family:string,device_type:string}
     */
    public function extractFingerprintMeta(Request $request): array
    {
        $ua = strtolower((string) $request->userAgent());

        $osFamily = match (true) {
            str_contains($ua, 'android') => 'android',
            str_contains($ua, 'iphone') || str_contains($ua, 'ipad') || str_contains($ua, 'ipod') || str_contains($ua, 'ios') => 'ios',
            str_contains($ua, 'windows') => 'windows',
            str_contains($ua, 'macintosh') || str_contains($ua, 'mac os x') => 'macos',
            str_contains($ua, 'linux') => 'linux',
            default => 'unknown',
        };

        $browserFamily = match (true) {
            str_contains($ua, 'edg/') || str_contains($ua, 'edga/') || str_contains($ua, 'edgios/') => 'edge',
            str_contains($ua, 'opr/') || str_contains($ua, 'opera') => 'opera',
            str_contains($ua, 'firefox/') || str_contains($ua, 'fxios/') => 'firefox',
            str_contains($ua, 'chrome/') || str_contains($ua, 'crios/') => 'chrome',
            str_contains($ua, 'safari/') && ! str_contains($ua, 'chrome/') => 'safari',
            default => 'unknown',
        };

        $deviceType = match (true) {
            str_contains($ua, 'ipad') || str_contains($ua, 'tablet') || (str_contains($ua, 'android') && ! str_contains($ua, 'mobile')) => 'tablet',
            str_contains($ua, 'mobile') || str_contains($ua, 'iphone') || str_contains($ua, 'ipod') => 'mobile',
            $osFamily !== 'unknown' => 'desktop',
            default => 'unknown',
        };

        return [
            'os_family' => $osFamily,
            'browser_family' => $browserFamily,
            'device_type' => $deviceType,
        ];
    }

    /**
     * Resolve status perangkat kasir dari cookie HttpOnly pada request saat ini dalam scope merchant aktif.
     *
     * @return array{
     *     is_registered:bool,
     *     status:string,
     *     error_code:?string,
     *     message:?string,
     *     device:?PosDevice,
     *     enforcement_enabled:bool
     * }
     */
    public function resolveForRequest(
        Request $request,
        ?Merchant $merchant = null,
        ?User $user = null,
        bool $strictSecurityChecks = false,
    ): array {
        $enforcementEnabled = (bool) config('sales.pos_device.enforce', true);

        if (! SchemaCache::hasTable('pos_devices')) {
            return [
                'is_registered' => false,
                'status' => 'unregistered',
                'error_code' => 'POS_DEVICE_NOT_REGISTERED',
                'message' => 'Perangkat kasir belum terdaftar.',
                'device' => null,
                'enforcement_enabled' => $enforcementEnabled,
            ];
        }

        $merchantId = $merchant?->id ?? MerchantContext::id() ?? $user?->merchant_id;
        if (! $merchantId) {
            return [
                'is_registered' => false,
                'status' => 'unregistered',
                'error_code' => 'POS_DEVICE_NOT_REGISTERED',
                'message' => 'Konteks toko tidak tersedia.',
                'device' => null,
                'enforcement_enabled' => $enforcementEnabled,
            ];
        }

        $rawToken = $request->cookie($this->cookieName());
        if (! is_string($rawToken) || strlen(trim($rawToken)) < 20) {
            return [
                'is_registered' => false,
                'status' => 'unregistered',
                'error_code' => 'POS_DEVICE_NOT_REGISTERED',
                'message' => 'Perangkat ini belum terdaftar sebagai terminal Kasir POS.',
                'device' => null,
                'enforcement_enabled' => $enforcementEnabled,
            ];
        }

        $tokenHash = hash('sha256', trim($rawToken));

        /** @var PosDevice|null $device */
        $device = PosDevice::withoutGlobalScopes()
            ->with('branch:id,name,code,is_active')
            ->where('merchant_id', (int) $merchantId)
            ->where('token_hash', $tokenHash)
            ->whereNull('deleted_at')
            ->first();

        if (! $device) {
            return [
                'is_registered' => false,
                'status' => 'unregistered',
                'error_code' => 'POS_DEVICE_NOT_REGISTERED',
                'message' => 'Perangkat ini belum terdaftar atau kredensial perangkat sudah tidak berlaku.',
                'device' => null,
                'enforcement_enabled' => $enforcementEnabled,
            ];
        }

        if ($device->status === PosDeviceStatus::Suspended) {
            return [
                'is_registered' => false,
                'status' => PosDeviceStatus::Suspended->value,
                'error_code' => 'POS_DEVICE_SUSPENDED',
                'message' => "Perangkat {$device->name} ({$device->code}) sedang ditangguhkan oleh administrator.",
                'device' => $device,
                'enforcement_enabled' => $enforcementEnabled,
            ];
        }

        if ($device->status !== PosDeviceStatus::Active) {
            return [
                'is_registered' => false,
                'status' => $device->status->value,
                'error_code' => 'POS_DEVICE_REVOKED',
                'message' => "Perangkat {$device->name} ({$device->code}) sudah dicabut atau menunggu aktivasi ulang.",
                'device' => $device,
                'enforcement_enabled' => $enforcementEnabled,
            ];
        }

        if (! $device->branch || ! $device->branch->is_active) {
            return [
                'is_registered' => false,
                'status' => 'branch_inactive',
                'error_code' => 'POS_DEVICE_BRANCH_UNAUTHORIZED',
                'message' => "Cabang untuk perangkat {$device->name} tidak aktif.",
                'device' => $device,
                'enforcement_enabled' => $enforcementEnabled,
            ];
        }

        // Validasi apakah user memiliki akses ke cabang perangkat
        if ($user instanceof User && ! $user->canAccessBranch((int) $device->branch_id)) {
            return [
                'is_registered' => false,
                'status' => 'branch_unauthorized',
                'error_code' => 'POS_DEVICE_BRANCH_UNAUTHORIZED',
                'message' => "Akun Anda tidak memiliki akses ke cabang {$device->branch->name} untuk perangkat {$device->name}.",
                'device' => $device,
                'enforcement_enabled' => $enforcementEnabled,
            ];
        }

        if ($strictSecurityChecks) {
            // 1. Deteksi lonjakan OS / Browser family ekstrem (indikasi cookie dipindah ke mesin lain)
            $boundMeta = is_array($device->device_fingerprint_meta) ? $device->device_fingerprint_meta : [];
            $currentMeta = $this->extractFingerprintMeta($request);

            $boundOs = (string) ($boundMeta['os_family'] ?? 'unknown');
            $boundBrowser = (string) ($boundMeta['browser_family'] ?? 'unknown');
            $osMismatch = $boundOs !== 'unknown' && $currentMeta['os_family'] !== 'unknown' && $boundOs !== $currentMeta['os_family'];
            $browserMismatch = $boundBrowser !== 'unknown' && $currentMeta['browser_family'] !== 'unknown' && $boundBrowser !== $currentMeta['browser_family'];

            if ($osMismatch || $browserMismatch) {
                $this->logEvent($device, $user?->id, 'anomaly_detected', $request, [
                    'reason' => 'fingerprint_mismatch',
                    'bound' => $boundMeta,
                    'current' => $currentMeta,
                ]);

                return [
                    'is_registered' => false,
                    'status' => 'fingerprint_mismatch',
                    'error_code' => 'POS_DEVICE_FINGERPRINT_MISMATCH',
                    'message' => "Terdeteksi perubahan lingkungan perangkat pada {$device->name}. Hubungi Owner untuk reset/aktivasi ulang perangkat.",
                    'device' => $device,
                    'enforcement_enabled' => $enforcementEnabled,
                ];
            }

            // 2. Deteksi concurrent cookie cloning (2 user & 2 sesi live berbeda memakai cookie perangkat yang sama)
            if ($this->hasConcurrentCloneConflict($device, $request, $user)) {
                $this->logEvent($device, $user?->id, 'clone_suspected', $request, [
                    'existing_user_id' => $device->active_user_id,
                    'attempting_user_id' => $user?->id,
                    'existing_ip' => $device->last_ip_address,
                    'attempting_ip' => $request->ip(),
                ]);

                return [
                    'is_registered' => false,
                    'status' => 'session_conflict',
                    'error_code' => 'POS_DEVICE_SESSION_CONFLICT',
                    'message' => "Perangkat {$device->name} sedang digunakan oleh sesi kasir lain. Pastikan perangkat tidak diduplikasi atau logout kasir sebelumnya.",
                    'device' => $device,
                    'enforcement_enabled' => $enforcementEnabled,
                ];
            }
        }

        return [
            'is_registered' => true,
            'status' => PosDeviceStatus::Active->value,
            'error_code' => null,
            'message' => null,
            'device' => $device,
            'enforcement_enabled' => $enforcementEnabled,
        ];
    }

    /**
     * Format ringkasan perangkat saat ini untuk payload /auth/login, /auth/me, /auth/session-check, dan /sales/pos/options.
     *
     * @return array<string, mixed>
     */
    public function serializeResolution(array $resolution): array
    {
        /** @var PosDevice|null $device */
        $device = $resolution['device'] ?? null;

        return [
            'is_registered' => (bool) ($resolution['is_registered'] ?? false),
            'status' => (string) ($resolution['status'] ?? 'unregistered'),
            'error_code' => $resolution['error_code'] ?? null,
            'message' => $resolution['message'] ?? null,
            'enforcement_enabled' => (bool) ($resolution['enforcement_enabled'] ?? true),
            'id' => $device ? (int) $device->id : null,
            'code' => $device ? (string) $device->code : null,
            'name' => $device ? (string) $device->name : null,
            'branch_id' => $device ? (int) $device->branch_id : null,
            'branch_name' => $device?->branch ? (string) $device->branch->name : null,
        ];
    }

    /**
     * Perbarui lease sesi aktif & last_seen_at pada perangkat (di-throttle agar hemat DB write).
     */
    public function touchDeviceActivity(PosDevice $device, Request $request, ?User $user = null): void
    {
        $currentSid = $request->hasSession() ? $request->session()->getId() : null;
        $userId = $user?->id;

        $sessionChanged = $currentSid !== null && $currentSid !== '' && $device->active_session_id !== $currentSid;
        $userChanged = $userId !== null && (int) $device->active_user_id !== (int) $userId;
        $staleTouch = $device->last_seen_at === null
            || $device->last_seen_at->diffInSeconds(now()) >= self::TOUCH_THROTTLE_SECONDS;

        if (! $sessionChanged && ! $userChanged && ! $staleTouch) {
            return;
        }

        $updates = [
            'last_seen_at' => now(),
            'last_ip_address' => $request->ip(),
            'last_user_agent' => Str::limit((string) $request->userAgent(), 512, ''),
        ];

        if ($userId !== null) {
            $updates['active_user_id'] = (int) $userId;
        }

        if ($currentSid !== null && $currentSid !== '') {
            $updates['active_session_id'] = $currentSid;
            $updates['active_session_touched_at'] = now();
        }

        DB::table('pos_devices')
            ->where('id', $device->id)
            ->where('merchant_id', $device->merchant_id)
            ->update($updates);
    }

    public function logEvent(
        PosDevice $device,
        ?int $userId,
        string $eventType,
        ?Request $request = null,
        array $metadata = [],
    ): void {
        if (! SchemaCache::hasTable('pos_device_events')) {
            return;
        }

        $event = new PosDeviceEvent([
            'pos_device_id' => $device->id,
            'user_id' => $userId,
            'event_type' => $eventType,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? Str::limit((string) $request->userAgent(), 512, '') : null,
            'metadata' => empty($metadata) ? null : $metadata,
        ]);
        $event->merchant_id = (int) $device->merchant_id;
        $event->save();
    }

    private function hasConcurrentCloneConflict(PosDevice $device, Request $request, ?User $user): bool
    {
        if (! $user instanceof User || ! $request->hasSession()) {
            return false;
        }

        $currentSid = $request->session()->getId();
        $boundSid = is_string($device->active_session_id) ? $device->active_session_id : null;
        $boundUserId = $device->active_user_id ? (int) $device->active_user_id : null;

        if ($boundSid === null || $boundSid === '' || $currentSid === '' || hash_equals($boundSid, $currentSid)) {
            return false;
        }

        if ($boundUserId === null || $boundUserId === (int) $user->id) {
            return false;
        }

        if (
            $device->active_session_touched_at === null
            || $device->active_session_touched_at->lt(now()->subMinutes(self::LEASE_CONFLICT_WINDOW_MINUTES))
        ) {
            return false;
        }

        if (! SchemaCache::hasColumn('users', 'active_session_id')) {
            return true;
        }

        // Pastikan sesi user sebelumnya memang masih berstatus aktif di tabel users
        $otherUserActiveSid = DB::table('users')
            ->where('id', $boundUserId)
            ->where('merchant_id', $device->merchant_id)
            ->value('active_session_id');

        if (! SingleSessionService::hasLiveSession(is_string($otherUserActiveSid) ? $otherUserActiveSid : null)) {
            return false;
        }

        return hash_equals((string) $otherUserActiveSid, $boundSid);
    }
}
