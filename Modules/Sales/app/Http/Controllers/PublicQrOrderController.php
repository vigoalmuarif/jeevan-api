<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Sales\Services\QrOrderingService;

class PublicQrOrderController extends Controller
{
    public function __construct(
        private readonly QrOrderingService $qrService,
    ) {}

    public function menu(Request $request, string $token): JsonResponse
    {
        $data = $this->qrService->publicMenu($token, $request->only(['search', 'category_id', 'page']));

        return response()->json(['data' => $data]);
    }

    public function storeOrder(Request $request, string $token): JsonResponse
    {
        $validated = $request->validate([
            'guest_name' => ['nullable', 'string', 'max:120'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'guest_count' => ['nullable', 'integer', 'min:1', 'max:50'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_variant_unit_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:1', 'max:100'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'items.*.modifiers' => ['nullable', 'array'],
            'items.*.modifiers.*.modifier_option_id' => ['required', 'integer'],
            'items.*.modifiers.*.quantity' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $order = $this->qrService->submitPublicOrder($token, $validated);

        return response()->json([
            'data' => $order,
            'message' => $order['status'] === 'approved'
                ? 'Pesanan Anda langsung dikirim ke dapur!'
                : 'Pesanan Anda berhasil dikirim dan menunggu konfirmasi kasir.',
        ], 201);
    }

    public function orderStatus(string $token, string $orderCode): JsonResponse
    {
        $order = $this->qrService->publicOrderStatus($token, $orderCode);

        return response()->json(['data' => $order]);
    }
}
