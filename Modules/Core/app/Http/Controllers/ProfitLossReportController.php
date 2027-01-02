<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Services\ProfitLossReportService;

class ProfitLossReportController extends BaseController
{
    public function __construct(
        private readonly ProfitLossReportService $reportService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
            'include_inventory_loss' => ['nullable'],
        ]);

        return $this->success($this->reportService->generate($validated));
    }

    public function export(Request $request): Response
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
            'include_inventory_loss' => ['nullable'],
        ]);

        $csv = $this->reportService->exportCsv($validated);

        return response($csv['content'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$csv['filename'].'"',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }
}
