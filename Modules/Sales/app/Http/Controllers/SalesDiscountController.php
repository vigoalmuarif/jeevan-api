<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Sales\Http\Requests\StoreSalesDiscountRequest;
use Modules\Sales\Http\Requests\UpdateSalesDiscountRequest;
use Modules\Sales\Services\SalesDiscountService;
use Modules\Sales\Transformers\SalesDiscountResource;

class SalesDiscountController extends Controller
{
    public function __construct(
        private readonly SalesDiscountService $discountService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->discountService->list($request->all());

        return response()->json([
            'data' => SalesDiscountResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function posOptions(Request $request): JsonResponse
    {
        $branchId = $request->filled('branch_id') ? (int) $request->input('branch_id') : null;
        $orderType = $request->filled('order_type') ? (string) $request->input('order_type') : null;

        $result = $this->discountService->activeForPos($branchId, $orderType);

        return response()->json([
            'data' => [
                'discounts' => SalesDiscountResource::collection($result['discounts']),
                'reasons' => $result['reasons'],
            ],
        ]);
    }

    public function show(int $discount): JsonResponse
    {
        $model = $this->discountService->show($discount);

        return response()->json([
            'data' => new SalesDiscountResource($model),
        ]);
    }

    public function store(StoreSalesDiscountRequest $request): JsonResponse
    {
        $model = $this->discountService->create($request->validated());

        return response()->json([
            'message' => 'Master diskon berhasil dibuat.',
            'data' => new SalesDiscountResource($model),
        ], 201);
    }

    public function update(UpdateSalesDiscountRequest $request, int $discount): JsonResponse
    {
        $model = $this->discountService->update($discount, $request->validated());

        return response()->json([
            'message' => 'Master diskon berhasil diperbarui.',
            'data' => new SalesDiscountResource($model),
        ]);
    }

    public function destroy(int $discount): JsonResponse
    {
        $this->discountService->destroy($discount);

        return response()->json([
            'message' => 'Master diskon berhasil dihapus.',
        ]);
    }
}
