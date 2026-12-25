<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum ReasonCategory: string
{
    case StockAdjustment = 'stock_adjustment';
    case StockWriteOff = 'stock_write_off';
    case SalesVoid = 'sales_void';
    case SalesReturn = 'sales_return';
    case PurchaseReturn = 'purchase_return';
    case DiscountOverride = 'discount_override';

    public function label(): string
    {
        return match ($this) {
            self::StockAdjustment => 'Penyesuaian Stok',
            self::StockWriteOff => 'Pemusnahan / Write-Off',
            self::SalesVoid => 'Void / Batal Penjualan',
            self::SalesReturn => 'Retur Penjualan',
            self::PurchaseReturn => 'Retur Pembelian',
            self::DiscountOverride => 'Diskon / Override Harga',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }
}
