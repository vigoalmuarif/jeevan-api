<?php

declare(strict_types=1);

namespace Modules\Core\Services\AccountingExport;

interface AccountingCsvFormatterInterface
{
    public function preset(): string;

    public function label(): string;

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $meta
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    public function format(string $dataset, array $rows, array $meta = []): array;
}
