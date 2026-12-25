<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Support\InventorySettings;

/**
 * Titik tunggal pembacaan pengaturan modul Inventori dari merchant metadata.
 *
 * Key (notasi titik pada `merchants.metadata`):
 *   inventory.allow_negative_stock           bool, default false
 *   inventory.block_expired_sale             bool, default false
 *   inventory.expiry_critical_days           int >= 1, default 7
 *   inventory.expiry_warning_days            int >= critical, default 30
 *   inventory.request_separate_approver      bool, default false (Maker-Checker Permintaan Stok)
 *   inventory.transfer_require_request_from_dc bool, default false (Transfer dari DC wajib via Permintaan Stok)
 */
class InventorySettingsResolver
{
    private const DEFAULTS = [
        'inventory.allow_negative_stock' => false,
        'inventory.block_expired_sale' => false,
        'inventory.expiry_critical_days' => 7,
        'inventory.expiry_warning_days' => 30,
        'inventory.request_separate_approver' => false,
        'inventory.transfer_require_request_from_dc' => false,
    ];

    public function get(): InventorySettings
    {
        $critical = max(1, (int) ($this->read('inventory.expiry_critical_days') ?? self::DEFAULTS['inventory.expiry_critical_days']));
        $warning = max($critical, (int) ($this->read('inventory.expiry_warning_days') ?? self::DEFAULTS['inventory.expiry_warning_days']));

        return new InventorySettings(
            allowNegativeStock: $this->bool($this->read('inventory.allow_negative_stock')),
            blockExpiredSale: $this->bool($this->read('inventory.block_expired_sale')),
            expiryCriticalDays: $critical,
            expiryWarningDays: $warning,
            requestSeparateApprover: $this->bool($this->read('inventory.request_separate_approver')),
            transferRequireRequestFromDc: $this->bool($this->read('inventory.transfer_require_request_from_dc')),
        );
    }

    private function read(string $key): mixed
    {
        return $this->value($key) ?? self::DEFAULTS[$key];
    }

    protected function value(string $key): mixed
    {
        return data_get(MerchantContext::get()?->metadata ?? [], $key);
    }

    private function bool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
