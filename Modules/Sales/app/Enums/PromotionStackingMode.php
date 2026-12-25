<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum PromotionStackingMode: string
{
    case Exclusive = 'exclusive';
    case Stackable = 'stackable';

    public function label(): string
    {
        return match ($this) {
            self::Exclusive => 'Eksklusif (Terbaik)',
            self::Stackable => 'Bisa Digabung',
        };
    }
}
