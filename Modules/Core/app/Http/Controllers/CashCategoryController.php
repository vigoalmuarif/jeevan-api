<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Http\Requests\StoreCashCategoryRequest;
use Modules\Core\Http\Requests\UpdateCashCategoryRequest;
use Modules\Core\Services\CashCategoryService;
use Modules\Core\Transformers\CashCategoryResource;

class CashCategoryController extends BaseController
{
    public function __construct(
        private readonly CashCategoryService $categoryService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->categoryService->list($request->all());

        return response()->json([
            'success' => true,
            'data' => CashCategoryResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'summary' => $this->categoryService->summary(),
        ]);
    }

    public function options(Request $request): JsonResponse
    {
        $direction = $request->filled('direction') ? (string) $request->query('direction') : null;
        $categories = $this->categoryService->options($direction);

        return $this->success(CashCategoryResource::collection($categories)->resolve($request));
    }

    public function store(StoreCashCategoryRequest $request): JsonResponse
    {
        $model = $this->categoryService->create($request->validated());

        return $this->created(
            CashCategoryResource::make($model)->resolve($request),
            'Kategori kas/biaya berhasil dibuat.'
        );
    }

    public function update(UpdateCashCategoryRequest $request, int $category): JsonResponse
    {
        $model = $this->categoryService->update($category, $request->validated());

        return $this->success(
            CashCategoryResource::make($model)->resolve($request),
            'Kategori kas/biaya berhasil diperbarui.'
        );
    }

    public function seedDefaults(Request $request): JsonResponse
    {
        $merchant = MerchantContext::getOrFail();
        $categories = $this->categoryService->seedDefaultsForMerchant((int) $merchant->id);

        return $this->success(
            CashCategoryResource::collection($categories)->resolve($request),
            'Preset kategori kas & biaya bawaan berhasil dimuat.'
        );
    }

    public function destroy(int $category): JsonResponse
    {
        $this->categoryService->delete($category);

        return $this->noContent();
    }
}
