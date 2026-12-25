<?php

declare(strict_types=1);

namespace Modules\Product\Enums;

enum BundleType: string
{
    case Fixed = 'fixed';
    case Configurable = 'configurable';

    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'Paket Tetap',
            self::Configurable => 'Paket Pilihan (Combo)',
        };
    }
}
