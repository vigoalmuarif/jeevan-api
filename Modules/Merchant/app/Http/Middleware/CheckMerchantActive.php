<?php

namespace Modules\Merchant\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Traits\ApiResponse;
use Symfony\Component\HttpFoundation\Response;

class CheckMerchantActive
{
    use ApiResponse;

    public function handle(Request $request, Closure $next): Response
    {
        $merchant = MerchantContext::get();

        if (! $merchant) {
            return $this->error('Merchant context tidak ditemukan.', 403, null, 'MERCHANT_CONTEXT_REQUIRED');
        }

        if (in_array($merchant->status, ['inactive', 'suspended'], true)) {
            $message = match ($merchant->status) {
                'inactive' => 'Oopps... Toko kamu sudah tidak aktif',
                'suspended' => 'Waduh.... Toko kamu telah disuspend.',
                default => 'Merchant tidak aktif.',
            };

            return $this->error($message, 403, ['status' => $merchant->status], 'MERCHANT_INACTIVE');
        }

        // Enforce Read-Only Mode when subscription is past grace period or cancelled
        if (! $request->isMethodSafe() && ! $this->isAllowedDuringReadOnly($request)) {
            $subscription = $merchant->activeSubscription;
            if ($subscription && $subscription->isReadOnly()) {
                return $this->error(
                    'Langganan Anda telah berakhir dan akun berada dalam Mode Hanya-Baca. Silakan ajukan perpanjangan di Pengaturan > Langganan & Paket.',
                    403,
                    [
                        'access_mode' => 'read_only',
                        'status' => $subscription->status,
                        'grace_period_ends_at' => $subscription->gracePeriodEndsAt()?->toIso8601String(),
                    ],
                    'SUBSCRIPTION_READ_ONLY'
                );
            }
        }

        return $next($request);
    }

    private function isAllowedDuringReadOnly(Request $request): bool
    {
        return $request->is('api/subscription')
            || $request->is('api/subscription/*')
            || $request->is('api/auth/logout')
            || $request->is('api/v1/auth/logout');
    }
}
