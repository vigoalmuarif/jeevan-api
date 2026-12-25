<?php

declare(strict_types=1);

namespace Modules\Product\Enums;

enum BundlePricingMode: string
{
    case FixedPrice = 'fixed_price';
    case SumMinusDiscount = 'sum_minus_discount';

    public function label(): string
    {
        return match ($this) {
            self::FixedPrice => 'Harga Paket Tetap',
            self::SumMinusDiscount => 'Diskon dari Total Komponen',
        };
    }
}
