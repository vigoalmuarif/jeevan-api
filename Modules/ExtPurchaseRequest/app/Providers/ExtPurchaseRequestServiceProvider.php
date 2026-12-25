<?php

declare(strict_types=1);

namespace Modules\ExtPurchaseRequest\Providers;

use Modules\ExtPurchaseRequest\Services\PurchaseRequestOrderLinker;
use Modules\Purchase\Contracts\PurchaseOrderRequestLinkResolver;
use Nwidart\Modules\Support\ModuleServiceProvider;

class ExtPurchaseRequestServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'ExtPurchaseRequest';

    protected string $nameLower = 'ext-purchase-request';

    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->app->bind(
            PurchaseOrderRequestLinkResolver::class,
            PurchaseRequestOrderLinker::class,
        );
    }
}
