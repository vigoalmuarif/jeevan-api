<?php

declare(strict_types=1);

namespace Modules\Merchant\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Abstracts\BaseService;
use Modules\Merchant\Models\Addon;
use Modules\Merchant\Models\IndustryPackage;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\MerchantAddon;
use Modules\Merchant\Models\MerchantIndustryPackage;
use Modules\Merchant\Models\MerchantModule;
use Modules\Merchant\Models\Module;
use Modules\Merchant\Models\Plan;
use Modules\Merchant\Models\SubscriptionChange;
use Modules\User\Models\User;

class MerchantSubscriptionService extends BaseService
{
    public function __construct(
        private readonly PricingService $pricingService,
        private readonly SubscriptionUsageService $usageService,
        private readonly ModuleEntitlementService $entitlementService,
    ) {}

    /**
     * Complete subscription & entitlement overview for the merchant.
     */
    public function getOverview(Merchant $merchant): array
    {
        $subscription = $merchant->activeSubscription()->with('plan')->first();
        $billingSummary = $this->pricingService->calculateBillingFromSnapshot($merchant);
        $usage = $this->usageService->getUsageSummary($merchant);
        $modules = $this->getModuleEntitlements($merchant);

        $activePackages = $merchant->industryPackages()
            ->wherePivot('is_active', true)
            ->get()
            ->map(fn (IndustryPackage $pkg) => [
                'id' => $pkg->id,
                'code' => $pkg->code,
                'name' => $pkg->name,
                'description' => $pkg->description,
                'billing_cycle' => $pkg->pivot->billing_cycle_snapshot,
                'price_snapshot' => (float) ($pkg->pivot->price_snapshot ?? 0),
                'currency' => $pkg->pivot->currency_snapshot ?? 'IDR',
                'activated_at' => $pkg->pivot->activated_at,
            ])
            ->values()
            ->all();

        $activeAddons = $merchant->addons()
            ->wherePivot('is_active', true)
            ->get()
            ->map(fn (Addon $addon) => [
                'id' => $addon->id,
                'code' => $addon->code,
                'name' => $addon->name,
                'type' => $addon->type,
                'target_limit_key' => $addon->target_limit_key,
                'bundle_quantity' => $addon->bundle_quantity,
                'quantity' => (int) ($addon->pivot->quantity ?? 1),
                'billing_cycle' => $addon->pivot->billing_cycle_snapshot,
                'price_snapshot' => (float) ($addon->pivot->price_snapshot ?? 0),
                'subtotal' => (float) (($addon->pivot->price_snapshot ?? 0) * ($addon->pivot->quantity ?? 1)),
                'currency' => $addon->pivot->currency_snapshot ?? 'IDR',
                'activated_at' => $addon->pivot->activated_at,
            ])
            ->values()
            ->all();

        $pendingCount = SubscriptionChange::query()
            ->where('merchant_id', $merchant->id)
            ->where('status', SubscriptionChange::STATUS_PENDING)
            ->count();

        $entitledCount = count(array_filter($modules, fn (array $m) => $m['is_entitled']));

        $liveCatalogPrice = $subscription && $subscription->plan
            ? $subscription->plan->currentPrice($subscription->billing_cycle ?? 'monthly')
            : null;
        $snapshotPrice = $subscription ? (float) ($subscription->base_price_snapshot ?? 0) : 0.0;
        $catalogPriceValue = $liveCatalogPrice ? (float) $liveCatalogPrice->price : null;
        $isGrandfathered = $subscription !== null
            && $subscription->base_price_snapshot !== null
            && $catalogPriceValue !== null
            && $snapshotPrice > 0
            && abs($catalogPriceValue - $snapshotPrice) > 0.009;

        return [
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'status' => $subscription->status,
                'access_mode' => $subscription->accessMode(),
                'billing_cycle' => $subscription->billing_cycle,
                'base_price_snapshot' => $snapshotPrice,
                'current_catalog_price' => $catalogPriceValue,
                'is_grandfathered' => $isGrandfathered,
                'currency' => $subscription->currency_snapshot ?? ($merchant->currency ?? 'IDR'),
                'current_period_start' => $subscription->current_period_start?->toIso8601String(),
                'current_period_end' => $subscription->current_period_end?->toIso8601String(),
                'grace_period_ends_at' => $subscription->gracePeriodEndsAt()?->toIso8601String(),
                'days_remaining' => $subscription->daysRemaining(),
                'is_trial' => $subscription->isTrial(),
                'is_expired' => $subscription->isExpired(),
                'is_in_grace_period' => $subscription->isInGracePeriod(),
                'is_read_only' => $subscription->isReadOnly(),
                'plan' => $subscription->plan ? [
                    'id' => $subscription->plan->id,
                    'code' => $subscription->plan->code,
                    'name' => $subscription->plan->name,
                    'description' => $subscription->plan->description,
                    'sort_order' => (int) ($subscription->plan->sort_order ?? 0),
                ] : null,
            ] : null,
            'billing_summary' => $billingSummary,
            'usage' => $usage,
            'active_industry_packages' => $activePackages,
            'active_addons' => $activeAddons,
            'modules_summary' => [
                'entitled_count' => $entitledCount,
                'total_count' => count($modules),
            ],
            'pending_requests_count' => $pendingCount,
        ];
    }

    /**
     * Public plans, industry packages, and add-ons catalog with live prices.
     */
    public function getCatalog(Merchant $merchant): array
    {
        $plans = Plan::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->with(['limits', 'includedModules:id,code,name,category'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (Plan $plan) {
                $monthly = $plan->currentPrice('monthly');
                $yearly = $plan->currentPrice('yearly');

                $limits = [];
                foreach ($plan->limits as $limit) {
                    $limits[$limit->limit_key] = (int) $limit->limit_value;
                }

                return [
                    'id' => $plan->id,
                    'code' => $plan->code,
                    'name' => $plan->name,
                    'description' => $plan->description,
                    'sort_order' => (int) ($plan->sort_order ?? 0),
                    'prices' => [
                        'monthly' => $monthly ? [
                            'price' => (float) $monthly->price,
                            'currency' => $monthly->currency,
                        ] : null,
                        'yearly' => $yearly ? [
                            'price' => (float) $yearly->price,
                            'currency' => $yearly->currency,
                        ] : null,
                    ],
                    'limits' => $limits,
                    'modules' => $plan->includedModules->map(fn (Module $m) => [
                        'id' => $m->id,
                        'code' => $m->code,
                        'name' => $m->name,
                        'category' => $m->category,
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();

        $packages = IndustryPackage::query()
            ->where('is_active', true)
            ->with(['modules:id,code,name,category'])
            ->orderBy('id')
            ->get()
            ->map(function (IndustryPackage $pkg) {
                $monthly = $pkg->currentPrice('monthly');
                $yearly = $pkg->currentPrice('yearly');

                return [
                    'id' => $pkg->id,
                    'code' => $pkg->code,
                    'name' => $pkg->name,
                    'description' => $pkg->description,
                    'prices' => [
                        'monthly' => $monthly ? [
                            'price' => (float) $monthly->price,
                            'currency' => $monthly->currency,
                        ] : null,
                        'yearly' => $yearly ? [
                            'price' => (float) $yearly->price,
                            'currency' => $yearly->currency,
                        ] : null,
                    ],
                    'modules' => $pkg->modules->map(fn (Module $m) => [
                        'id' => $m->id,
                        'code' => $m->code,
                        'name' => $m->name,
                        'category' => $m->category,
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();

        $addons = Addon::query()
            ->where('is_active', true)
            ->with(['module:id,code,name'])
            ->orderBy('id')
            ->get()
            ->map(function (Addon $addon) {
                $monthly = $addon->currentPrice('monthly');
                $yearly = $addon->currentPrice('yearly');

                return [
                    'id' => $addon->id,
                    'code' => $addon->code,
                    'name' => $addon->name,
                    'description' => $addon->description,
                    'type' => $addon->type,
                    'target_limit_key' => $addon->target_limit_key,
                    'bundle_quantity' => $addon->bundle_quantity,
                    'module' => $addon->module ? [
                        'id' => $addon->module->id,
                        'code' => $addon->module->code,
                        'name' => $addon->module->name,
                    ] : null,
                    'prices' => [
                        'monthly' => $monthly ? [
                            'price' => (float) $monthly->price,
                            'currency' => $monthly->currency,
                        ] : null,
                        'yearly' => $yearly ? [
                            'price' => (float) $yearly->price,
                            'currency' => $yearly->currency,
                        ] : null,
                    ],
                ];
            })
            ->values()
            ->all();

        return [
            'plans' => $plans,
            'industry_packages' => $packages,
            'addons' => $addons,
        ];
    }

    /**
     * Full module entitlement matrix for the merchant (DEC-04).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getModuleEntitlements(Merchant $merchant): array
    {
        $entitledCodes = $this->entitlementService->getEntitledModuleCodes($merchant);
        $entitledLookup = array_flip($entitledCodes);

        $merchantModules = DB::table('merchant_modules')
            ->where('merchant_id', $merchant->id)
            ->get(['module_id', 'is_active', 'source', 'activated_at'])
            ->keyBy('module_id');

        return Module::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(function (Module $module) use ($entitledLookup, $merchantModules) {
                $isEntitled = isset($entitledLookup[$module->code]);
                $mm = $merchantModules->get($module->id);
                $source = null;
                if ($isEntitled) {
                    $source = ($mm && (bool) $mm->is_active && ! empty($mm->source))
                        ? (string) $mm->source
                        : 'plan';
                }

                return [
                    'id' => $module->id,
                    'code' => $module->code,
                    'name' => $module->name,
                    'category' => $module->category ?? ($module->type ?? 'business'),
                    'description' => $module->description,
                    'is_entitled' => $isEntitled,
                    'source' => $source,
                    'activated_at' => $mm?->activated_at,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * List pending & historical subscription change requests for the merchant.
     */
    public function listRequests(Merchant $merchant, ?string $status = null): Collection
    {
        return SubscriptionChange::query()
            ->where('merchant_id', $merchant->id)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->with(['fromPlan:id,code,name', 'toPlan:id,code,name', 'addon:id,code,name,type', 'industryPackage:id,code,name', 'requester:id,name'])
            ->latest('id')
            ->get();
    }

    /**
     * Submit a pending plan / billing cycle change request.
     * Downgrade over-limit is NEVER blocked; overage warnings are stored in metadata.
     */
    public function requestPlanChange(
        Merchant $merchant,
        User $user,
        int $toPlanId,
        string $billingCycle,
        ?string $notes = null,
    ): SubscriptionChange {
        return DB::transaction(function () use ($merchant, $user, $toPlanId, $billingCycle, $notes) {
            $subscription = $merchant->activeSubscription()->with('plan')->first();
            if (! $subscription) {
                throw ValidationException::withMessages([
                    'subscription' => ['Merchant belum memiliki langganan aktif.'],
                ]);
            }

            $targetPlan = Plan::query()
                ->where('id', $toPlanId)
                ->where('is_active', true)
                ->where('is_public', true)
                ->first();

            if (! $targetPlan) {
                throw ValidationException::withMessages([
                    'plan_id' => ['Paket tujuan tidak ditemukan atau tidak tersedia.'],
                ]);
            }

            if ((int) $subscription->plan_id === (int) $targetPlan->id && $subscription->billing_cycle === $billingCycle) {
                throw ValidationException::withMessages([
                    'plan_id' => ['Paket dan siklus tagihan sudah sama dengan langganan aktif saat ini.'],
                ]);
            }

            $hasPendingPlanChange = SubscriptionChange::query()
                ->where('merchant_id', $merchant->id)
                ->where('request_type', SubscriptionChange::TYPE_PLAN_CHANGE)
                ->where('status', SubscriptionChange::STATUS_PENDING)
                ->exists();

            if ($hasPendingPlanChange) {
                throw ValidationException::withMessages([
                    'plan_id' => ['Masih ada pengajuan perubahan paket yang sedang menunggu persetujuan. Batalkan pengajuan sebelumnya terlebih dahulu.'],
                ]);
            }

            $targetPrice = $targetPlan->currentPrice($billingCycle);
            $estimatedPrice = (float) ($targetPrice?->price ?? 0);
            $currency = $targetPrice?->currency ?? ($merchant->currency ?? 'IDR');

            $currentPrice = $subscription->plan?->currentPrice($billingCycle);
            $currentSort = (int) ($subscription->plan?->sort_order ?? 0);
            $targetSort = (int) ($targetPlan->sort_order ?? 0);
            $isDowngrade = $targetSort < $currentSort
                || ($targetSort === $currentSort && $currentPrice && $estimatedPrice < (float) $currentPrice->price);
            $changeType = $isDowngrade ? 'downgrade' : 'upgrade';

            $overageWarnings = $isDowngrade
                ? $this->usageService->checkTargetPlanCompatibility($merchant, $targetPlan)
                : [];

            $change = new SubscriptionChange([
                'subscription_id' => $subscription->id,
                'request_type' => SubscriptionChange::TYPE_PLAN_CHANGE,
                'from_plan_id' => $subscription->plan_id,
                'to_plan_id' => $targetPlan->id,
                'change_type' => $changeType,
                'billing_cycle' => $billingCycle,
                'estimated_price' => $estimatedPrice,
                'currency' => $currency,
                'status' => SubscriptionChange::STATUS_PENDING,
                'effective_at' => $isDowngrade ? ($subscription->current_period_end ?? now()) : now(),
                'requested_by' => $user->id,
                'notes' => $notes,
                'metadata' => ! empty($overageWarnings)
                    ? ['overage_warnings' => $overageWarnings]
                    : null,
            ]);
            $change->merchant_id = $merchant->id;
            $change->save();

            return $change->load(['fromPlan:id,code,name', 'toPlan:id,code,name', 'requester:id,name']);
        });
    }

    /**
     * Submit a pending add-on purchase or deactivation request.
     */
    public function requestAddonChange(
        Merchant $merchant,
        User $user,
        string $action,
        int $addonId,
        ?int $quantity,
        string $billingCycle,
        ?string $notes = null,
    ): SubscriptionChange {
        return DB::transaction(function () use ($merchant, $user, $action, $addonId, $quantity, $billingCycle, $notes) {
            if (! in_array($action, [SubscriptionChange::TYPE_ADDON_PURCHASE, SubscriptionChange::TYPE_ADDON_DEACTIVATE], true)) {
                throw ValidationException::withMessages([
                    'action' => ['Tipe pengajuan add-on tidak valid.'],
                ]);
            }

            $subscription = $merchant->activeSubscription()->with('plan')->first();
            if (! $subscription) {
                throw ValidationException::withMessages([
                    'subscription' => ['Merchant belum memiliki langganan aktif.'],
                ]);
            }

            $addon = Addon::query()->where('id', $addonId)->where('is_active', true)->first();
            if (! $addon) {
                throw ValidationException::withMessages([
                    'addon_id' => ['Add-on tidak ditemukan atau tidak aktif.'],
                ]);
            }

            $hasPending = SubscriptionChange::query()
                ->where('merchant_id', $merchant->id)
                ->where('addon_id', $addon->id)
                ->where('status', SubscriptionChange::STATUS_PENDING)
                ->exists();

            if ($hasPending) {
                throw ValidationException::withMessages([
                    'addon_id' => ['Masih ada pengajuan pending untuk add-on ini.'],
                ]);
            }

            $isCurrentlyActive = MerchantAddon::query()
                ->where('merchant_id', $merchant->id)
                ->where('addon_id', $addon->id)
                ->where('is_active', true)
                ->exists();

            $resolvedQty = $addon->isModuleType() ? 1 : max(1, (int) ($quantity ?? 1));
            $estimatedPrice = 0.0;
            $currency = $merchant->currency ?? 'IDR';

            if ($action === SubscriptionChange::TYPE_ADDON_PURCHASE) {
                if ($addon->isModuleType()) {
                    if ($isCurrentlyActive) {
                        throw ValidationException::withMessages([
                            'addon_id' => ['Add-on modul ini sudah aktif pada merchant Anda.'],
                        ]);
                    }
                    if ($addon->module && $subscription->plan && $subscription->plan->includesModuleForFree($addon->module)) {
                        throw ValidationException::withMessages([
                            'addon_id' => ['Modul ini sudah termasuk gratis dalam paket aktif Anda.'],
                        ]);
                    }
                }

                $price = $addon->currentPrice($billingCycle);
                if (! $price) {
                    throw ValidationException::withMessages([
                        'billing_cycle' => ['Harga add-on tidak tersedia untuk siklus tagihan ini.'],
                    ]);
                }

                $estimatedPrice = (float) $price->price * $resolvedQty;
                $currency = $price->currency;
            } else {
                if (! $isCurrentlyActive) {
                    throw ValidationException::withMessages([
                        'addon_id' => ['Add-on ini belum aktif sehingga tidak dapat diajukan penonaktifan.'],
                    ]);
                }
            }

            $change = new SubscriptionChange([
                'subscription_id' => $subscription->id,
                'request_type' => $action,
                'billing_cycle' => $billingCycle,
                'addon_id' => $addon->id,
                'quantity' => $resolvedQty,
                'estimated_price' => $estimatedPrice,
                'currency' => $currency,
                'status' => SubscriptionChange::STATUS_PENDING,
                'effective_at' => now(),
                'requested_by' => $user->id,
                'notes' => $notes,
            ]);
            $change->merchant_id = $merchant->id;
            $change->save();

            return $change->load(['addon:id,code,name,type', 'requester:id,name']);
        });
    }

    /**
     * Submit a pending industry package subscribe or unsubscribe request.
     */
    public function requestIndustryPackageChange(
        Merchant $merchant,
        User $user,
        string $action,
        int $packageId,
        string $billingCycle,
        ?string $notes = null,
    ): SubscriptionChange {
        return DB::transaction(function () use ($merchant, $user, $action, $packageId, $billingCycle, $notes) {
            if (! in_array($action, [SubscriptionChange::TYPE_PACKAGE_SUBSCRIBE, SubscriptionChange::TYPE_PACKAGE_UNSUBSCRIBE], true)) {
                throw ValidationException::withMessages([
                    'action' => ['Tipe pengajuan paket industri tidak valid.'],
                ]);
            }

            $subscription = $merchant->activeSubscription()->first();
            if (! $subscription) {
                throw ValidationException::withMessages([
                    'subscription' => ['Merchant belum memiliki langganan aktif.'],
                ]);
            }

            $package = IndustryPackage::query()->where('id', $packageId)->where('is_active', true)->first();
            if (! $package) {
                throw ValidationException::withMessages([
                    'industry_package_id' => ['Paket industri tidak ditemukan atau tidak aktif.'],
                ]);
            }

            $hasPending = SubscriptionChange::query()
                ->where('merchant_id', $merchant->id)
                ->where('industry_package_id', $package->id)
                ->where('status', SubscriptionChange::STATUS_PENDING)
                ->exists();

            if ($hasPending) {
                throw ValidationException::withMessages([
                    'industry_package_id' => ['Masih ada pengajuan pending untuk paket industri ini.'],
                ]);
            }

            $isCurrentlyActive = MerchantIndustryPackage::query()
                ->where('merchant_id', $merchant->id)
                ->where('industry_package_id', $package->id)
                ->where('is_active', true)
                ->exists();

            $estimatedPrice = 0.0;
            $currency = $merchant->currency ?? 'IDR';

            if ($action === SubscriptionChange::TYPE_PACKAGE_SUBSCRIBE) {
                if ($isCurrentlyActive) {
                    throw ValidationException::withMessages([
                        'industry_package_id' => ['Paket industri ini sudah aktif pada merchant Anda.'],
                    ]);
                }

                $price = $package->currentPrice($billingCycle);
                $estimatedPrice = (float) ($price?->price ?? 0);
                $currency = $price?->currency ?? $currency;
            } else {
                if (! $isCurrentlyActive) {
                    throw ValidationException::withMessages([
                        'industry_package_id' => ['Paket industri ini belum aktif sehingga tidak dapat diajukan berhenti berlangganan.'],
                    ]);
                }
            }

            $change = new SubscriptionChange([
                'subscription_id' => $subscription->id,
                'request_type' => $action,
                'billing_cycle' => $billingCycle,
                'industry_package_id' => $package->id,
                'estimated_price' => $estimatedPrice,
                'currency' => $currency,
                'status' => SubscriptionChange::STATUS_PENDING,
                'effective_at' => now(),
                'requested_by' => $user->id,
                'notes' => $notes,
            ]);
            $change->merchant_id = $merchant->id;
            $change->save();

            return $change->load(['industryPackage:id,code,name', 'requester:id,name']);
        });
    }

    /**
     * Cancel a pending subscription change request owned by the merchant.
     */
    public function cancelRequest(Merchant $merchant, SubscriptionChange $change): SubscriptionChange
    {
        if ((int) $change->merchant_id !== (int) $merchant->id) {
            abort(404, 'Pengajuan tidak ditemukan.');
        }

        if (! $change->isPending()) {
            throw ValidationException::withMessages([
                'status' => ['Hanya pengajuan berstatus pending yang dapat dibatalkan.'],
            ]);
        }

        $change->update([
            'status' => SubscriptionChange::STATUS_CANCELLED,
        ]);

        return $change->fresh(['fromPlan:id,code,name', 'toPlan:id,code,name', 'addon:id,code,name,type', 'industryPackage:id,code,name', 'requester:id,name']);
    }

    /**
     * Aktivasi module business/addon untuk merchant — snapshot harga saat ini
     */
    public function activateModule(Merchant $merchant, Module $module, string $billingCycle = 'monthly'): MerchantModule
    {
        $plan = $merchant->activeSubscription->plan;

        if ($plan->includesModuleForFree($module)) {
            $record = MerchantModule::updateOrCreate(
                ['merchant_id' => $merchant->id, 'module_id' => $module->id],
                [
                    'is_active' => true,
                    'source' => 'plan',
                    'activated_at' => now(),
                    'deactivated_at' => null,
                ]
            );
            $this->entitlementService->clearCache($merchant);

            return $record;
        }

        $price = $module->currentPrice($billingCycle);

        if (! $price) {
            throw new \RuntimeException("Module {$module->code} tidak memiliki harga aktif untuk {$billingCycle}");
        }

        $record = MerchantModule::updateOrCreate(
            ['merchant_id' => $merchant->id, 'module_id' => $module->id],
            [
                'is_active' => true,
                'source' => 'addon',
                'activated_at' => now(),
                'deactivated_at' => null,
            ]
        );
        $this->entitlementService->clearCache($merchant);

        return $record;
    }

    /**
     * Hitung total billing aktual berdasarkan snapshot (untuk invoice — TIDAK pakai harga live)
     */
    public function calculateBillingFromSnapshot(Merchant $merchant): array
    {
        return $this->pricingService->calculateBillingFromSnapshot($merchant);
    }
}
