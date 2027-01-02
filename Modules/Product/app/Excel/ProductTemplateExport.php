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

class ProductTemplateExport implements Export, WithMultipleSheets
{
    /**
     * @param  array<string, mixed>  $references
     */
    public function __construct(
        private readonly array $references,
    ) {}

    public function sheets(): array
    {
        $firstUnitCode = $this->references['units'][0]['code'] ?? 'PCS';
        $secondUnitCode = $this->references['units'][1]['code'] ?? 'BOX';
        $firstCategoryCode = $this->references['categories'][0]['code'] ?? '';
        $firstBrandName = $this->references['brands'][0]['name'] ?? '';
        $firstPriceListCode = $this->references['price_lists'][0]['code'] ?? '';
        $firstBranchCode = $this->references['branches'][0]['code'] ?? '';
        $firstWarehouseCode = $this->references['warehouses'][0]['code'] ?? '';

        return [
            new ProductsSheetExport(
                sampleUnitCode: $firstUnitCode,
                sampleCategoryCode: $firstCategoryCode,
                sampleBrandName: $firstBrandName,
            ),
            new AdditionalUnitsSheetExport(
                sampleUnitCode: $secondUnitCode,
            ),
            new SpecialPricesSheetExport(
                sampleUnitCode: $firstUnitCode,
                samplePriceListCode: $firstPriceListCode,
                sampleBranchCode: $firstBranchCode,
            ),
            new OpeningStockSheetExport(
                sampleUnitCode: $firstUnitCode,
                sampleWarehouseCode: $firstWarehouseCode,
            ),
            new ReferenceGuideSheetExport($this->references),
        ];
    }
}
