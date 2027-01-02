<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Services\AccountingExport\AccountingExportService;

class AccountingExportController extends BaseController
{
    public function __construct(
        private readonly AccountingExportService $exportService,
    ) {}

    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'preset' => ['required', 'string', 'in:generic,accurate,mekari_jurnal'],
            'dataset' => ['required', 'string', 'in:sales_daily,sales_detail,purchases,expenses_cash'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        return $this->success($this->exportService->preview($validated));
    }

    public function download(Request $request): Response
    {
        $validated = $request->validate([
            'preset' => ['required', 'string', 'in:generic,accurate,mekari_jurnal'],
            'dataset' => ['required', 'string', 'in:sales_daily,sales_detail,purchases,expenses_cash'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $csv = $this->exportService->download($validated);

        return response($csv['content'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$csv['filename'].'"',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->exportService->history($validated));
    }
}
