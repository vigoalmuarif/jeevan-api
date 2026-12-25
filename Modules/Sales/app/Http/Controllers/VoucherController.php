<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Sales\Http\Requests\GenerateVoucherCodesRequest;
use Modules\Sales\Http\Requests\StoreVoucherRequest;
use Modules\Sales\Http\Requests\UpdateVoucherRequest;
use Modules\Sales\Services\VoucherService;
use Modules\Sales\Transformers\VoucherCodeResource;
use Modules\Sales\Transformers\VoucherResource;

class VoucherController extends Controller
{
    public function __construct(
        private readonly VoucherService $voucherService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->voucherService->list($request->all());

        return response()->json([
            'data' => VoucherResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(int $voucher): JsonResponse
    {
        return response()->json([
            'data' => new VoucherResource($this->voucherService->show($voucher)),
        ]);
    }

    public function store(StoreVoucherRequest $request): JsonResponse
    {
        $model = $this->voucherService->create($request->validated());

        return response()->json([
            'message' => 'Voucher berhasil dibuat.',
            'data' => new VoucherResource($model),
        ], 201);
    }

    public function update(UpdateVoucherRequest $request, int $voucher): JsonResponse
    {
        $model = $this->voucherService->update($voucher, $request->validated());

        return response()->json([
            'message' => 'Voucher berhasil diperbarui.',
            'data' => new VoucherResource($model),
        ]);
    }

    public function destroy(int $voucher): JsonResponse
    {
        $this->voucherService->destroy($voucher);

        return response()->json([
            'message' => 'Voucher berhasil dihapus.',
        ]);
    }

    public function codes(Request $request, int $voucher): JsonResponse
    {
        $paginator = $this->voucherService->listCodes($voucher, $request->all());

        return response()->json([
            'data' => VoucherCodeResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function generateCodes(GenerateVoucherCodesRequest $request, int $voucher): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->voucherService->generateCodes(
            voucherId: $voucher,
            count: (int) $validated['count'],
            prefixOverride: $validated['prefix'] ?? null,
        );

        return response()->json([
            'message' => "{$result['generated_count']} kode voucher unik berhasil dibuat.",
            'data' => $result,
        ], 201);
    }

    public function voidCode(int $voucher, int $code): JsonResponse
    {
        $model = $this->voucherService->voidCode($voucher, $code);

        return response()->json([
            'message' => 'Kode voucher berhasil dinonaktifkan.',
            'data' => new VoucherCodeResource($model),
        ]);
    }

    public function exportCodes(Request $request, int $voucher): Response
    {
        $status = $request->query('status');
        $csv = $this->voucherService->exportCodesCsv($voucher, is_string($status) ? $status : null);

        return response($csv['content'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$csv['filename'].'"',
        ]);
    }
}
