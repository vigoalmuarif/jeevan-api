<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum VoucherRedemptionStatus: string
{
    case Redeemed = 'redeemed';
    case Restored = 'restored';

    public function label(): string
    {
        return match ($this) {
            self::Redeemed => 'Terpakai',
            self::Restored => 'Dikembalikan (Void)',
        };
    }
}
