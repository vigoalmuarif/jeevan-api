<?php

declare(strict_types=1);

namespace Modules\Product\Enums;

enum ProductImportMode: string
{
    case CreateOnly = 'create_only';
    case UpsertBySku = 'upsert_by_sku';

    public function label(): string
    {
        return match ($this) {
            self::CreateOnly => 'Tambah Produk Baru Saja',
            self::UpsertBySku => 'Tambah Baru & Perbarui via SKU',
        };
    }
}
