<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Sales\Http\Requests\StorePromotionRequest;
use Modules\Sales\Http\Requests\UpdatePromotionRequest;
use Modules\Sales\Services\PromotionService;
use Modules\Sales\Transformers\PromotionResource;

class PromotionController extends Controller
{
    public function __construct(
        private readonly PromotionService $promotionService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->promotionService->list($request->all());

        return response()->json([
            'data' => PromotionResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function options(): JsonResponse
    {
        return response()->json([
            'data' => $this->promotionService->options(),
        ]);
    }

    public function searchTargets(Request $request): JsonResponse
    {
        $type = (string) $request->input('type', 'product');
        $search = (string) $request->input('search', '');
        $limit = (int) $request->input('limit', 20);

        return response()->json([
            'data' => $this->promotionService->searchTargets($type, $search, $limit),
        ]);
    }

    public function show(int $promotion): JsonResponse
    {
        $model = $this->promotionService->show($promotion);

        return response()->json([
            'data' => new PromotionResource($model),
        ]);
    }

    public function store(StorePromotionRequest $request): JsonResponse
    {
        $model = $this->promotionService->create($request->validated());

        return response()->json([
            'message' => 'Promo otomatis berhasil dibuat.',
            'data' => new PromotionResource($model),
        ], 201);
    }

    public function update(UpdatePromotionRequest $request, int $promotion): JsonResponse
    {
        $model = $this->promotionService->update($promotion, $request->validated());

        return response()->json([
            'message' => 'Promo otomatis berhasil diperbarui.',
            'data' => new PromotionResource($model),
        ]);
    }

    public function destroy(int $promotion): JsonResponse
    {
        $this->promotionService->destroy($promotion);

        return response()->json([
            'message' => 'Promo otomatis berhasil dihapus.',
        ]);
    }
}
