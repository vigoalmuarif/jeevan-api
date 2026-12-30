<?php

declare(strict_types=1);

namespace Modules\User\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\User\Models\User;

class SingleSessionService
{
    public const REASON_REPLACED = 'SESSION_REPLACED';

    public const REASON_FORCE_LOGGED_OUT = 'SESSION_FORCE_LOGGED_OUT';

    public const REASON_ACCOUNT_DISABLED = 'ACCOUNT_DISABLED';

    public const REVOKED_PREFIX = 'revoked:';

    private const CACHE_PREFIX = 'auth:session_revoked:';

    private const CACHE_TTL_MINUTES = 30;

    /**
     * Catat sesi aktif baru untuk user merchant saat login berhasil (Mode A: Last Login Wins).
     * Sesi lama pada perangkat lain otomatis ditandai tidak valid sehingga langsung logout pada request berikutnya.
     */
    public function registerLoginSession(User $user, Request $request, ?int $posDeviceId = null): void
    {
        if (! $request->hasSession() || ! Schema::hasColumn('users', 'active_session_id')) {
            return;
        }

        $newSessionId = $request->session()->getId();
        if ($newSessionId === '') {
            return;
        }

        $previousSessionId = is_string($user->active_session_id) ? $user->active_session_id : null;

        if (
            $previousSessionId !== null
            && $previousSessionId !== ''
            && ! str_starts_with($previousSessionId, self::REVOKED_PREFIX)
            && ! hash_equals($previousSessionId, $newSessionId)
        ) {
            $this->markRevokedReason($previousSessionId, self::REASON_REPLACED);
            $this->releaseDeviceLeaseForSession($previousSessionId);
        }

        $user->active_session_id = $newSessionId;

        if (Schema::hasColumn('users', 'active_session_device_id')) {
            $user->active_session_device_id = $posDeviceId;
        }
        if (Schema::hasColumn('users', 'active_session_started_at')) {
            $user->active_session_started_at = now();
        }
        if (Schema::hasColumn('users', 'active_session_ip')) {
            $user->active_session_ip = $request->ip();
        }
        if (Schema::hasColumn('users', 'active_session_user_agent')) {
            $user->active_session_user_agent = Str::limit((string) $request->userAgent(), 512, '');
        }

        $user->save();
    }

    /**
     * Bersihkan pointer sesi aktif saat user logout secara normal.
     * Hanya membersihkan bila session ID cocok agar tidak mengganggu sesi baru dari perangkat lain.
     */
    public function clearLoginSession(User $user, ?string $currentSessionId = null): void
    {
        if (! Schema::hasColumn('users', 'active_session_id')) {
            return;
        }

        $activeId = is_string($user->active_session_id) ? $user->active_session_id : null;
        if ($currentSessionId !== null && $activeId !== null && ! hash_equals($activeId, $currentSessionId)) {
            return;
        }

        if ($currentSessionId !== null) {
            $this->releaseDeviceLeaseForSession($currentSessionId);
        }

        $user->active_session_id = null;
        if (Schema::hasColumn('users', 'active_session_device_id')) {
            $user->active_session_device_id = null;
        }
        if (Schema::hasColumn('users', 'active_session_started_at')) {
            $user->active_session_started_at = null;
        }
        if (Schema::hasColumn('users', 'active_session_ip')) {
            $user->active_session_ip = null;
        }
        if (Schema::hasColumn('users', 'active_session_user_agent')) {
            $user->active_session_user_agent = null;
        }

        $user->save();
    }

    /**
     * Paksa logout sesi aktif user tertentu (oleh Owner/Admin, saat nonaktifkan user, atau reset password).
     */
    public function forceLogoutUser(User $user, string $reason = self::REASON_FORCE_LOGGED_OUT): void
    {
        if (! Schema::hasColumn('users', 'active_session_id')) {
            return;
        }

        $previousSessionId = is_string($user->active_session_id) ? $user->active_session_id : null;

        if ($previousSessionId !== null && $previousSessionId !== '' && ! str_starts_with($previousSessionId, self::REVOKED_PREFIX)) {
            $this->markRevokedReason($previousSessionId, $reason);
            $this->releaseDeviceLeaseForSession($previousSessionId);
        }

        // Gunakan sentinel unik agar sesi browser aktif apa pun langsung gagal validasi
        // di seluruh driver session (database, redis, file, maupun array di test).
        $user->active_session_id = self::REVOKED_PREFIX.Str::random(24);
        if (Schema::hasColumn('users', 'active_session_device_id')) {
            $user->active_session_device_id = null;
        }
        if (Schema::hasColumn('users', 'active_session_started_at')) {
            $user->active_session_started_at = null;
        }
        $user->save();
    }

    /**
     * Periksa apakah session ID saat ini masih merupakan satu-satunya sesi aktif yang sah untuk user.
     */
    public function isSessionValid(User $user, string $currentSessionId): bool
    {
        if (! Schema::hasColumn('users', 'active_session_id')) {
            return true;
        }

        $activeSessionId = $user->active_session_id;
        if ($activeSessionId === null || $activeSessionId === '') {
            return true;
        }

        if (str_starts_with($activeSessionId, self::REVOKED_PREFIX)) {
            return false;
        }

        return hash_equals($activeSessionId, $currentSessionId);
    }

    /**
     * Ambil & hapus alasan pencabutan sesi untuk session ID tertentu.
     */
    public function pullRevokedReason(string $sessionId): string
    {
        $cached = Cache::pull(self::CACHE_PREFIX.$sessionId);

        if (is_array($cached) && ! empty($cached['reason'])) {
            return (string) $cached['reason'];
        }

        return self::REASON_REPLACED;
    }

    public function messageForReason(string $reason): string
    {
        return match ($reason) {
            self::REASON_FORCE_LOGGED_OUT => 'Sesi Anda telah diakhiri oleh administrator. Silakan login kembali.',
            self::REASON_ACCOUNT_DISABLED => 'Akun Anda telah dinonaktifkan. Hubungi administrator toko.',
            default => 'Sesi Anda telah berakhir karena akun ini masuk di perangkat lain.',
        };
    }

    public static function hasLiveSession(?string $activeSessionId): bool
    {
        return is_string($activeSessionId)
            && $activeSessionId !== ''
            && ! str_starts_with($activeSessionId, self::REVOKED_PREFIX);
    }

    private function markRevokedReason(string $sessionId, string $reason): void
    {
        Cache::put(
            self::CACHE_PREFIX.$sessionId,
            [
                'reason' => $reason,
                'at' => now()->toIso8601String(),
            ],
            now()->addMinutes(self::CACHE_TTL_MINUTES)
        );
    }

    private function releaseDeviceLeaseForSession(string $sessionId): void
    {
        if (! Schema::hasTable('pos_devices') || ! Schema::hasColumn('pos_devices', 'active_session_id')) {
            return;
        }

        DB::table('pos_devices')
            ->where('active_session_id', $sessionId)
            ->update([
                'active_session_id' => null,
                'active_session_touched_at' => null,
            ]);
    }
}
