<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Modules\Purchase\Contracts\PurchaseOrderRequestLinkResolver;
use Modules\Purchase\Models\PurchaseOrder;

class NullPurchaseOrderRequestLinkResolver implements PurchaseOrderRequestLinkResolver
{
    public function hasLinks(PurchaseOrder $order): bool
    {
        return false;
    }

    public function getLinkedRequestsForOrder(PurchaseOrder $order): array
    {
        return [];
    }
}
