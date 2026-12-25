<?php

declare(strict_types=1);

namespace Modules\Sales\Enums;

enum VoucherCodeType: string
{
    case PublicSingle = 'public_single';
    case UniqueBatch = 'unique_batch';

    public function label(): string
    {
        return match ($this) {
            self::PublicSingle => 'Kode Umum',
            self::UniqueBatch => 'Kode Unik Massal',
        };
    }
}
