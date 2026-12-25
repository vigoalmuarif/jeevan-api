<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

readonly class InventorySettings
{
    public function __construct(
        public bool $allowNegativeStock,
        public bool $blockExpiredSale,
        public int $expiryCriticalDays,
        public int $expiryWarningDays,
        public bool $requestSeparateApprover,
        public bool $transferRequireRequestFromDc,
    ) {}
}
