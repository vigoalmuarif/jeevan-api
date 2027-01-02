<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Services\DocumentPdfService;
use Modules\Core\Services\PrintTemplateResolver;
use Modules\Purchase\Support\Numeric;

class PurchasePdfService
{
    public function __construct(
        private readonly PurchaseOrderService $orders,
        private readonly GoodsReceiptService $receipts,
        private readonly PurchaseInvoiceService $invoices,
        private readonly PurchaseReturnService $returns,
        private readonly PurchasePaymentService $payments,
        private readonly PrintTemplateResolver $templateResolver,
        private readonly DocumentPdfService $documentPdfService,
    ) {}

    public function purchaseRequest(object $request, Collection|array $approvalSteps = []): array
    {
        $estimatedTotal = '0.00';
        foreach ($request->items as $item) {
            if ($item->estimated_unit_price === null) {
                continue;
            }
            $lineAmount = bcmul(
                Numeric::string($item->unit_quantity, '0'),
                Numeric::string($item->estimated_unit_price, '0'),
                6,
            );
            $estimatedTotal = bcadd($estimatedTotal, $lineAmount, 6);
        }

        $pdf = $this->render('purchase::pdf.purchase-request', [
            'documentTitle' => 'PERMINTAAN PEMBELIAN (PR)',
            'documentNumber' => $request->document_number,
            'status' => $request->status->value,
            'statusLabel' => $request->status->label(),
            'purchaseRequest' => $request,
            'estimatedTotal' => Numeric::roundHalfUp($estimatedTotal, 2),
            'approvalSteps' => $approvalSteps instanceof Collection ? $approvalSteps->all() : $approvalSteps,
        ], 'purchase_request', $request->branch_id ?? null, $request->warehouse_id ?? null);

        return [$pdf, $this->filename('PR', $request->document_number)];
    }

    public function purchaseOrder(int $id): array
    {
        $order = $this->orders->find($id);
        $pdf = $this->render('purchase::pdf.purchase-order', [
            'documentTitle' => 'PURCHASE ORDER',
            'documentNumber' => $order->document_number,
            'status' => $order->status->value,
            'statusLabel' => $order->status->label(),
            'order' => $order,
        ], 'purchase_order', $order->branch_id ?? null, $order->warehouse_id ?? null);

        return [$pdf, $this->filename('PO', $order->document_number)];
    }

    public function goodsReceipt(int $id): array
    {
        $receipt = $this->receipts->find($id);
        $pdf = $this->render('purchase::pdf.goods-receipt', [
            'documentTitle' => 'BUKTI PENERIMAAN BARANG',
            'documentNumber' => $receipt->document_number,
            'status' => $receipt->status->value,
            'statusLabel' => $receipt->status->label(),
            'receipt' => $receipt,
        ], 'goods_receipt', $receipt->branch_id ?? null, $receipt->warehouse_id ?? null);

        return [$pdf, $this->filename('GR', $receipt->document_number)];
    }

    public function purchaseInvoice(int $id): array
    {
        $invoice = $this->invoices->findForCurrentMerchant($id);
        $statusValue = is_object($invoice['status']) ? $invoice['status']->value : (string) $invoice['status'];
        $statusLabel = is_object($invoice['status']) && method_exists($invoice['status'], 'label')
            ? $invoice['status']->label()
            : ucfirst($statusValue);

        $pdf = $this->render('purchase::pdf.purchase-invoice', [
            'documentTitle' => 'FAKTUR PEMBELIAN',
            'documentNumber' => $invoice['document_number'],
            'status' => $statusValue,
            'statusLabel' => $statusLabel,
            'invoice' => $invoice,
        ], 'purchase_invoice', isset($invoice['branch_id']) ? (int) $invoice['branch_id'] : null, isset($invoice['warehouse_id']) ? (int) $invoice['warehouse_id'] : null);

        return [$pdf, $this->filename('PI', $invoice['document_number'])];
    }

    public function purchaseReturn(int $id): array
    {
        $return = $this->returns->find($id);
        $pdf = $this->render('purchase::pdf.purchase-return', [
            'documentTitle' => 'NOTA RETUR PEMBELIAN (DEBIT NOTE)',
            'documentNumber' => $return->document_number,
            'status' => $return->status->value,
            'statusLabel' => $return->status->label(),
            'returnDoc' => $return,
        ], 'purchase_return', $return->branch_id ?? null, $return->warehouse_id ?? null);

        return [$pdf, $this->filename('PRET', $return->document_number)];
    }

    public function purchasePayment(int $id): array
    {
        $payment = $this->payments->findForCurrentMerchant($id);
        $statusValue = is_object($payment['status']) ? $payment['status']->value : (string) $payment['status'];
        $statusLabel = is_object($payment['status']) && method_exists($payment['status'], 'label')
            ? $payment['status']->label()
            : ucfirst($statusValue);

        $pdf = $this->render('purchase::pdf.purchase-payment', [
            'documentTitle' => 'BUKTI PEMBAYARAN SUPPLIER',
            'documentNumber' => $payment['document_number'],
            'status' => $statusValue,
            'statusLabel' => $statusLabel,
            'payment' => $payment,
        ], 'purchase_payment', isset($payment['branch_id']) ? (int) $payment['branch_id'] : null);

        return [$pdf, $this->filename('PAY', $payment['document_number'])];
    }

    public function toResponse(DomPdf $pdf, string $filename, bool $download = false): Response
    {
        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }

    private function render(
        string $view,
        array $data,
        string $documentType = 'purchase_order',
        ?int $branchId = null,
        ?int $warehouseId = null,
    ): DomPdf {
        $merchant = MerchantContext::get();
        abort_unless($merchant, 403, 'Merchant context is required.');

        $resolved = $this->templateResolver->resolve(
            $documentType,
            $branchId,
            $warehouseId,
            (int) $merchant->id,
        );

        $metadata = is_array($merchant->metadata) ? $merchant->metadata : [];
        $printSettings = data_get($metadata, 'purchase.print', []);

        if (($resolved['source'] ?? 'system_default') !== 'system_default') {
            [$paper, $orientation] = match ((string) ($resolved['paper_size'] ?? 'a4_portrait')) {
                'a4_landscape' => ['a4', 'landscape'],
                'a5_portrait' => ['a5', 'portrait'],
                'a5_landscape' => ['a5', 'landscape'],
                default => ['a4', 'portrait'],
            };
        } else {
            $paper = in_array(strtolower((string) ($printSettings['paper_size'] ?? 'a4')), ['a4', 'a5', 'letter'], true)
                ? strtolower((string) ($printSettings['paper_size'] ?? 'a4'))
                : 'a4';
            $orientation = ($printSettings['orientation'] ?? 'portrait') === 'landscape' ? 'landscape' : 'portrait';
        }

        $timezone = data_get($metadata, 'timezone') ?: config('app.timezone', 'Asia/Jakarta');
        $footerLines = data_get($resolved, 'config.branding.footer_lines', []);
        $resolvedFooter = is_array($footerLines) && count($footerLines) > 0
            ? implode(' · ', $footerLines)
            : ($printSettings['footer_note'] ?? 'Dokumen ini dicetak secara otomatis oleh sistem Jeevan.');

        $company = [
            'name' => $printSettings['company_name'] ?? $merchant->name,
            'address' => $printSettings['address'] ?? ($merchant->address ?? null),
            'phone' => $printSettings['phone'] ?? ($merchant->phone ?? null),
            'email' => $printSettings['email'] ?? ($merchant->email ?? null),
            'tax_number' => $printSettings['tax_number'] ?? null,
            'footer_note' => $resolvedFooter,
        ];

        $visuals = $this->documentPdfService->resolveVisualAssets(
            (int) $merchant->id,
            $resolved,
            $branchId,
            $warehouseId,
            [
                'creator' => $data['order']->creator ?? $data['purchaseRequest']->creator ?? $data['receipt']->creator ?? $data['returnDoc']->creator ?? null,
                'approver' => $data['order']->approver ?? $data['purchaseRequest']->approver ?? null,
            ],
        );

        return Pdf::loadView($view, array_merge($data, [
            'company' => $company,
            'logoDataUri' => $visuals['logoDataUri'],
            'resolvedSignatures' => $visuals['resolvedSignatures'],
            'printedAt' => now($timezone)->format('d/m/Y H:i'),
            'resolvedTemplate' => $resolved,
            'printConfig' => $resolved['config'] ?? [],
            'paperSize' => $resolved['paper_size'] ?? 'a4_portrait',
            'layoutVariant' => $resolved['layout_variant'] ?? 'classic',
        ]))->setPaper($paper, $orientation);
    }

    private function filename(string $prefix, string $documentNumber): string
    {
        $safe = preg_replace('/[^A-Za-z0-9\-_]/', '-', $documentNumber) ?: $prefix;

        return "{$safe}.pdf";
    }
}
