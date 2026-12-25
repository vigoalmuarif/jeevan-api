<?php

declare(strict_types=1);

namespace Modules\Purchase\Contracts;

use Modules\Purchase\Models\PurchaseOrder;

/**
 * Kontrak decoupling agar modul Purchase tidak bergantung langsung ke modul ExtPurchaseRequest.
 */
interface PurchaseOrderRequestLinkResolver
{
    public function hasLinks(PurchaseOrder $order): bool;

    /**
     * @return list<array{id: int, document_number: string, request_date: ?string}>
     */
    public function getLinkedRequestsForOrder(PurchaseOrder $order): array;
}
