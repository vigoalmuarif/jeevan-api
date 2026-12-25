<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

enum StockOpnameItemCountStatus: string
{
    case Pending = 'pending';
    case Counted = 'counted';
    case NeedsRecount = 'needs_recount';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Belum Dihitung',
            self::Counted => 'Sudah Dihitung',
            self::NeedsRecount => 'Perlu Hitung Ulang',
        };
    }
}
