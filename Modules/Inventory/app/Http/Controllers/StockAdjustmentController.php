<?php

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Modules\Core\Abstracts\BaseController;
use Modules\Inventory\Http\Requests\ImportStockAdjustmentRequest;
use Modules\Inventory\Http\Requests\StockAdjustmentIndexRequest;
use Modules\Inventory\Http\Requests\StoreStockAdjustmentRequest;
use Modules\Inventory\Http\Requests\UpdateStockAdjustmentRequest;
use Modules\Inventory\Http\Requests\VoidStockAdjustmentRequest;
use Modules\Inventory\Services\StockAdjustmentImportService;
use Modules\Inventory\Services\StockAdjustmentService;
use Modules\Inventory\Transformers\StockAdjustmentListResource;
use Modules\Inventory\Transformers\StockAdjustmentResource;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockAdjustmentController extends BaseController
{
    public function __construct(
        protected StockAdjustmentService $stockAdjustmentService,
        protected StockAdjustmentImportService $stockAdjustmentImportService,
    ) {}

    public function importTemplate(): BinaryFileResponse
    {
        return $this->stockAdjustmentImportService->downloadTemplate();
    }

    public function importPreview(ImportStockAdjustmentRequest $request): JsonResponse
    {
        $result = $this->stockAdjustmentImportService->preview(
            file: $request->file('file'),
            options: $request->validated(),
        );

        return $this->success(
            $result,
            $result['valid'] ? 'Validasi berhasil tanpa error.' : 'Ditemukan kesalahan validasi pada file Excel.',
        );
    }

    public function importCommit(ImportStockAdjustmentRequest $request): JsonResponse
    {
        $result = $this->stockAdjustmentImportService->import(
            file: $request->file('file'),
            options: $request->validated(),
        );

        return $this->created($result, 'Import penyesuaian stok berhasil diselesaikan.');
    }

    public function index(StockAdjustmentIndexRequest $request): AnonymousResourceCollection
    {
        return StockAdjustmentListResource::collection(
            $this->stockAdjustmentService->getPaginated($request)
        );
    }

    public function summary(StockAdjustmentIndexRequest $request): JsonResponse
    {
        return $this->success($this->stockAdjustmentService->getSummary($request));
    }

    public function options(): JsonResponse
    {
        return $this->success($this->stockAdjustmentService->getFilterOptions());
    }

    public function productOptions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', Rule::in(StoreStockAdjustmentRequest::VALID_REASONS)],
            'product_variant_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return $this->success($this->stockAdjustmentService->searchProductOptions(
            (int) $validated['warehouse_id'],
            $validated['reason'],
            $validated['search'] ?? '',
            (int) ($validated['per_page'] ?? 15),
            isset($validated['product_variant_id']) ? (int) $validated['product_variant_id'] : null,
        ));
    }

    public function warehouseSnapshot(Request $request): JsonResponse
    {
        return $this->success($this->stockAdjustmentService->getWarehouseSnapshot($request));
    }

    public function export(StockAdjustmentIndexRequest $request): StreamedResponse
    {
        return $this->stockAdjustmentService->streamExportCsv($request);
    }

    public function show(int $stockAdjustment): JsonResponse
    {
        return $this->success(
            new StockAdjustmentResource($this->stockAdjustmentService->findForCurrentMerchant($stockAdjustment))
        );
    }

    public function store(StoreStockAdjustmentRequest $request): JsonResponse
    {
        return $this->created(
            new StockAdjustmentResource($this->stockAdjustmentService->create($request->validated())),
            'Draft penyesuaian stok berhasil dibuat.'
        );
    }

    public function update(UpdateStockAdjustmentRequest $request, int $stockAdjustment): JsonResponse
    {
        return $this->success(
            new StockAdjustmentResource(
                $this->stockAdjustmentService->update($stockAdjustment, $request->validated())
            ),
            'Draft penyesuaian stok berhasil diperbarui.'
        );
    }

    public function destroy(int $stockAdjustment): JsonResponse
    {
        $this->stockAdjustmentService->delete($stockAdjustment);

        return $this->noContent();
    }

    public function post(int $stockAdjustment): JsonResponse
    {
        return $this->success(
            new StockAdjustmentResource($this->stockAdjustmentService->post($stockAdjustment)),
            'Penyesuaian stok berhasil diposting.'
        );
    }

    public function void(VoidStockAdjustmentRequest $request, int $stockAdjustment): JsonResponse
    {
        return $this->success(
            new StockAdjustmentResource(
                $this->stockAdjustmentService->void($stockAdjustment, $request->validated('void_reason'))
            ),
            'Penyesuaian stok berhasil dibatalkan.'
        );
    }
}
