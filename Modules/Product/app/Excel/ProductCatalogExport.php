<?php

declare(strict_types=1);

namespace Modules\Product\Excel;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Modules\Product\Excel\Sheets\AdditionalUnitsSheetExport;
use Modules\Product\Excel\Sheets\OpeningStockSheetExport;
use Modules\Product\Excel\Sheets\ProductsSheetExport;
use Modules\Product\Excel\Sheets\ReferenceGuideSheetExport;
use Modules\Product\Excel\Sheets\SpecialPricesSheetExport;

class ProductCatalogExport implements Export, WithMultipleSheets
{
    /**
     * @param  array<int, array<int, mixed>>  $productRows
     * @param  array<int, array<int, mixed>>  $additionalUnitRows
     * @param  array<int, array<int, mixed>>  $specialPriceRows
     * @param  array<string, mixed>  $references
     */
    public function __construct(
        private readonly array $productRows,
        private readonly array $additionalUnitRows,
        private readonly array $specialPriceRows,
        private readonly array $references,
    ) {}

    public function sheets(): array
    {
        return [
            new ProductsSheetExport(customRows: $this->productRows),
            new AdditionalUnitsSheetExport(customRows: $this->additionalUnitRows),
            new SpecialPricesSheetExport(customRows: $this->specialPriceRows),
            // Sheet Stok Awal sengaja dikosongkan pada ekspor katalog agar re-import edit massal tidak menggandakan saldo awal
            new OpeningStockSheetExport(customRows: []),
            new ReferenceGuideSheetExport($this->references),
        ];
    }
}
