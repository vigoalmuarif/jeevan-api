<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

enum StockOpnameStatus: string
{
    case Draft = 'draft';
    case InProgress = 'in_progress';
    case InReview = 'in_review';
    case Posted = 'posted';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::InProgress => 'Sedang Dihitung',
            self::InReview => 'Menunggu Review',
            self::Posted => 'Diposting (Final)',
            self::Cancelled => 'Dibatalkan',
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    public function isCounting(): bool
    {
        return $this === self::InProgress;
    }

    public function canBeCancelled(): bool
    {
        return in_array($this, [self::Draft, self::InProgress, self::InReview], true);
    }
}
