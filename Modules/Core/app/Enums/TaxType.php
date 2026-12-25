<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum TaxType: string
{
    case Exclusive = 'exclusive';
    case Inclusive = 'inclusive';

    public function label(): string
    {
        return match ($this) {
            self::Exclusive => 'Eksklusif (Ditambahkan)',
            self::Inclusive => 'Inklusif (Termasuk Harga)',
        };
    }
}
