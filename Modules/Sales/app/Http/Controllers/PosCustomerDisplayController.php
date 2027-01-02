<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Sales\Http\Requests\PushCustomerDisplayRequest;
use Modules\Sales\Services\PosCustomerDisplayService;
use Modules\Sales\Support\PosDeviceContext;
use Modules\User\Models\User;

class PosCustomerDisplayController extends Controller
{
    public function __construct(
        private readonly PosCustomerDisplayService $displayService,
    ) {}

    public function status(): JsonResponse
    {
        $device = PosDeviceContext::get();
        abort_unless($device, 403, 'Perangkat kasir aktif diperlukan.');

        return response()->json([
            'data' => $this->displayService->statusForPosDevice($device),
        ]);
    }

    public function generatePairingCode(Request $request): JsonResponse
    {
        $device = PosDeviceContext::get();
        abort_unless($device, 403, 'Perangkat kasir aktif diperlukan.');

        /** @var User $actor */
        $actor = $request->user('merchant');

        $result = $this->displayService->generatePairingCode($device, $actor);

        return response()->json([
            'data' => $result,
            'message' => 'Kode pairing layar customer berhasil dibuat.',
        ], 201);
    }

    public function push(PushCustomerDisplayRequest $request): JsonResponse
    {
        $device = PosDeviceContext::get();
        abort_unless($device, 403, 'Perangkat kasir aktif diperlukan.');

        /** @var array<string,mixed> $payload */
        $payload = $request->validated('payload');

        $this->displayService->pushSnapshot($device, $payload);

        return response()->json([
            'data' => ['pushed' => true],
        ]);
    }

    public function unbind(Request $request): JsonResponse
    {
        $device = PosDeviceContext::get();
        abort_unless($device, 403, 'Perangkat kasir aktif diperlukan.');

        /** @var User $actor */
        $actor = $request->user('merchant');

        $this->displayService->unbindForPosDevice($device, $actor);

        return response()->json([
            'data' => ['unbound' => true],
            'message' => 'Tablet customer berhasil diputuskan dari terminal kasir ini.',
        ]);
    }
}
