<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum PromotionTriggerMode: string
{
    case Automatic = 'automatic';
    case VoucherOnly = 'voucher_only';

    public function label(): string
    {
        return match ($this) {
            self::Automatic => 'Otomatis',
            self::VoucherOnly => 'Khusus Voucher',
        };
    }
}
