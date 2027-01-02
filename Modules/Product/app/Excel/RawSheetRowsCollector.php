<?php

declare(strict_types=1);

namespace Modules\Product\Excel;

use Maatwebsite\Excel\Concerns\ToArray;

final class RawSheetRowsCollector implements ToArray
{
    /** @var array<int, array<int|string, mixed>> */
    public array $rows = [];

    public function array(array $array): void
    {
        $this->rows = $array;
    }
}
