<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum VoucherCodeStatus: string
{
    case Available = 'available';
    case Redeemed = 'redeemed';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Available => 'Tersedia',
            self::Redeemed => 'Terpakai',
            self::Voided => 'Dinonaktifkan',
        };
    }
}
