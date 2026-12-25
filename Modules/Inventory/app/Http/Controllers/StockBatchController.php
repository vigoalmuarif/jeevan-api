<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Abstracts\BaseController;
use Modules\Inventory\Http\Requests\StockBatchIndexRequest;
use Modules\Inventory\Http\Requests\WriteOffStockBatchRequest;
use Modules\Inventory\Services\StockBatchService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockBatchController extends BaseController
{
    public function __construct(
        private readonly StockBatchService $batches,
    ) {}

    public function options(): JsonResponse
    {
        return $this->success($this->batches->getOptions());
    }

    public function index(StockBatchIndexRequest $request): JsonResponse
    {
        return $this->success($this->batches->monitoring($request->validated()));
    }

    public function show(int $stockBatch): JsonResponse
    {
        return $this->success($this->batches->getDetail($stockBatch));
    }

    public function writeOff(WriteOffStockBatchRequest $request, int $stockBatch): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->batches->writeOffBatch(
            batchId: $stockBatch,
            quantity: (float) $validated['quantity'],
            note: (string) $validated['note'],
            referenceNo: $validated['reference_no'] ?? null,
        );

        return $this->created($result, 'Pemusnahan batch berhasil diproses.');
    }

    public function export(StockBatchIndexRequest $request): StreamedResponse
    {
        return $this->batches->streamExportCsv($request->validated());
    }
}
