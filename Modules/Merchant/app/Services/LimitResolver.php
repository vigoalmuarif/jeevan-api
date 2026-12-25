<?php

namespace Modules\Merchant\Services;

use Illuminate\Support\Facades\Schema;
use Modules\Core\Abstracts\BaseService;
use Modules\Merchant\Models\Merchant;

class LimitResolver extends BaseService
{
    public function __construct(private AddonService $addonService) {}

    public function getEffectiveLimit(Merchant $merchant, string $limitKey): int
    {
        $plan = $merchant->activeSubscription?->plan;
        if (! $plan) {
            return -1;
        }

        $baseLimit = (int) $plan->getLimit($limitKey);

        if ($baseLimit === -1) {
            return -1; // unlimited, addon tidak relevan
        }

        $extra = (Schema::hasTable('merchant_addons') && Schema::hasTable('addons'))
            ? (int) $this->addonService->getExtraLimit($merchant, $limitKey)
            : 0;

        return $baseLimit + $extra;
    }
}
