<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Http\Requests\StorePaymentMethodRequest;
use Modules\Core\Http\Requests\UpdatePaymentMethodRequest;
use Modules\Core\Services\PaymentMethodService;
use Modules\Core\Transformers\PaymentMethodResource;

class PaymentMethodController extends BaseController
{
    public function __construct(
        private readonly PaymentMethodService $paymentMethodService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->paymentMethodService->list($request->all());

        return response()->json([
            'success' => true,
            'data' => PaymentMethodResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function options(Request $request): JsonResponse
    {
        $scope = $request->query('scope');
        $scopeFilter = in_array($scope, ['sales', 'purchase'], true) ? (string) $scope : null;
        $methods = $this->paymentMethodService->options($scopeFilter);

        return $this->success(PaymentMethodResource::collection($methods)->resolve($request));
    }

    public function show(Request $request, int $paymentMethod): JsonResponse
    {
        $model = $this->paymentMethodService->findOrFail($paymentMethod);

        return $this->success(PaymentMethodResource::make($model)->resolve($request));
    }

    public function store(StorePaymentMethodRequest $request): JsonResponse
    {
        $model = $this->paymentMethodService->create($request->validated());

        return $this->created(
            PaymentMethodResource::make($model)->resolve($request),
            'Metode pembayaran berhasil dibuat.'
        );
    }

    public function update(UpdatePaymentMethodRequest $request, int $paymentMethod): JsonResponse
    {
        $model = $this->paymentMethodService->update($paymentMethod, $request->validated());

        return $this->success(
            PaymentMethodResource::make($model)->resolve($request),
            'Metode pembayaran berhasil diperbarui.'
        );
    }

    public function setDefault(Request $request, int $paymentMethod): JsonResponse
    {
        $validated = $request->validate([
            'target' => ['required', 'in:sales,purchase'],
        ]);

        $model = $this->paymentMethodService->setDefault($paymentMethod, (string) $validated['target']);

        return $this->success(
            PaymentMethodResource::make($model)->resolve($request),
            'Metode pembayaran default berhasil diperbarui.'
        );
    }

    public function seedDefaults(Request $request): JsonResponse
    {
        $merchant = MerchantContext::getOrFail();
        $methods = $this->paymentMethodService->seedDefaultsForMerchant((int) $merchant->id);

        return $this->success(
            PaymentMethodResource::collection($methods)->resolve($request),
            'Preset metode pembayaran default berhasil dimuat.'
        );
    }

    public function destroy(int $paymentMethod): JsonResponse
    {
        $this->paymentMethodService->delete($paymentMethod);

        return $this->noContent();
    }
}
