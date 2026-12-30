<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum TableWaitlistStatus: string
{
    case Waiting = 'waiting';
    case Notified = 'notified';
    case Seated = 'seated';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Menunggu',
            self::Notified => 'Dipanggil',
            self::Seated => 'Sudah Duduk',
            self::Cancelled => 'Dibatalkan',
            self::NoShow => 'Tidak Hadir',
        };
    }
}
