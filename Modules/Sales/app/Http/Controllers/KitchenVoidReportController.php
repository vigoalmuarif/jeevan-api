<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Sales\Services\KitchenVoidReportService;
use Modules\Sales\Transformers\SalesItemVoidLogResource;

class KitchenVoidReportController extends Controller
{
    public function __construct(
        private readonly KitchenVoidReportService $reportService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $params = $request->all();
        $paginator = $this->reportService->list($params);

        return response()->json([
            'data' => SalesItemVoidLogResource::collection($paginator->getCollection())->resolve(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'summary' => $this->reportService->summary($params),
        ]);
    }

    public function options(): JsonResponse
    {
        return response()->json([
            'data' => $this->reportService->options(),
        ]);
    }

    public function export(Request $request): Response
    {
        $csv = $this->reportService->exportCsv($request->all());

        return response($csv['content'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$csv['filename'].'"',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }
}
