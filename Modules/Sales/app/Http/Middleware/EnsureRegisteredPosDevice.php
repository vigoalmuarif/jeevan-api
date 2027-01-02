<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Helpers\SchemaCache;
use Modules\Sales\Models\PosDevice;
use Modules\Sales\Services\PosDeviceResolver;
use Modules\Sales\Support\PosDeviceContext;
use Modules\User\Models\User;
use Symfony\Component\HttpFoundation\Response;

class EnsureRegisteredPosDevice
{
    public function __construct(
        private readonly PosDeviceResolver $deviceResolver,
    ) {}

    public function handle(Request $request, Closure $next, string $mode = 'strict'): Response
    {
        if (! (bool) config('sales.pos_device.enforce', true) || ! SchemaCache::hasTable('pos_devices')) {
            return $next($request);
        }

        /** @var User|null $user */
        $user = $request->user('merchant');
        $merchant = MerchantContext::get();

        $resolution = $this->deviceResolver->resolveForRequest(
            request: $request,
            merchant: $merchant,
            user: $user,
            strictSecurityChecks: true,
        );

        if (! $resolution['is_registered'] || ! ($resolution['device'] instanceof PosDevice)) {
            if ($mode === 'allow_shift_manager' && $user instanceof User) {
                $isShiftManager = (method_exists($user, 'hasRole') && $user->hasRole('owner'))
                    || (method_exists($user, 'can') && $user->can('sales.shift.manage'));

                if ($isShiftManager) {
                    return $next($request);
                }
            }

            $code = (string) ($resolution['error_code'] ?? 'POS_DEVICE_NOT_REGISTERED');
            $message = (string) ($resolution['message'] ?? 'Perangkat ini belum terdaftar sebagai terminal Kasir POS.');

            return response()->json([
                'success' => false,
                'message' => $message,
                'error' => [
                    'code' => $code,
                    'message' => $message,
                    'details' => [
                        'device_status' => $resolution['status'] ?? 'unregistered',
                        'device' => $this->deviceResolver->serializeResolution($resolution),
                    ],
                ],
            ], 403);
        }

        /** @var PosDevice $device */
        $device = $resolution['device'];

        // Cegah manipulasi cabang di request POS: terminal kasir fisik terikat pada 1 cabang
        $requestedBranchId = $request->input('branch_id') ?? $request->query('branch_id');
        if ($requestedBranchId !== null && $requestedBranchId !== '' && is_numeric($requestedBranchId)) {
            if ((int) $requestedBranchId !== (int) $device->branch_id) {
                $branchName = $device->branch?->name ?? "Cabang #{$device->branch_id}";
                $message = "Perangkat {$device->name} ({$device->code}) terdaftar untuk cabang {$branchName} dan tidak dapat digunakan untuk cabang lain.";

                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'error' => [
                        'code' => 'POS_DEVICE_BRANCH_MISMATCH',
                        'message' => $message,
                        'details' => [
                            'device_branch_id' => (int) $device->branch_id,
                            'requested_branch_id' => (int) $requestedBranchId,
                        ],
                    ],
                ], 403);
            }
        }

        PosDeviceContext::set($device);
        $this->deviceResolver->touchDeviceActivity($device, $request, $user);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        PosDeviceContext::clear();
    }
}
