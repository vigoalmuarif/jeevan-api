<?php

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Core\Abstracts\BaseController;
use Modules\Inventory\Http\Requests\QuickRestockRequest;
use Modules\Inventory\Http\Requests\UpsertWarehouseStockThresholdRequest;
use Modules\Inventory\Http\Requests\WarehouseStockIndexRequest;
use Modules\Inventory\Services\WarehouseStockService;
use Modules\Inventory\Transformers\WarehouseStockListResource;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WarehouseStockController extends BaseController
{
    public function __construct(protected WarehouseStockService $warehouseStockService) {}

    public function index(WarehouseStockIndexRequest $request): AnonymousResourceCollection
    {
        return WarehouseStockListResource::collection(
            $this->warehouseStockService->getPaginated($request)
        );
    }

    public function options(): JsonResponse
    {
        return $this->success($this->warehouseStockService->getFilterOptions());
    }

    public function summary(WarehouseStockIndexRequest $request): JsonResponse
    {
        return $this->success($this->warehouseStockService->getSummary($request));
    }

    public function consolidated(WarehouseStockIndexRequest $request): JsonResponse
    {
        return response()->json($this->warehouseStockService->getConsolidated($request));
    }

    public function quickRestock(QuickRestockRequest $request): JsonResponse
    {
        $result = $this->warehouseStockService->quickRestock($request->validated());

        return $this->created($result, 'Isi ulang cepat dalam cabang berhasil diproses.');
    }

    public function show(int $warehouseStock): JsonResponse
    {
        return $this->success($this->warehouseStockService->getDetail($warehouseStock));
    }

    public function export(WarehouseStockIndexRequest $request): StreamedResponse
    {
        return $this->warehouseStockService->streamExportCsv($request);
    }

    public function upsertThreshold(UpsertWarehouseStockThresholdRequest $request): JsonResponse
    {
        $threshold = $this->warehouseStockService->upsertThreshold($request->validated());

        return $this->success([
            'id' => (int) $threshold->id,
            'warehouse_id' => (int) $threshold->warehouse_id,
            'product_variant_id' => (int) $threshold->product_variant_id,
            'min_quantity' => (float) $threshold->min_quantity,
            'max_quantity' => (float) $threshold->max_quantity,
            'is_active' => (bool) $threshold->is_active,
        ], 'Batas stok berhasil disimpan.');
    }

    public function destroyThreshold(int $threshold): JsonResponse
    {
        $this->warehouseStockService->deleteThreshold($threshold);

        return $this->success(null, 'Batas stok berhasil dihapus.');
    }
}
