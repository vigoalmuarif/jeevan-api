<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Abstracts\BaseController;
use Modules\Sales\Excel\DiscountReportExport;
use Modules\Sales\Excel\FnbAnalyticsReportExport;
use Modules\Sales\Excel\ItemSalesReportExport;
use Modules\Sales\Excel\PaymentChannelReportExport;
use Modules\Sales\Excel\SalesSummaryReportExport;
use Modules\Sales\Excel\ShiftVarianceReportExport;
use Modules\Sales\Excel\TaxReportExport;
use Modules\Sales\Http\Requests\SalesReportFilterRequest;
use Modules\Sales\Services\SalesReportService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class SalesReportController extends BaseController
{
    public function __construct(
        private readonly SalesReportService $reportService,
    ) {}

    public function options(): JsonResponse
    {
        return $this->success($this->reportService->options(), 'Opsi laporan penjualan berhasil dimuat.');
    }

    public function summary(SalesReportFilterRequest $request): JsonResponse
    {
        return $this->success(
            $this->reportService->summary($request->validated()),
            'Laporan ringkasan penjualan berhasil dimuat.'
        );
    }

    public function exportSummary(SalesReportFilterRequest $request): BinaryFileResponse|Response
    {
        $filters = $request->validated();
        $format = (string) ($filters['format'] ?? 'xlsx');
        $report = $this->reportService->summary($filters);
        $baseName = sprintf('laporan-ringkasan-penjualan-%s-sd-%s', $report['period']['date_from'], $report['period']['date_to']);

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('sales::reports.sales-summary-pdf', [
                'report' => $report,
                'title' => 'Laporan Ringkasan Penjualan',
                'printedAt' => now($report['period']['timezone'])->format('d/m/Y H:i'),
            ])->setPaper('a4', 'portrait');

            return $pdf->download($baseName.'.pdf');
        }

        return Excel::download(new SalesSummaryReportExport($report), $baseName.'.xlsx');
    }

    public function items(SalesReportFilterRequest $request): JsonResponse
    {
        return $this->success(
            $this->reportService->items($request->validated()),
            'Laporan penjualan per produk berhasil dimuat.'
        );
    }

    public function exportItems(SalesReportFilterRequest $request): BinaryFileResponse|Response
    {
        $filters = $request->validated();
        $format = (string) ($filters['format'] ?? 'xlsx');
        $report = $this->reportService->items($filters);
        $baseName = sprintf('laporan-penjualan-produk-%s-sd-%s', $report['period']['date_from'], $report['period']['date_to']);

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('sales::reports.item-sales-pdf', [
                'report' => $report,
                'title' => 'Laporan Penjualan per Produk & Kategori',
                'printedAt' => now($report['period']['timezone'])->format('d/m/Y H:i'),
            ])->setPaper('a4', 'landscape');

            return $pdf->download($baseName.'.pdf');
        }

        return Excel::download(new ItemSalesReportExport($report), $baseName.'.xlsx');
    }

    public function payments(SalesReportFilterRequest $request): JsonResponse
    {
        return $this->success(
            $this->reportService->payments($request->validated()),
            'Laporan metode pembayaran & channel berhasil dimuat.'
        );
    }

    public function exportPayments(SalesReportFilterRequest $request): BinaryFileResponse|Response
    {
        $filters = $request->validated();
        $format = (string) ($filters['format'] ?? 'xlsx');
        $report = $this->reportService->payments($filters);
        $baseName = sprintf('laporan-pembayaran-channel-%s-sd-%s', $report['period']['date_from'], $report['period']['date_to']);

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('sales::reports.payment-channel-pdf', [
                'report' => $report,
                'title' => 'Laporan Metode Pembayaran & Channel',
                'printedAt' => now($report['period']['timezone'])->format('d/m/Y H:i'),
            ])->setPaper('a4', 'portrait');

            return $pdf->download($baseName.'.pdf');
        }

        return Excel::download(new PaymentChannelReportExport($report), $baseName.'.xlsx');
    }

    public function taxes(SalesReportFilterRequest $request): JsonResponse
    {
        return $this->success(
            $this->reportService->taxes($request->validated()),
            'Laporan pajak & service charge berhasil dimuat.'
        );
    }

    public function exportTaxes(SalesReportFilterRequest $request): BinaryFileResponse|Response
    {
        $filters = $request->validated();
        $format = (string) ($filters['format'] ?? 'xlsx');
        $report = $this->reportService->taxes($filters);
        $baseName = sprintf('laporan-pajak-penjualan-%s-sd-%s', $report['period']['date_from'], $report['period']['date_to']);

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('sales::reports.tax-report-pdf', [
                'report' => $report,
                'title' => 'Laporan Pajak & Service Charge',
                'printedAt' => now($report['period']['timezone'])->format('d/m/Y H:i'),
            ])->setPaper('a4', 'portrait');

            return $pdf->download($baseName.'.pdf');
        }

        return Excel::download(new TaxReportExport($report), $baseName.'.xlsx');
    }

    public function discounts(SalesReportFilterRequest $request): JsonResponse
    {
        return $this->success(
            $this->reportService->discounts($request->validated()),
            'Laporan audit diskon, promo & voucher berhasil dimuat.'
        );
    }

    public function exportDiscounts(SalesReportFilterRequest $request): BinaryFileResponse|Response
    {
        $filters = $request->validated();
        $format = (string) ($filters['format'] ?? 'xlsx');
        $report = $this->reportService->discounts($filters);
        $baseName = sprintf('laporan-diskon-promo-%s-sd-%s', $report['period']['date_from'], $report['period']['date_to']);

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('sales::reports.discounts-pdf', [
                'report' => $report,
                'title' => 'Laporan Diskon, Promo & Voucher',
                'printedAt' => now($report['period']['timezone'])->format('d/m/Y H:i'),
            ])->setPaper('a4', 'landscape');

            return $pdf->download($baseName.'.pdf');
        }

        return Excel::download(new DiscountReportExport($report), $baseName.'.xlsx');
    }

    public function shifts(SalesReportFilterRequest $request): JsonResponse
    {
        return $this->success(
            $this->reportService->shifts($request->validated()),
            'Laporan rekap shift & selisih kasir berhasil dimuat.'
        );
    }

    public function exportShifts(SalesReportFilterRequest $request): BinaryFileResponse|Response
    {
        $filters = $request->validated();
        $format = (string) ($filters['format'] ?? 'xlsx');
        $report = $this->reportService->shifts($filters);
        $baseName = sprintf('laporan-shift-kasir-%s-sd-%s', $report['period']['date_from'], $report['period']['date_to']);

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('sales::reports.shifts-pdf', [
                'report' => $report,
                'title' => 'Laporan Rekap Shift & Selisih Kasir',
                'printedAt' => now($report['period']['timezone'])->format('d/m/Y H:i'),
            ])->setPaper('a4', 'landscape');

            return $pdf->download($baseName.'.pdf');
        }

        return Excel::download(new ShiftVarianceReportExport($report), $baseName.'.xlsx');
    }

    public function fnbAnalytics(SalesReportFilterRequest $request): JsonResponse
    {
        return $this->success(
            $this->reportService->fnbAnalytics($request->validated()),
            'Laporan Menu Engineering & Analitik F&B berhasil dimuat.'
        );
    }

    public function exportFnbAnalytics(SalesReportFilterRequest $request): BinaryFileResponse|Response
    {
        $filters = $request->validated();
        $format = (string) ($filters['format'] ?? 'xlsx');
        $report = $this->reportService->fnbAnalytics($filters);
        $baseName = sprintf('laporan-menu-engineering-fnb-%s-sd-%s', $report['period']['date_from'], $report['period']['date_to']);

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('sales::reports.fnb-analytics-pdf', [
                'report' => $report,
                'title' => 'Laporan Menu Engineering & Analitik F&B',
                'printedAt' => now($report['period']['timezone'])->format('d/m/Y H:i'),
            ])->setPaper('a4', 'landscape');

            return $pdf->download($baseName.'.pdf');
        }

        return Excel::download(new FnbAnalyticsReportExport($report), $baseName.'.xlsx');
    }
}
