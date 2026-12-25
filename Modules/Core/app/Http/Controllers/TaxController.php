<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Http\Requests\StoreTaxRequest;
use Modules\Core\Http\Requests\UpdateTaxRequest;
use Modules\Core\Services\TaxService;
use Modules\Core\Transformers\TaxResource;

class TaxController extends BaseController
{
    public function __construct(
        private readonly TaxService $taxService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->taxService->list($request->all());

        return response()->json([
            'success' => true,
            'data' => TaxResource::collection($paginator->items())->resolve($request),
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
        $taxes = $this->taxService->options($scopeFilter);

        return $this->success(TaxResource::collection($taxes)->resolve($request));
    }

    public function show(Request $request, int $tax): JsonResponse
    {
        $model = $this->taxService->findOrFail($tax);

        return $this->success(TaxResource::make($model)->resolve($request));
    }

    public function store(StoreTaxRequest $request): JsonResponse
    {
        $model = $this->taxService->create($request->validated());

        return $this->created(
            TaxResource::make($model)->resolve($request),
            'Master pajak berhasil dibuat.'
        );
    }

    public function update(UpdateTaxRequest $request, int $tax): JsonResponse
    {
        $model = $this->taxService->update($tax, $request->validated());

        return $this->success(
            TaxResource::make($model)->resolve($request),
            'Master pajak berhasil diperbarui.'
        );
    }

    public function setDefault(Request $request, int $tax): JsonResponse
    {
        $validated = $request->validate([
            'target' => ['required', 'in:sales,purchase'],
        ]);

        $model = $this->taxService->setDefault($tax, (string) $validated['target']);

        return $this->success(
            TaxResource::make($model)->resolve($request),
            'Pajak default berhasil diperbarui.'
        );
    }

    public function seedDefaults(Request $request): JsonResponse
    {
        $merchant = MerchantContext::getOrFail();
        $taxes = $this->taxService->seedDefaultsForMerchant(
            (int) $merchant->id,
            $merchant->industry_package_code,
        );

        return $this->success(
            TaxResource::collection($taxes)->resolve($request),
            'Preset pajak default berhasil dimuat.'
        );
    }

    public function destroy(int $tax): JsonResponse
    {
        $this->taxService->delete($tax);

        return $this->noContent();
    }
}
