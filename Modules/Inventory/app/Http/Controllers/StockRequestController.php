<?php

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Modules\Core\Abstracts\BaseController;
use Modules\Inventory\Http\Requests\ApproveStockRequestRequest;
use Modules\Inventory\Http\Requests\CancelStockRequestRequest;
use Modules\Inventory\Http\Requests\ConvertStockRequestToPurchaseRequestRequest;
use Modules\Inventory\Http\Requests\ConvertStockRequestToTransferRequest;
use Modules\Inventory\Http\Requests\RejectStockRequestRequest;
use Modules\Inventory\Http\Requests\StockRequestIndexRequest;
use Modules\Inventory\Http\Requests\StockRequestProductOptionsRequest;
use Modules\Inventory\Http\Requests\StoreStockRequestRequest;
use Modules\Inventory\Http\Requests\UpdateStockRequestRequest;
use Modules\Inventory\Services\InventoryPdfService;
use Modules\Inventory\Services\StockRequestService;
use Modules\Inventory\Transformers\StockRequestListResource;
use Modules\Inventory\Transformers\StockRequestResource;
use Modules\Inventory\Transformers\StockTransferResource;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockRequestController extends BaseController
{
    public function __construct(
        protected StockRequestService $service,
        protected InventoryPdfService $pdfService,
    ) {}

    public function index(StockRequestIndexRequest $request): AnonymousResourceCollection
    {
        return StockRequestListResource::collection($this->service->getPaginated($request));
    }

    public function summary(StockRequestIndexRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->getSummary($request),
        ]);
    }

    public function export(StockRequestIndexRequest $request): StreamedResponse
    {
        return $this->service->streamExportCsv($request);
    }

    public function options(): JsonResponse
    {
        return response()->json($this->service->getOptions());
    }

    public function productOptions(StockRequestProductOptionsRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->service->searchProductOptions($request->validated()),
        ]);
    }

    public function lowStockSuggestions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'destination_warehouse_id' => ['required', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json([
            'data' => $this->service->getLowStockSuggestions(
                (int) $validated['destination_warehouse_id'],
                isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
            ),
        ]);
    }

    public function store(StoreStockRequestRequest $request): JsonResponse
    {
        $created = $this->service->create($request->validated(), $request->validated('items'));

        return $this->created(
            new StockRequestResource($created),
            'Permintaan stok berhasil dibuat.',
        );
    }

    public function show(int $id): JsonResponse
    {
        return $this->success(
            new StockRequestResource($this->service->findForCurrentMerchant($id))
        );
    }

    public function update(UpdateStockRequestRequest $request, int $id): JsonResponse
    {
        return $this->success(
            new StockRequestResource(
                $this->service->update($id, $request->validated(), $request->validated('items'))
            ),
            'Draft permintaan stok berhasil diperbarui.',
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $this->service->delete($id);

        return response()->json(['message' => 'Permintaan stok berhasil dihapus.']);
    }

    public function submit(int $id): JsonResponse
    {
        return $this->success(
            new StockRequestResource($this->service->submit($id)),
            'Permintaan stok berhasil diajukan.',
        );
    }

    public function approve(ApproveStockRequestRequest $request, int $id): JsonResponse
    {
        return $this->success(
            new StockRequestResource(
                $this->service->approve($id, $request->validated('approved_items'))
            ),
            'Permintaan stok berhasil disetujui.',
        );
    }

    public function reject(RejectStockRequestRequest $request, int $id): JsonResponse
    {
        return $this->success(
            new StockRequestResource(
                $this->service->reject($id, $request->validated('reason'))
            ),
            'Permintaan stok berhasil ditolak.',
        );
    }

    public function cancel(CancelStockRequestRequest $request, int $id): JsonResponse
    {
        return $this->success(
            new StockRequestResource(
                $this->service->cancel($id, $request->validated('reason'))
            ),
            'Permintaan stok berhasil dibatalkan.',
        );
    }

    public function convertToTransfer(ConvertStockRequestToTransferRequest $request, int $id): JsonResponse
    {
        $transfer = $this->service->convertToTransfer($id, $request->validated());

        return response()->json([
            'message' => 'Dokumen transfer pengiriman berhasil dibuat.',
            'data' => new StockTransferResource($transfer),
        ], 201);
    }

    public function convertToPurchaseRequest(ConvertStockRequestToPurchaseRequestRequest $request, int $id): JsonResponse
    {
        $pr = $this->service->convertToPurchaseRequest($id, $request->validated());

        return response()->json([
            'message' => 'Dokumen Purchase Request berhasil dibuat dari permintaan stok.',
            'data' => $pr,
        ], 201);
    }

    public function pdf(Request $request, int $stockRequest): Response
    {
        [$pdf, $filename] = $this->pdfService->stockRequest($stockRequest);

        return $this->pdfService->toResponse($pdf, $filename, $request->boolean('download'));
    }
}
