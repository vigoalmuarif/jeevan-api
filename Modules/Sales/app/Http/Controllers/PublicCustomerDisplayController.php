<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Sales\Services\PosCustomerDisplayService;

class PublicCustomerDisplayController extends Controller
{
    public function __construct(
        private readonly PosCustomerDisplayService $displayService,
    ) {}

    public function pair(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pairing_code' => ['required', 'string', 'min:6', 'max:20'],
        ]);

        $result = $this->displayService->pairPublicDisplay($validated['pairing_code'], $request);

        return response()
            ->json([
                'data' => $result['session'],
                'message' => 'Layar customer berhasil terhubung ke kasir.',
            ])
            ->withCookie($this->displayService->makeDisplayCookie($result['raw_token']));
    }

    public function session(Request $request): JsonResponse
    {
        $display = $this->displayService->resolvePublicDisplay($request);
        $response = response()->json([
            'data' => $this->displayService->publicSessionData($display),
        ]);

        if (! $display && $request->hasCookie($this->displayService->cookieName())) {
            $response->withCookie($this->displayService->makeForgetCookie());
        }

        return $response;
    }

    public function broadcastAuth(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel_name' => ['required', 'string', 'max:160'],
            'socket_id' => ['required', 'string', 'max:120'],
        ]);

        $auth = $this->displayService->authorizeBroadcastChannel(
            $request,
            $validated['channel_name'],
            $validated['socket_id'],
        );

        if (! $auth) {
            return response()->json([
                'success' => false,
                'message' => 'Otorisasi kanal layar customer ditolak.',
                'error' => [
                    'code' => 'CFD_BROADCAST_UNAUTHORIZED',
                    'message' => 'Otorisasi kanal layar customer ditolak.',
                ],
            ], 403);
        }

        return response()->json($auth);
    }
}
