<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Http\Requests\StoreCashBankAccountRequest;
use Modules\Core\Http\Requests\UpdateCashBankAccountRequest;
use Modules\Core\Services\CashBankAccountService;
use Modules\Core\Transformers\CashBankAccountResource;

class CashBankAccountController extends BaseController
{
    public function __construct(
        private readonly CashBankAccountService $accountService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->accountService->list($request->all());

        return response()->json([
            'success' => true,
            'data' => CashBankAccountResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function options(Request $request): JsonResponse
    {
        $branchId = $request->filled('branch_id') ? (int) $request->query('branch_id') : null;
        $accountType = $request->filled('account_type') ? (string) $request->query('account_type') : null;
        $accounts = $this->accountService->options($branchId, $accountType);

        return $this->success(CashBankAccountResource::collection($accounts)->resolve($request));
    }

    public function show(Request $request, int $account): JsonResponse
    {
        $model = $this->accountService->findOrFail($account);

        return $this->success(CashBankAccountResource::make($model)->resolve($request));
    }

    public function store(StoreCashBankAccountRequest $request): JsonResponse
    {
        $model = $this->accountService->create($request->validated());

        return $this->created(
            CashBankAccountResource::make($model)->resolve($request),
            'Akun kas/bank berhasil dibuat.'
        );
    }

    public function update(UpdateCashBankAccountRequest $request, int $account): JsonResponse
    {
        $model = $this->accountService->update($account, $request->validated());

        return $this->success(
            CashBankAccountResource::make($model)->resolve($request),
            'Akun kas/bank berhasil diperbarui.'
        );
    }

    public function setDefault(Request $request, int $account): JsonResponse
    {
        $model = $this->accountService->setDefault($account);

        return $this->success(
            CashBankAccountResource::make($model)->resolve($request),
            'Akun default berhasil diperbarui.'
        );
    }

    public function seedDefaults(Request $request): JsonResponse
    {
        $merchant = MerchantContext::getOrFail();
        $accounts = $this->accountService->seedDefaultsForMerchant((int) $merchant->id);

        return $this->success(
            CashBankAccountResource::collection($accounts)->resolve($request),
            'Preset akun kas/bank default berhasil dimuat.'
        );
    }

    public function destroy(int $account): JsonResponse
    {
        $this->accountService->delete($account);

        return $this->noContent();
    }
}
