<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Modules\Core\Abstracts\BaseController;
use Modules\Purchase\Enums\PurchaseOrderStatus;
use Modules\Purchase\Http\Requests\ApprovePurchaseOrderRequest;
use Modules\Purchase\Http\Requests\CancelPurchaseOrderRequest;
use Modules\Purchase\Http\Requests\ClosePurchaseOrderRequest;
use Modules\Purchase\Http\Requests\RejectPurchaseOrderRequest;
use Modules\Purchase\Http\Requests\RequestRevisionPurchaseOrderRequest;
use Modules\Purchase\Http\Requests\StorePurchaseOrderRequest;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\Purchase\Services\PurchasePdfService;
use Modules\Purchase\Transformers\PurchaseOrderListResource;
use Modules\Purchase\Transformers\PurchaseOrderResource;
use Modules\Purchase\Transformers\ReceivablePurchaseOrderResource;

class PurchaseOrderController extends BaseController
{
    public function __construct(private readonly PurchaseOrderService $orders) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return PurchaseOrderListResource::collection(
            $this->orders->getPaginated($request)
        );
    }

    public function summary(Request $request): JsonResponse
    {
        return $this->success($this->orders->getSummary($request));
    }

    public function options(): JsonResponse
    {
        return $this->success($this->orders->getOptions());
    }

    public function suppliers(Request $request): JsonResponse
    {
        $rawSearch = $request->query('search');
        $search = is_string($rawSearch) ? mb_substr(trim($rawSearch), 0, 100) : null;
        $perPage = max(1, min((int) $request->integer('per_page', 30), 100));

        return $this->success($this->orders->searchSuppliers($search, $perPage));
    }

    public function receivable(Request $request): JsonResponse
    {
        $rawOrderId = $request->query('order_id');
        $orderId = is_numeric($rawOrderId) && (int) $rawOrderId > 0 ? (int) $rawOrderId : null;

        $rawSupplierId = $request->query('supplier_id');
        $supplierId = is_numeric($rawSupplierId) && (int) $rawSupplierId > 0 ? (int) $rawSupplierId : null;

        $rawWarehouseId = $request->query('warehouse_id');
        $warehouseId = is_numeric($rawWarehouseId) && (int) $rawWarehouseId > 0 ? (int) $rawWarehouseId : null;

        $rawBranchId = $request->query('branch_id');
        $branchId = is_numeric($rawBranchId) && (int) $rawBranchId > 0 ? (int) $rawBranchId : null;

        $rawSearch = $request->query('search');
        $search = is_string($rawSearch) ? mb_substr(trim($rawSearch), 0, 100) : null;

        $perPage = max(1, min((int) $request->integer('per_page', 30), 100));

        return $this->success(
            ReceivablePurchaseOrderResource::collection(
                $this->orders->getReceivable($supplierId, $search, $warehouseId, $branchId, $perPage, $orderId)
            )
        );
    }

    public function show(int $id): JsonResponse
    {
        return $this->success(new PurchaseOrderResource($this->orders->find($id)));
    }

    public function store(StorePurchaseOrderRequest $request): JsonResponse
    {
        $data = $request->validated();
        $order = $this->orders->create($data, $data['items']);

        return $this->created(
            new PurchaseOrderResource($this->orders->hydrateForResponse($order)),
            'Draft Purchase Order berhasil dibuat.'
        );
    }

    public function update(StorePurchaseOrderRequest $request, int $id): JsonResponse
    {
        $data = $request->validated();
        $order = $this->orders->update(PurchaseOrder::query()->findOrFail($id), $data, $data['items']);

        return $this->success(
            new PurchaseOrderResource($this->orders->hydrateForResponse($order)),
            'Draft Purchase Order berhasil diperbarui.'
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $this->orders->delete(PurchaseOrder::query()->findOrFail($id));

        return $this->noContent();
    }

    public function submit(int $id): JsonResponse
    {
        $order = $this->orders->submit(PurchaseOrder::query()->findOrFail($id));

        return $this->success(
            new PurchaseOrderResource($this->orders->hydrateForResponse($order)),
            $order->status === PurchaseOrderStatus::PendingApproval
                ? 'Purchase Order berhasil diajukan untuk persetujuan.'
                : 'Purchase Order berhasil disetujui.'
        );
    }

    public function approve(ApprovePurchaseOrderRequest $request, int $id): JsonResponse
    {
        $target = PurchaseOrder::query()->findOrFail($id);
        $wasPending = $target->status === PurchaseOrderStatus::PendingApproval;
        $order = $this->orders->approve($target, $request->validated('notes'));

        $message = match ($order->status) {
            PurchaseOrderStatus::PendingApproval => $wasPending
                ? 'Tahap persetujuan tercatat. Menunggu persetujuan level berikutnya.'
                : 'Purchase Order berhasil diajukan untuk persetujuan.',
            default => 'Purchase Order berhasil disetujui.',
        };

        return $this->success(
            new PurchaseOrderResource($this->orders->hydrateForResponse($order)),
            $message
        );
    }

    public function reject(RejectPurchaseOrderRequest $request, int $id): JsonResponse
    {
        $order = $this->orders->reject(
            PurchaseOrder::query()->findOrFail($id),
            $request->validated('reason')
        );

        return $this->success(
            new PurchaseOrderResource($this->orders->hydrateForResponse($order)),
            'Purchase Order ditolak.'
        );
    }

    public function requestRevision(RequestRevisionPurchaseOrderRequest $request, int $id): JsonResponse
    {
        $order = $this->orders->requestRevision(
            PurchaseOrder::query()->findOrFail($id),
            $request->validated('reason')
        );

        return $this->success(
            new PurchaseOrderResource($this->orders->hydrateForResponse($order)),
            'Permintaan revisi Purchase Order berhasil dikirim.'
        );
    }

    public function cancel(CancelPurchaseOrderRequest $request, int $id): JsonResponse
    {
        $order = $this->orders->cancel(
            PurchaseOrder::query()->findOrFail($id),
            $request->validated('reason')
        );

        return $this->success(
            new PurchaseOrderResource($this->orders->hydrateForResponse($order)),
            'Purchase Order berhasil dibatalkan.'
        );
    }

    public function close(ClosePurchaseOrderRequest $request, int $id): JsonResponse
    {
        $order = $this->orders->close(
            PurchaseOrder::query()->findOrFail($id),
            $request->validated('reason')
        );

        return $this->success(
            new PurchaseOrderResource($this->orders->hydrateForResponse($order)),
            'Purchase Order berhasil ditutup.'
        );
    }

    public function pdf(Request $request, int $id, PurchasePdfService $pdfs): Response
    {
        [$pdf, $filename] = $pdfs->purchaseOrder($id);

        return $pdfs->toResponse($pdf, $filename, $request->boolean('download'));
    }
}
