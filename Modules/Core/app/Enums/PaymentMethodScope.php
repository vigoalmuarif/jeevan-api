<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum PaymentMethodScope: string
{
    case Sales = 'sales';
    case Purchase = 'purchase';
    case Both = 'both';

    public function label(): string
    {
        return match ($this) {
            self::Sales => 'Penjualan',
            self::Purchase => 'Pembelian',
            self::Both => 'Penjualan & Pembelian',
        };
    }
}
