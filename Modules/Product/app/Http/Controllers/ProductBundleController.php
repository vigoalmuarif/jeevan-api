<?php

declare(strict_types=1);

namespace Modules\Product\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Product\Http\Requests\StoreProductBundleRequest;
use Modules\Product\Http\Requests\UpdateProductBundleRequest;
use Modules\Product\Services\ProductBundleService;
use Modules\Product\Transformers\ProductBundleResource;

class ProductBundleController extends Controller
{
    public function __construct(
        private readonly ProductBundleService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->service->list($request->all());

        return response()->json([
            'data' => ProductBundleResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function componentSearch(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->searchComponents($request->only(['search', 'limit'])),
        ]);
    }

    public function show(int $bundle): JsonResponse
    {
        return response()->json([
            'data' => new ProductBundleResource($this->service->show($bundle)),
        ]);
    }

    public function store(StoreProductBundleRequest $request): JsonResponse
    {
        $bundle = $this->service->create($request->validated());

        return response()->json([
            'data' => new ProductBundleResource($bundle),
            'message' => 'Paket produk berhasil dibuat.',
        ], 201);
    }

    public function update(UpdateProductBundleRequest $request, int $bundle): JsonResponse
    {
        $updated = $this->service->update($bundle, $request->validated());

        return response()->json([
            'data' => new ProductBundleResource($updated),
            'message' => 'Paket produk berhasil diperbarui.',
        ]);
    }

    public function destroy(int $bundle): JsonResponse
    {
        $this->service->delete($bundle);

        return response()->json([
            'message' => 'Paket produk berhasil dihapus.',
        ]);
    }
}
