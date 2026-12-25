<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Modules\Core\Helpers\MerchantContext;
use Modules\Purchase\Support\Numeric;

class PurchasePdfService
{
    public function __construct(
        private readonly PurchaseOrderService $orders,
        private readonly GoodsReceiptService $receipts,
        private readonly PurchaseInvoiceService $invoices,
        private readonly PurchaseReturnService $returns,
        private readonly PurchasePaymentService $payments,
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
        ]);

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
        ]);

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
        ]);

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
        ]);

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
        ]);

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
        ]);

        return [$pdf, $this->filename('PAY', $payment['document_number'])];
    }

    public function toResponse(DomPdf $pdf, string $filename, bool $download = false): Response
    {
        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }

    private function render(string $view, array $data): DomPdf
    {
        $merchant = MerchantContext::get();
        abort_unless($merchant, 403, 'Merchant context is required.');

        $metadata = is_array($merchant->metadata) ? $merchant->metadata : [];
        $printSettings = data_get($metadata, 'purchase.print', []);
        $paper = in_array(strtolower((string) ($printSettings['paper_size'] ?? 'a4')), ['a4', 'a5', 'letter'], true)
            ? strtolower((string) ($printSettings['paper_size'] ?? 'a4'))
            : 'a4';
        $orientation = ($printSettings['orientation'] ?? 'portrait') === 'landscape' ? 'landscape' : 'portrait';
        $timezone = data_get($metadata, 'timezone') ?: config('app.timezone', 'Asia/Jakarta');

        $company = [
            'name' => $printSettings['company_name'] ?? $merchant->name,
            'address' => $printSettings['address'] ?? ($merchant->address ?? null),
            'phone' => $printSettings['phone'] ?? ($merchant->phone ?? null),
            'email' => $printSettings['email'] ?? ($merchant->email ?? null),
            'tax_number' => $printSettings['tax_number'] ?? null,
            'footer_note' => $printSettings['footer_note'] ?? 'Dokumen ini dicetak secara otomatis oleh sistem Jeevan.',
        ];

        return Pdf::loadView($view, array_merge($data, [
            'company' => $company,
            'printedAt' => now($timezone)->format('d/m/Y H:i'),
        ]))->setPaper($paper, $orientation);
    }

    private function filename(string $prefix, string $documentNumber): string
    {
        $safe = preg_replace('/[^A-Za-z0-9\-_]/', '-', $documentNumber) ?: $prefix;

        return "{$safe}.pdf";
    }
}
