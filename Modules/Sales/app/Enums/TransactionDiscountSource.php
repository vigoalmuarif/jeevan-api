<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum TransactionDiscountSource: string
{
    case ManualAdHoc = 'manual_ad_hoc';
    case ManualPreset = 'manual_preset';
    case Promotion = 'promotion';
    case Voucher = 'voucher';
    case Bundle = 'bundle';

    public function label(): string
    {
        return match ($this) {
            self::ManualAdHoc => 'Diskon Manual',
            self::ManualPreset => 'Preset Diskon',
            self::Promotion => 'Promo Otomatis',
            self::Voucher => 'Voucher / Kupon',
            self::Bundle => 'Paket / Combo',
        };
    }
}
