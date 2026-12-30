<?php

declare(strict_types=1);

namespace Modules\Sales\Support;

use Modules\Sales\Models\PosDevice;

final class PosDeviceContext
{
    private static ?PosDevice $device = null;

    public static function set(?PosDevice $device): void
    {
        self::$device = $device;
    }

    public static function get(): ?PosDevice
    {
        return self::$device;
    }

    public static function id(): ?int
    {
        return self::$device ? (int) self::$device->id : null;
    }

    public static function branchId(): ?int
    {
        return self::$device ? (int) self::$device->branch_id : null;
    }

    public static function clear(): void
    {
        self::$device = null;
    }
}
