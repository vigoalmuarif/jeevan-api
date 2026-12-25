<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum PromotionType: string
{
    case ItemDiscount = 'item_discount';
    case OrderDiscount = 'order_discount';
    case Bxgy = 'bxgy';
    case MixMatch = 'mix_match';

    public function label(): string
    {
        return match ($this) {
            self::ItemDiscount => 'Diskon Item / Kategori',
            self::OrderDiscount => 'Diskon Minimal Belanja',
            self::Bxgy => 'Buy X Get Y (Beli Gratis)',
            self::MixMatch => 'Mix & Match (Harga Paket)',
        };
    }

    public function isLineLevel(): bool
    {
        return $this !== self::OrderDiscount;
    }
}
