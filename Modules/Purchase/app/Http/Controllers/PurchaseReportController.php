<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Abstracts\BaseController;
use Modules\Purchase\Excel\PurchaseSummaryReportExport;
use Modules\Purchase\Http\Requests\PurchaseReportFilterRequest;
use Modules\Purchase\Services\PurchaseReportService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class PurchaseReportController extends BaseController
{
    public function __construct(
        private readonly PurchaseReportService $reportService,
    ) {}

    public function summary(PurchaseReportFilterRequest $request): JsonResponse
    {
        return $this->success(
            $this->reportService->summary($request->validated()),
            'Laporan rekap pembelian berhasil dimuat.'
        );
    }

    public function exportSummary(PurchaseReportFilterRequest $request): BinaryFileResponse|Response
    {
        $filters = $request->validated();
        $format = (string) ($filters['format'] ?? 'xlsx');
        $report = $this->reportService->summary($filters);
        $baseName = sprintf('laporan-rekap-pembelian-%s-sd-%s', $report['period']['date_from'], $report['period']['date_to']);

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('purchase::reports.summary-pdf', [
                'report' => $report,
                'title' => 'Laporan Rekap Pembelian per Supplier & Produk',
                'printedAt' => now($report['period']['timezone'])->format('d/m/Y H:i'),
            ])->setPaper('a4', 'landscape');

            return $pdf->download($baseName.'.pdf');
        }

        return Excel::download(new PurchaseSummaryReportExport($report), $baseName.'.xlsx');
    }
}
