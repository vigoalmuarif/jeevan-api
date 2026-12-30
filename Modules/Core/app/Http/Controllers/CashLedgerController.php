<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Core\Http\Requests\StoreCashTransactionRequest;
use Modules\Core\Http\Requests\TransferCashRequest;
use Modules\Core\Services\CashLedgerService;
use Modules\Core\Transformers\CashTransactionResource;

class CashLedgerController extends Controller
{
    public function __construct(
        private readonly CashLedgerService $ledgerService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $params = $request->all();
        $paginator = $this->ledgerService->listTransactions($params);

        return response()->json([
            'data' => CashTransactionResource::collection($paginator->getCollection())->resolve(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'summary' => $this->ledgerService->summary($params),
        ]);
    }

    public function store(StoreCashTransactionRequest $request): JsonResponse
    {
        $tx = $this->ledgerService->createManual($request->validated());

        return response()->json([
            'data' => (new CashTransactionResource($tx))->resolve(),
            'message' => 'Transaksi kas/bank berhasil dicatat.',
        ], 201);
    }

    public function transfer(TransferCashRequest $request): JsonResponse
    {
        $result = $this->ledgerService->transfer($request->validated());

        return response()->json([
            'data' => [
                'transfer_group_code' => $result['transfer_group_code'],
                'out_transaction' => (new CashTransactionResource($result['out_transaction']))->resolve(),
                'in_transaction' => (new CashTransactionResource($result['in_transaction']))->resolve(),
            ],
            'message' => 'Transfer antar akun kas/bank berhasil dicatat.',
        ], 201);
    }

    public function void(Request $request, int $transaction): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $voided = $this->ledgerService->voidTransaction($transaction, (string) $validated['reason']);

        return response()->json([
            'data' => (new CashTransactionResource($voided))->resolve(),
            'message' => 'Transaksi kas/bank berhasil dibatalkan.',
        ]);
    }

    public function export(Request $request): Response
    {
        $csv = $this->ledgerService->exportCsv($request->all());

        return response($csv['content'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$csv['filename'].'"',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }
}
