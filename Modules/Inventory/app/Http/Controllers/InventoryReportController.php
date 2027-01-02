<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Abstracts\BaseController;
use Modules\Inventory\Excel\InventoryValuationReportExport;
use Modules\Inventory\Http\Requests\InventoryReportFilterRequest;
use Modules\Inventory\Services\InventoryReportService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class InventoryReportController extends BaseController
{
    public function __construct(
        private readonly InventoryReportService $reportService,
    ) {}

    public function valuation(InventoryReportFilterRequest $request): JsonResponse
    {
        return $this->success(
            $this->reportService->valuation($request->validated()),
            'Laporan valuasi persediaan & stok mati berhasil dimuat.'
        );
    }

    public function exportValuation(InventoryReportFilterRequest $request): BinaryFileResponse|Response
    {
        $filters = $request->validated();
        $format = (string) ($filters['format'] ?? 'xlsx');
        $report = $this->reportService->valuation($filters);
        $baseName = sprintf('laporan-valuasi-persediaan-%s', $report['period']['date_to']);

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('inventory::reports.valuation-pdf', [
                'report' => $report,
                'title' => 'Laporan Valuasi Persediaan & Stok Mati',
                'printedAt' => now($report['period']['timezone'])->format('d/m/Y H:i'),
            ])->setPaper('a4', 'landscape');

            return $pdf->download($baseName.'.pdf');
        }

        return Excel::download(new InventoryValuationReportExport($report), $baseName.'.xlsx');
    }
}
