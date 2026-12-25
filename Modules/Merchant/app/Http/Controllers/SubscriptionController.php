<?php

declare(strict_types=1);

namespace Modules\Merchant\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Http\Requests\RequestAddonChangeRequest;
use Modules\Merchant\Http\Requests\RequestIndustryPackageChangeRequest;
use Modules\Merchant\Http\Requests\RequestPlanChangeRequest;
use Modules\Merchant\Models\SubscriptionChange;
use Modules\Merchant\Services\MerchantSubscriptionService;
use Modules\Merchant\Transformers\SubscriptionChangeResource;

class SubscriptionController extends BaseController
{
    public function __construct(
        private readonly MerchantSubscriptionService $subscriptionService
    ) {}

    public function overview(): JsonResponse
    {
        $merchant = MerchantContext::get();

        return $this->success(
            $this->subscriptionService->getOverview($merchant),
            'Subscription overview retrieved successfully.'
        );
    }

    public function catalog(): JsonResponse
    {
        $merchant = MerchantContext::get();

        return $this->success(
            $this->subscriptionService->getCatalog($merchant),
            'Subscription catalog retrieved successfully.'
        );
    }

    public function modules(): JsonResponse
    {
        $merchant = MerchantContext::get();

        return $this->success(
            $this->subscriptionService->getModuleEntitlements($merchant),
            'Module entitlements retrieved successfully.'
        );
    }

    public function requests(Request $request): JsonResponse
    {
        $merchant = MerchantContext::get();
        $status = $request->query('status');
        $items = $this->subscriptionService->listRequests(
            $merchant,
            is_string($status) && $status !== '' ? $status : null
        );

        return $this->success(
            SubscriptionChangeResource::collection($items),
            'Subscription requests retrieved successfully.'
        );
    }

    public function requestPlanChange(RequestPlanChangeRequest $request): JsonResponse
    {
        $merchant = MerchantContext::get();
        $user = $request->user('merchant');
        $validated = $request->validated();

        $change = $this->subscriptionService->requestPlanChange(
            $merchant,
            $user,
            (int) $validated['plan_id'],
            (string) $validated['billing_cycle'],
            $validated['notes'] ?? null,
        );

        return $this->created(
            new SubscriptionChangeResource($change),
            'Pengajuan perubahan paket berhasil dikirim dan menunggu persetujuan operator.'
        );
    }

    public function requestAddonChange(RequestAddonChangeRequest $request): JsonResponse
    {
        $merchant = MerchantContext::get();
        $user = $request->user('merchant');
        $validated = $request->validated();

        $change = $this->subscriptionService->requestAddonChange(
            $merchant,
            $user,
            (string) $validated['action'],
            (int) $validated['addon_id'],
            isset($validated['quantity']) ? (int) $validated['quantity'] : null,
            (string) $validated['billing_cycle'],
            $validated['notes'] ?? null,
        );

        return $this->created(
            new SubscriptionChangeResource($change),
            'Pengajuan add-on berhasil dikirim dan menunggu persetujuan operator.'
        );
    }

    public function requestIndustryPackageChange(RequestIndustryPackageChangeRequest $request): JsonResponse
    {
        $merchant = MerchantContext::get();
        $user = $request->user('merchant');
        $validated = $request->validated();

        $change = $this->subscriptionService->requestIndustryPackageChange(
            $merchant,
            $user,
            (string) $validated['action'],
            (int) $validated['industry_package_id'],
            (string) $validated['billing_cycle'],
            $validated['notes'] ?? null,
        );

        return $this->created(
            new SubscriptionChangeResource($change),
            'Pengajuan paket industri berhasil dikirim dan menunggu persetujuan operator.'
        );
    }

    public function cancelRequest(int $subscriptionChange): JsonResponse
    {
        $merchant = MerchantContext::get();
        $change = SubscriptionChange::query()
            ->where('merchant_id', $merchant->id)
            ->where('id', $subscriptionChange)
            ->first();

        if (! $change) {
            return $this->error('Pengajuan tidak ditemukan.', 404);
        }

        $cancelled = $this->subscriptionService->cancelRequest($merchant, $change);

        return $this->success(
            new SubscriptionChangeResource($cancelled),
            'Pengajuan berhasil dibatalkan.'
        );
    }
}
