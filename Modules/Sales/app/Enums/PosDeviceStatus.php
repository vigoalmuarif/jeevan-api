<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum PosDeviceStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Suspended = 'suspended';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu Aktivasi',
            self::Active => 'Aktif',
            self::Suspended => 'Ditangguhkan',
            self::Revoked => 'Dicabut',
        };
    }

    public function consumesQuota(): bool
    {
        return in_array($this, [self::Pending, self::Active, self::Suspended], true);
    }

    /**
     * @return array<int, string>
     */
    public static function quotaStatuses(): array
    {
        return [
            self::Pending->value,
            self::Active->value,
            self::Suspended->value,
        ];
    }
}
