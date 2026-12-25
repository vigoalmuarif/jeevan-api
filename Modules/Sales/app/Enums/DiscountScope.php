<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum DiscountScope: string
{
    case Item = 'item';
    case Order = 'order';
    case Both = 'both';

    public function label(): string
    {
        return match ($this) {
            self::Item => 'Per Item',
            self::Order => 'Per Nota',
            self::Both => 'Item & Nota',
        };
    }

    public function supportsItem(): bool
    {
        return $this === self::Item || $this === self::Both;
    }

    public function supportsOrder(): bool
    {
        return $this === self::Order || $this === self::Both;
    }
}
