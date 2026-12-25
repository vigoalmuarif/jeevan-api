<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

enum StockOpnameReconciliationMode: string
{
    case DeltaFromCountTime = 'delta_from_count_time';
    case AbsoluteToCurrent = 'absolute_to_current';

    public function label(): string
    {
        return match ($this) {
            self::DeltaFromCountTime => 'Toko Tetap Buka (Cut-Off Delta Saat Hitung)',
            self::AbsoluteToCurrent => 'Tutup Toko / After-Hours (Absolut)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::DeltaFromCountTime => 'Penjualan POS setelah barang dihitung tetap aman; hanya selisih saat hitung yang diposting.',
            self::AbsoluteToCurrent => 'Saldo akhir dipaksa sama persis dengan hitungan fisik (cocok saat tidak ada transaksi).',
        };
    }
}
