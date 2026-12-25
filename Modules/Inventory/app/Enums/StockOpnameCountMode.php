<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

enum StockOpnameCountMode: string
{
    case Blind = 'blind';
    case Guided = 'guided';

    public function label(): string
    {
        return match ($this) {
            self::Blind => 'Blind Count (Stok Sistem Tersembunyi)',
            self::Guided => 'Guided Count (Stok Sistem Ditampilkan)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Blind => 'Petugas menghitung murni fisik tanpa melihat saldo sistem agar audit objektif.',
            self::Guided => 'Saldo sistem ditampilkan saat menghitung untuk verifikasi cepat.',
        };
    }
}
