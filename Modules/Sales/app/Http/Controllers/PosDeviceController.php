<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Helpers\MerchantContext;
use Modules\Sales\Http\Requests\ActivatePosDeviceRequest;
use Modules\Sales\Http\Requests\PosDeviceActionReasonRequest;
use Modules\Sales\Http\Requests\StorePosDeviceRequest;
use Modules\Sales\Http\Requests\UpdatePosDeviceRequest;
use Modules\Sales\Services\PosDeviceResolver;
use Modules\Sales\Services\PosDeviceService;
use Modules\Sales\Transformers\PosDeviceResource;
use Modules\User\Models\User;

class PosDeviceController extends BaseController
{
    public function __construct(
        private readonly PosDeviceService $deviceService,
        private readonly PosDeviceResolver $deviceResolver,
    ) {}

    public function current(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('merchant');
        $merchant = MerchantContext::getOrFail();

        $resolution = $this->deviceResolver->resolveForRequest(
            request: $request,
            merchant: $merchant,
            user: $user,
            strictSecurityChecks: true,
        );

        return $this->success([
            'current_device' => $this->deviceResolver->serializeResolution($resolution),
            'quota' => $this->deviceService->quotaSummary($merchant),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->deviceService->list(
            $request->only(['search', 'branch_id', 'status', 'exclude_revoked', 'per_page', 'sort', 'filter'])
        );

        $merchant = MerchantContext::getOrFail();
        $resolution = $this->deviceResolver->resolveForRequest(
            request: $request,
            merchant: $merchant,
            user: $request->user('merchant'),
            strictSecurityChecks: false,
        );

        return response()->json([
            'success' => true,
            'data' => PosDeviceResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'quota' => $this->deviceService->quotaSummary($merchant),
                'current_device' => $this->deviceResolver->serializeResolution($resolution),
            ],
        ]);
    }

    public function show(Request $request, int $device): JsonResponse
    {
        $model = $this->deviceService->findOrFail($device);

        return $this->success(
            PosDeviceResource::make($model)->resolve($request)
        );
    }

    public function store(StorePosDeviceRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('merchant');
        $result = $this->deviceService->create($request->validated(), $actor, $request);

        return $this->created([
            'device' => PosDeviceResource::make($result['device'])->resolve($request),
            'pairing_code' => $result['pairing_code'],
            'pairing_code_expires_at' => $result['pairing_code_expires_at'],
        ], 'Slot perangkat kasir berhasil dibuat. Gunakan kode aktivasi pada perangkat fisik dalam 15 menit.');
    }

    public function update(UpdatePosDeviceRequest $request, int $device): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('merchant');
        $model = $this->deviceService->update($device, $request->validated(), $actor, $request);

        return $this->success(
            PosDeviceResource::make($model)->resolve($request),
            'Data perangkat kasir berhasil diperbarui.'
        );
    }

    public function activate(ActivatePosDeviceRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('merchant');
        $result = $this->deviceService->activateCurrentBrowser(
            pairingCode: (string) $request->validated('pairing_code'),
            request: $request,
            actor: $actor,
        );

        $cookie = $this->deviceResolver->makeDeviceCookie($result['raw_token']);
        $device = $result['device'];

        return $this->success([
            'device' => PosDeviceResource::make($device)->resolve($request),
            'current_device' => $this->deviceResolver->serializeResolution([
                'is_registered' => true,
                'status' => $device->status->value,
                'error_code' => null,
                'message' => null,
                'device' => $device,
                'enforcement_enabled' => (bool) config('sales.pos_device.enforce', true),
            ]),
        ], "Perangkat berhasil diaktifkan sebagai {$device->name} ({$device->code}).")->withCookie($cookie);
    }

    public function quickRegister(StorePosDeviceRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('merchant');
        $result = $this->deviceService->quickRegisterCurrentBrowser(
            data: $request->validated(),
            request: $request,
            actor: $actor,
        );

        $cookie = $this->deviceResolver->makeDeviceCookie($result['raw_token']);
        $device = $result['device'];

        return $this->created([
            'device' => PosDeviceResource::make($device)->resolve($request),
            'current_device' => $this->deviceResolver->serializeResolution([
                'is_registered' => true,
                'status' => $device->status->value,
                'error_code' => null,
                'message' => null,
                'device' => $device,
                'enforcement_enabled' => (bool) config('sales.pos_device.enforce', true),
            ]),
        ], "Perangkat ini berhasil didaftarkan dan diaktifkan sebagai {$device->name} ({$device->code}).")->withCookie($cookie);
    }

    public function deactivateCurrent(): JsonResponse
    {
        $cookie = $this->deviceResolver->makeForgetCookie();

        return $this->success(null, 'Identitas perangkat kasir pada browser ini berhasil dilepas.')
            ->withCookie($cookie);
    }

    public function regeneratePairingCode(Request $request, int $device): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('merchant');
        $result = $this->deviceService->regeneratePairingCode($device, $actor, $request);

        return $this->success([
            'device' => PosDeviceResource::make($result['device'])->resolve($request),
            'pairing_code' => $result['pairing_code'],
            'pairing_code_expires_at' => $result['pairing_code_expires_at'],
        ], 'Kode aktivasi baru berhasil diterbitkan (berlaku 15 menit).');
    }

    public function unbind(PosDeviceActionReasonRequest $request, int $device): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('merchant');
        $result = $this->deviceService->unbind(
            deviceId: $device,
            actor: $actor,
            reason: $request->validated('reason'),
            request: $request,
        );

        return $this->success([
            'device' => PosDeviceResource::make($result['device'])->resolve($request),
            'pairing_code' => $result['pairing_code'],
            'pairing_code_expires_at' => $result['pairing_code_expires_at'],
        ], 'Perangkat fisik lama berhasil diputus. Gunakan kode aktivasi baru pada perangkat pengganti.');
    }

    public function suspend(PosDeviceActionReasonRequest $request, int $device): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('merchant');
        $model = $this->deviceService->suspend($device, $actor, $request->validated('reason'), $request);

        return $this->success(
            PosDeviceResource::make($model)->resolve($request),
            'Perangkat kasir berhasil ditangguhkan sementara.'
        );
    }

    public function resume(Request $request, int $device): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('merchant');
        $model = $this->deviceService->resume($device, $actor, $request);

        return $this->success(
            PosDeviceResource::make($model)->resolve($request),
            'Perangkat kasir berhasil diaktifkan kembali.'
        );
    }

    public function revoke(PosDeviceActionReasonRequest $request, int $device): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('merchant');
        $model = $this->deviceService->revoke($device, $actor, $request->validated('reason'), $request);

        return $this->success(
            PosDeviceResource::make($model)->resolve($request),
            'Perangkat kasir berhasil dicabut permanen dan slot kuota telah dibebaskan.'
        );
    }

    public function unbindCustomerDisplay(Request $request, int $device): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('merchant');
        $model = $this->deviceService->unbindCustomerDisplay($device, $actor);

        return $this->success(
            PosDeviceResource::make($model)->resolve($request),
            'Tablet customer pada perangkat kasir ini berhasil diputuskan.'
        );
    }
}
