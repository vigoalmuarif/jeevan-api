<?php

declare(strict_types=1);

namespace Modules\Merchant\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Services\MerchantSubscriptionService;

class ModuleController extends BaseController
{
    public function __construct(
        private readonly MerchantSubscriptionService $subscriptionService
    ) {}

    public function index(): JsonResponse
    {
        $merchant = MerchantContext::get();

        return $this->success(
            $this->subscriptionService->getModuleEntitlements($merchant),
            'Module entitlements retrieved successfully.'
        );
    }
}
