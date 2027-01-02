<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Http\Response;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Services\DocumentPdfService;
use Modules\Inventory\Models\StockOpname;
use Modules\Inventory\Models\StockRequest;
use Modules\Inventory\Models\StockTransfer;

class InventoryPdfService
{
    public function __construct(
        private readonly DocumentPdfService $pdfService,
    ) {}

    /**
     * @return array{0: DomPdf, 1: string}
     */
    public function stockTransfer(int $id): array
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;

        $transfer = StockTransfer::query()
            ->with([
                'fromWarehouse',
                'toWarehouse',
                'stockRequest',
                'creator',
                'shipper',
                'receiver',
                'items.productVariant.product',
                'items.unit',
            ])
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $statusValue = is_object($transfer->status) ? $transfer->status->value : (string) $transfer->status;
        $statusLabel = is_object($transfer->status) && method_exists($transfer->status, 'label')
            ? $transfer->status->label()
            : ucfirst(str_replace('_', ' ', $statusValue));

        $pdf = $this->pdfService->render(
            'stock_transfer',
            'inventory::pdf.stock-transfer',
            [
                'documentTitle' => 'SURAT JALAN / TRANSFER STOK',
                'documentNumber' => (string) $transfer->document_number,
                'status' => $statusValue,
                'statusLabel' => $statusLabel,
                'transfer' => $transfer,
            ],
            null,
            $transfer->from_warehouse_id ? (int) $transfer->from_warehouse_id : null,
            null,
            [
                'creator' => $transfer->creator,
                'approver' => $transfer->shipper ?? $transfer->receiver,
            ],
        );

        return [$pdf, $this->pdfService->safeFilename('TRF', (string) $transfer->document_number)];
    }

    /**
     * @return array{0: DomPdf, 1: string}
     */
    public function stockRequest(int $id): array
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;

        $requestDoc = StockRequest::query()
            ->with([
                'branch',
                'sourceWarehouse',
                'destinationWarehouse',
                'creator',
                'approver',
                'items.productVariant.product',
                'items.unit',
            ])
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $statusValue = is_object($requestDoc->status) ? $requestDoc->status->value : (string) $requestDoc->status;
        $statusLabel = is_object($requestDoc->status) && method_exists($requestDoc->status, 'label')
            ? $requestDoc->status->label()
            : ucfirst(str_replace('_', ' ', $statusValue));

        $pdf = $this->pdfService->render(
            'stock_request',
            'inventory::pdf.stock-request',
            [
                'documentTitle' => 'PERMINTAAN STOK CABANG',
                'documentNumber' => (string) $requestDoc->document_number,
                'status' => $statusValue,
                'statusLabel' => $statusLabel,
                'stockRequest' => $requestDoc,
            ],
            $requestDoc->branch_id ? (int) $requestDoc->branch_id : null,
            $requestDoc->destination_warehouse_id ? (int) $requestDoc->destination_warehouse_id : null,
            null,
            [
                'creator' => $requestDoc->creator,
                'approver' => $requestDoc->approver,
            ],
        );

        return [$pdf, $this->pdfService->safeFilename('SR', (string) $requestDoc->document_number)];
    }

    /**
     * @return array{0: DomPdf, 1: string}
     */
    public function stockOpname(int $id): array
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;

        $opname = StockOpname::query()
            ->with([
                'warehouse',
                'creator',
                'assignee',
                'items.productVariant.product',
                'items.unit',
            ])
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $statusValue = is_object($opname->status) ? $opname->status->value : (string) $opname->status;
        $statusLabel = is_object($opname->status) && method_exists($opname->status, 'label')
            ? $opname->status->label()
            : ucfirst(str_replace('_', ' ', $statusValue));

        $pdf = $this->pdfService->render(
            'stock_opname',
            'inventory::pdf.stock-opname',
            [
                'documentTitle' => 'BERITA ACARA STOCK OPNAME',
                'documentNumber' => (string) $opname->document_number,
                'status' => $statusValue,
                'statusLabel' => $statusLabel,
                'opname' => $opname,
            ],
            null,
            $opname->warehouse_id ? (int) $opname->warehouse_id : null,
            null,
            [
                'creator' => $opname->creator,
                'approver' => $opname->assignee,
            ],
        );

        return [$pdf, $this->pdfService->safeFilename('OPN', (string) $opname->document_number)];
    }

    public function toResponse(DomPdf $pdf, string $filename, bool $download = false): Response
    {
        return $this->pdfService->toResponse($pdf, $filename, $download);
    }
}
