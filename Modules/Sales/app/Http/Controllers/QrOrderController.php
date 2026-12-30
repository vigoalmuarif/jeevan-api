<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Sales\Services\QrOrderingService;
use Modules\Sales\Transformers\QrOrderRequestResource;

class QrOrderController extends Controller
{
    public function __construct(
        private readonly QrOrderingService $qrService,
    ) {}

    public function showTableQr(int $table): JsonResponse
    {
        return response()->json([
            'data' => $this->qrService->getTableQr($table),
        ]);
    }

    public function regenerateTableQr(int $table): JsonResponse
    {
        return response()->json([
            'data' => $this->qrService->regenerateTableQr($table),
            'message' => 'Token QR meja berhasil diperbarui. QR lama tidak lagi berlaku.',
        ]);
    }

    public function toggleTableQr(Request $request, int $table): JsonResponse
    {
        $validated = $request->validate([
            'qr_enabled' => ['required', 'boolean'],
        ]);

        return response()->json([
            'data' => $this->qrService->toggleTableQr($table, (bool) $validated['qr_enabled']),
            'message' => (bool) $validated['qr_enabled']
                ? 'Pemesanan QR untuk meja ini diaktifkan.'
                : 'Pemesanan QR untuk meja ini dinonaktifkan.',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $params = $request->all();
        $paginator = $this->qrService->listOrders($params);

        return response()->json([
            'data' => QrOrderRequestResource::collection($paginator->getCollection())->resolve(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'summary' => $this->qrService->summaryOrders($params),
        ]);
    }

    public function approve(int $qrOrder): JsonResponse
    {
        $approved = $this->qrService->approveOrder($qrOrder);

        return response()->json([
            'data' => (new QrOrderRequestResource($approved))->resolve(),
            'message' => 'Pesanan QR berhasil diterima dan dikirim ke Open Bill & dapur.',
        ]);
    }

    public function reject(Request $request, int $qrOrder): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $rejected = $this->qrService->rejectOrder($qrOrder, (string) $validated['reason']);

        return response()->json([
            'data' => (new QrOrderRequestResource($rejected))->resolve(),
            'message' => 'Pesanan QR berhasil ditolak.',
        ]);
    }
}
