<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

enum StockOpnameType: string
{
    case Full = 'full';
    case Cycle = 'cycle';
    case Partial = 'partial';
    case Expiry = 'expiry';

    public function label(): string
    {
        return match ($this) {
            self::Full => 'Full Opname (Semua Stok)',
            self::Cycle => 'Cycle Count (Per Kategori / Jenis)',
            self::Partial => 'Spot Check (Produk Pilihan)',
            self::Expiry => 'Khusus Produk Ber-Batch / Expired',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Full => 'Memuat seluruh produk berstok aktif pada lokasi terpilih.',
            self::Cycle => 'Menghitung bertahap per kategori atau jenis produk tanpa menutup toko.',
            self::Partial => 'Memilih atau memindai produk tertentu secara cepat.',
            self::Expiry => 'Fokus produk yang melacak tanggal kedaluwarsa & batch aktif.',
        };
    }
}
