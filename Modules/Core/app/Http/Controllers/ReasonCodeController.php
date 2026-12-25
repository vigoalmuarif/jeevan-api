<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Enums\ReasonCategory;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Http\Requests\StoreReasonCodeRequest;
use Modules\Core\Http\Requests\UpdateReasonCodeRequest;
use Modules\Core\Services\ReasonCodeService;
use Modules\Core\Transformers\ReasonCodeResource;

class ReasonCodeController extends BaseController
{
    public function __construct(
        private readonly ReasonCodeService $reasonCodeService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->reasonCodeService->list($request->all());

        return response()->json([
            'success' => true,
            'data' => ReasonCodeResource::collection($paginator->items())->resolve($request),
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
        $category = $request->query('category');
        $categoryFilter = is_string($category) && in_array($category, ReasonCategory::values(), true)
            ? $category
            : null;
        $items = $this->reasonCodeService->options($categoryFilter);

        return $this->success(ReasonCodeResource::collection($items)->resolve($request));
    }

    public function show(Request $request, int $reasonCode): JsonResponse
    {
        $model = $this->reasonCodeService->findOrFail($reasonCode);

        return $this->success(ReasonCodeResource::make($model)->resolve($request));
    }

    public function store(StoreReasonCodeRequest $request): JsonResponse
    {
        $model = $this->reasonCodeService->create($request->validated());

        return $this->created(
            ReasonCodeResource::make($model)->resolve($request),
            'Master alasan operasional berhasil dibuat.'
        );
    }

    public function update(UpdateReasonCodeRequest $request, int $reasonCode): JsonResponse
    {
        $model = $this->reasonCodeService->update($reasonCode, $request->validated());

        return $this->success(
            ReasonCodeResource::make($model)->resolve($request),
            'Master alasan operasional berhasil diperbarui.'
        );
    }

    public function seedDefaults(Request $request): JsonResponse
    {
        $merchant = MerchantContext::getOrFail();
        $items = $this->reasonCodeService->seedDefaultsForMerchant((int) $merchant->id);

        return $this->success(
            ReasonCodeResource::collection($items)->resolve($request),
            'Preset alasan operasional default berhasil dimuat.'
        );
    }

    public function destroy(int $reasonCode): JsonResponse
    {
        $this->reasonCodeService->delete($reasonCode);

        return $this->noContent();
    }
}
