<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum PosCustomerDisplayStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu Pairing',
            self::Active => 'Terhubung',
            self::Revoked => 'Diputuskan',
        };
    }
}
