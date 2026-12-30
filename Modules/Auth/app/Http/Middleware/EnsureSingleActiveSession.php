<?php

declare(strict_types=1);

namespace Modules\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\User\Models\User;
use Modules\User\Services\SingleSessionService;
use Symfony\Component\HttpFoundation\Response;

class EnsureSingleActiveSession
{
    public function __construct(
        private readonly SingleSessionService $singleSessionService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user('merchant');

        if (! $user instanceof User || ! $request->hasSession()) {
            return $next($request);
        }

        $currentSessionId = $request->session()->getId();

        // Tolak segera jika akun dinonaktifkan saat sesi masih terbuka
        if (! $user->isActive()) {
            $this->terminateCurrentSession($request);

            return response()->json([
                'success' => false,
                'message' => $this->singleSessionService->messageForReason(SingleSessionService::REASON_ACCOUNT_DISABLED),
                'error' => [
                    'code' => SingleSessionService::REASON_ACCOUNT_DISABLED,
                    'message' => $this->singleSessionService->messageForReason(SingleSessionService::REASON_ACCOUNT_DISABLED),
                ],
            ], 401);
        }

        if ($currentSessionId !== '' && ! $this->singleSessionService->isSessionValid($user, $currentSessionId)) {
            $reason = $this->singleSessionService->pullRevokedReason($currentSessionId);
            $message = $this->singleSessionService->messageForReason($reason);

            $this->terminateCurrentSession($request);

            return response()->json([
                'success' => false,
                'message' => $message,
                'error' => [
                    'code' => $reason,
                    'message' => $message,
                ],
            ], 401);
        }

        return $next($request);
    }

    /**
     * Logout guard merchant dan invalidasi sesi saat ini TANPA menghapus cookie perangkat POS (jeevan_pos_device).
     */
    private function terminateCurrentSession(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget('branch_id');
        }

        Auth::guard('merchant')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
