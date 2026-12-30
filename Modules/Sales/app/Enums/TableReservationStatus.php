<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum TableReservationStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Seated = 'seated';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu Konfirmasi',
            self::Confirmed => 'Terkonfirmasi',
            self::Seated => 'Sudah Duduk',
            self::Completed => 'Selesai',
            self::Cancelled => 'Dibatalkan',
            self::NoShow => 'Tidak Hadir (No-Show)',
        };
    }

    public function isBlockingTable(): bool
    {
        return in_array($this, [self::Pending, self::Confirmed, self::Seated], true);
    }

    /**
     * @return array<int, string>
     */
    public static function blockingValues(): array
    {
        return [self::Pending->value, self::Confirmed->value, self::Seated->value];
    }
}
