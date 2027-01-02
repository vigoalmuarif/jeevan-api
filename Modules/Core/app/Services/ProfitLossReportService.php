<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Enums\CashCategoryClassification;
use Modules\Core\Enums\CashTransactionType;
use Modules\Core\Helpers\MerchantContext;
use Modules\User\Models\User;

class ProfitLossReportService
{
    /**
     * Hasilkan laporan Laba Rugi sederhana (Simple Profit & Loss) server-authoritative.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function generate(array $filters = []): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);

        $scope = $this->resolveBranchScope($merchantId, isset($filters['branch_id']) && $filters['branch_id'] !== '' ? (int) $filters['branch_id'] : null);
        $includeInventoryLoss = array_key_exists('include_inventory_loss', $filters)
            ? filter_var($filters['include_inventory_loss'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $period = $this->resolvePeriod($filters, $timezone);

        $current = $this->computeSnapshot(
            $merchantId,
            $scope['branch_ids'],
            $scope['include_unassigned'],
            $period['start_utc'],
            $period['end_utc'],
            $includeInventoryLoss,
        );

        $previous = $this->computeSnapshot(
            $merchantId,
            $scope['branch_ids'],
            $scope['include_unassigned'],
            $period['prev_start_utc'],
            $period['prev_end_utc'],
            $includeInventoryLoss,
        );

        $branchBreakdown = [];
        if ($scope['requested_branch_id'] === null && count($scope['branches']) > 1) {
            $branchBreakdown = $this->computeBranchBreakdown(
                $merchantId,
                $scope['branches'],
                $scope['include_unassigned'],
                $period['start_utc'],
                $period['end_utc'],
                $includeInventoryLoss,
            );
        }

        return [
            'period' => [
                'date_from' => $period['date_from'],
                'date_to' => $period['date_to'],
                'prev_date_from' => $period['prev_date_from'],
                'prev_date_to' => $period['prev_date_to'],
                'days' => $period['days'],
                'timezone' => $timezone,
            ],
            'filters' => [
                'branch_id' => $scope['requested_branch_id'],
                'include_inventory_loss' => $includeInventoryLoss,
            ],
            'branches' => $scope['branches'],
            'summary' => [
                'net_sales' => $current['revenue']['net_sales'],
                'gross_profit' => $current['gross_profit'],
                'gross_margin_pct' => $current['gross_margin_pct'],
                'other_income_total' => $current['other_income']['total'],
                'operating_expenses_total' => $current['operating_expenses']['total'],
                'inventory_loss_total' => $current['inventory_losses']['total'],
                'total_expenses' => round($current['operating_expenses']['total'] + $current['inventory_losses']['total'], 2),
                'net_profit' => $current['net_profit'],
                'net_margin_pct' => $current['net_margin_pct'],
                'tax_collected' => $current['revenue']['tax_collected'],
                'comparison' => [
                    'net_sales_pct' => $this->deltaPct($current['revenue']['net_sales'], $previous['revenue']['net_sales']),
                    'gross_profit_pct' => $this->deltaPct($current['gross_profit'], $previous['gross_profit']),
                    'operating_expenses_pct' => $this->deltaPct(
                        $current['operating_expenses']['total'] + $current['inventory_losses']['total'],
                        $previous['operating_expenses']['total'] + $previous['inventory_losses']['total'],
                    ),
                    'net_profit_pct' => $this->deltaPct($current['net_profit'], $previous['net_profit']),
                ],
            ],
            'revenue' => $current['revenue'],
            'cogs' => $current['cogs'],
            'gross_profit' => $current['gross_profit'],
            'gross_margin_pct' => $current['gross_margin_pct'],
            'other_income' => $current['other_income'],
            'operating_expenses' => $current['operating_expenses'],
            'inventory_losses' => $current['inventory_losses'],
            'net_profit' => $current['net_profit'],
            'net_margin_pct' => $current['net_margin_pct'],
            'non_operating_cash' => $current['non_operating_cash'],
            'branch_breakdown' => $branchBreakdown,
        ];
    }

    /**
     * Ekspor Laporan Laba Rugi ke CSV siap buka di Excel.
     *
     * @param  array<string, mixed>  $filters
     * @return array{filename: string, content: string}
     */
    public function exportCsv(array $filters = []): array
    {
        $report = $this->generate($filters);
        $lines = [
            'Bagian,Kode Akun,Pos / Kategori,Nominal (IDR)',
        ];

        $addRow = function (string $section, string $code, string $label, float $amount) use (&$lines): void {
            $lines[] = implode(',', [
                $this->csvSafe($section),
                $this->csvSafe($code),
                $this->csvSafe($label),
                $this->csvSafe(number_format($amount, 2, '.', '')),
            ]);
        };

        $addRow('PENDAPATAN', '4101', 'Penjualan Kotor (Pra-Pajak)', (float) $report['revenue']['gross_sales_excl_tax']);
        $addRow('PENDAPATAN', '4102', 'Retur Penjualan Bersih', -1 * (float) $report['revenue']['returns_net']);
        $addRow('PENDAPATAN', '', 'Total Penjualan Bersih', (float) $report['revenue']['net_sales']);

        $addRow('HPP', '5101', 'Harga Pokok Penjualan (COGS)', (float) $report['cogs']['net_cogs']);
        $addRow('LABA KOTOR', '', 'Laba Kotor (Gross Profit)', (float) $report['gross_profit']);

        foreach ($report['other_income']['items'] as $item) {
            $addRow('PENDAPATAN LAIN', (string) ($item['external_account_code'] ?? ''), (string) $item['category_name'], (float) $item['total']);
        }
        $addRow('PENDAPATAN LAIN', '', 'Total Pendapatan Lain-lain', (float) $report['other_income']['total']);

        foreach ($report['operating_expenses']['items'] as $item) {
            $addRow('BEBAN OPERASIONAL', (string) ($item['external_account_code'] ?? ''), (string) $item['category_name'], (float) $item['total']);
        }
        $addRow('BEBAN OPERASIONAL', '', 'Total Beban Operasional', (float) $report['operating_expenses']['total']);

        if ($report['filters']['include_inventory_loss']) {
            foreach ($report['inventory_losses']['items'] as $item) {
                $addRow('SELISIH STOK', '', (string) $item['label'], (float) $item['total']);
            }
            $addRow('SELISIH STOK', '', 'Total Beban Selisih Stok & Kedaluwarsa', (float) $report['inventory_losses']['total']);
        }

        $addRow('LABA BERSIH', '', 'Laba Bersih (Net Profit)', (float) $report['net_profit']);
        $addRow('INFO PAJAK', '2102', 'Pajak Penjualan Terkumpul (PPN/PB1 — Titipan Negara)', (float) $report['revenue']['tax_collected']);
        $addRow('INFO NON-OPERASIONAL', '', 'Kas Masuk Non-Operasional (Modal/Pinjaman)', (float) $report['non_operating_cash']['total_in']);
        $addRow('INFO NON-OPERASIONAL', '', 'Kas Keluar Non-Operasional (Prive/Aset/Cicilan)', (float) $report['non_operating_cash']['total_out']);

        $filename = sprintf(
            'laporan-laba-rugi-%s-sd-%s.csv',
            $report['period']['date_from'],
            $report['period']['date_to']
        );

        return [
            'filename' => $filename,
            'content' => "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n",
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<string, mixed>
     */
    private function computeSnapshot(
        int $merchantId,
        array $branchIds,
        bool $includeUnassigned,
        Carbon $startUtc,
        Carbon $endUtc,
        bool $includeInventoryLoss,
    ): array {
        $sales = $this->aggregateSales($merchantId, $branchIds, $startUtc, $endUtc);
        $returns = $this->aggregateReturns($merchantId, $branchIds, $startUtc, $endUtc);

        $grossSalesExclTax = $sales['gross_sales_excl_tax'];
        $returnsNet = $returns['net_refund'];
        $netSales = round($grossSalesExclTax - $returnsNet, 2);

        $netCogs = round($sales['total_cogs'] - $returns['net_cogs_reversed'], 2);
        $grossProfit = round($netSales - $netCogs, 2);
        $grossMarginPct = $netSales > 0 ? round(($grossProfit / $netSales) * 100, 1) : 0.0;

        $cashAgg = $this->aggregateCashFlows($merchantId, $branchIds, $includeUnassigned, $startUtc, $endUtc);

        $inventoryLosses = $includeInventoryLoss
            ? $this->aggregateInventoryLosses($merchantId, $branchIds, $includeUnassigned, $startUtc, $endUtc)
            : ['total' => 0.0, 'items' => []];

        $netProfit = round(
            $grossProfit
            + $cashAgg['other_income']['total']
            - $cashAgg['operating_expenses']['total']
            - $inventoryLosses['total'],
            2
        );
        $netMarginPct = $netSales > 0 ? round(($netProfit / $netSales) * 100, 1) : 0.0;

        return [
            'revenue' => [
                'subtotal' => $sales['subtotal'],
                'discounts_total' => $sales['discounts_total'],
                'service_charge_total' => $sales['service_charge_total'],
                'gross_sales_excl_tax' => $grossSalesExclTax,
                'returns_net' => $returnsNet,
                'net_sales' => $netSales,
                'tax_collected' => $sales['tax_collected'],
                'transaction_count' => $sales['transaction_count'],
            ],
            'cogs' => [
                'sales_cogs' => $sales['total_cogs'],
                'returns_cogs_reversed' => $returns['net_cogs_reversed'],
                'net_cogs' => $netCogs,
            ],
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $grossMarginPct,
            'other_income' => $cashAgg['other_income'],
            'operating_expenses' => $cashAgg['operating_expenses'],
            'inventory_losses' => $inventoryLosses,
            'non_operating_cash' => $cashAgg['non_operating'],
            'net_profit' => $netProfit,
            'net_margin_pct' => $netMarginPct,
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{subtotal: float, discounts_total: float, service_charge_total: float, tax_collected: float, gross_sales_excl_tax: float, total_cogs: float, transaction_count: int}
     */
    private function aggregateSales(int $merchantId, array $branchIds, Carbon $startUtc, Carbon $endUtc): array
    {
        if (empty($branchIds) || ! Schema::hasTable('sales_transactions')) {
            return [
                'subtotal' => 0.0,
                'discounts_total' => 0.0,
                'service_charge_total' => 0.0,
                'tax_collected' => 0.0,
                'gross_sales_excl_tax' => 0.0,
                'total_cogs' => 0.0,
                'transaction_count' => 0,
            ];
        }

        $hasServiceCharge = Schema::hasColumn('sales_transactions', 'service_charge_amount');
        $serviceExpr = $hasServiceCharge ? 'COALESCE(service_charge_amount, 0)' : '0';

        $row = DB::table('sales_transactions')
            ->where('merchant_id', $merchantId)
            ->whereIn('branch_id', $branchIds)
            ->where('status', 'completed')
            ->whereNull('deleted_at')
            ->whereBetween('sold_at', [$startUtc, $endUtc])
            ->selectRaw(
                "COALESCE(SUM(subtotal), 0) as subtotal,
                 COALESCE(SUM(discount_amount), 0) as discounts_total,
                 COALESCE(SUM({$serviceExpr}), 0) as service_charge_total,
                 COALESCE(SUM(COALESCE(tax_amount, 0)), 0) as tax_collected,
                 COALESCE(SUM(grand_total - COALESCE(tax_amount, 0)), 0) as gross_sales_excl_tax,
                 COALESCE(SUM(COALESCE(total_cogs, 0)), 0) as total_cogs,
                 COUNT(*) as tx_count"
            )
            ->first();

        return [
            'subtotal' => round((float) ($row->subtotal ?? 0), 2),
            'discounts_total' => round((float) ($row->discounts_total ?? 0), 2),
            'service_charge_total' => round((float) ($row->service_charge_total ?? 0), 2),
            'tax_collected' => round((float) ($row->tax_collected ?? 0), 2),
            'gross_sales_excl_tax' => round((float) ($row->gross_sales_excl_tax ?? 0), 2),
            'total_cogs' => round((float) ($row->total_cogs ?? 0), 2),
            'transaction_count' => (int) ($row->tx_count ?? 0),
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{net_refund: float, net_cogs_reversed: float}
     */
    private function aggregateReturns(int $merchantId, array $branchIds, Carbon $startUtc, Carbon $endUtc): array
    {
        if (empty($branchIds) || ! Schema::hasTable('sales_returns')) {
            return [
                'net_refund' => 0.0,
                'net_cogs_reversed' => 0.0,
            ];
        }

        $hasExchange = Schema::hasColumn('sales_returns', 'exchange_total');
        $hasCogsReversed = Schema::hasColumn('sales_returns', 'total_cogs_reversed');
        $hasCogsExchange = Schema::hasColumn('sales_returns', 'total_cogs_exchange');

        $exchangeExpr = $hasExchange ? 'COALESCE(exchange_total, 0)' : '0';
        $cogsReversedExpr = $hasCogsReversed ? 'COALESCE(total_cogs_reversed, 0)' : '0';
        $cogsExchangeExpr = $hasCogsExchange ? 'COALESCE(total_cogs_exchange, 0)' : '0';

        $row = DB::table('sales_returns')
            ->where('merchant_id', $merchantId)
            ->whereIn('branch_id', $branchIds)
            ->where('status', 'completed')
            ->whereNull('deleted_at')
            ->whereBetween('returned_at', [$startUtc, $endUtc])
            ->selectRaw(
                "COALESCE(SUM(total_refund - {$exchangeExpr}), 0) as net_refund,
                 COALESCE(SUM({$cogsReversedExpr} - {$cogsExchangeExpr}), 0) as net_cogs_reversed"
            )
            ->first();

        return [
            'net_refund' => round((float) ($row->net_refund ?? 0), 2),
            'net_cogs_reversed' => round((float) ($row->net_cogs_reversed ?? 0), 2),
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{
     *     other_income: array{total: float, items: array<int, array<string, mixed>>},
     *     operating_expenses: array{total: float, items: array<int, array<string, mixed>>},
     *     non_operating: array{total_in: float, total_out: float, items: array<int, array<string, mixed>>}
     * }
     */
    private function aggregateCashFlows(
        int $merchantId,
        array $branchIds,
        bool $includeUnassigned,
        Carbon $startUtc,
        Carbon $endUtc,
    ): array {
        $empty = [
            'other_income' => ['total' => 0.0, 'items' => []],
            'operating_expenses' => ['total' => 0.0, 'items' => []],
            'non_operating' => ['total_in' => 0.0, 'total_out' => 0.0, 'items' => []],
        ];

        if (! Schema::hasTable('cash_transactions')) {
            return $empty;
        }

        $hasCategories = Schema::hasTable('cash_categories') && Schema::hasColumn('cash_transactions', 'cash_category_id');

        $query = DB::table('cash_transactions as ct')
            ->where('ct.merchant_id', $merchantId)
            ->where('ct.status', 'posted')
            ->whereIn('ct.transaction_type', [
                CashTransactionType::CashIn->value,
                CashTransactionType::CashOut->value,
            ])
            ->whereBetween('ct.transacted_at', [$startUtc, $endUtc]);

        if (! empty($branchIds)) {
            $query->where(function ($q) use ($branchIds, $includeUnassigned): void {
                $q->whereIn('ct.branch_id', $branchIds);
                if ($includeUnassigned) {
                    $q->orWhereNull('ct.branch_id');
                }
            });
        } elseif ($includeUnassigned) {
            $query->whereNull('ct.branch_id');
        } else {
            return $empty;
        }

        if ($hasCategories) {
            $rows = $query
                ->leftJoin('cash_categories as cc', 'cc.id', '=', 'ct.cash_category_id')
                ->select([
                    'ct.direction',
                    'ct.cash_category_id',
                    'ct.category as raw_category',
                    'cc.name as master_name',
                    'cc.classification',
                    'cc.external_account_code',
                    DB::raw('SUM(ct.amount) as total_amount'),
                    DB::raw('COUNT(*) as tx_count'),
                ])
                ->groupBy('ct.direction', 'ct.cash_category_id', 'ct.category', 'cc.name', 'cc.classification', 'cc.external_account_code')
                ->get();
        } else {
            $rows = $query
                ->select([
                    'ct.direction',
                    DB::raw('NULL as cash_category_id'),
                    'ct.category as raw_category',
                    DB::raw('NULL as master_name'),
                    DB::raw('NULL as classification'),
                    DB::raw('NULL as external_account_code'),
                    DB::raw('SUM(ct.amount) as total_amount'),
                    DB::raw('COUNT(*) as tx_count'),
                ])
                ->groupBy('ct.direction', 'ct.category')
                ->get();
        }

        $otherIncomeMap = [];
        $expenseMap = [];
        $nonOpItems = [];
        $nonOpIn = 0.0;
        $nonOpOut = 0.0;

        foreach ($rows as $row) {
            $amount = round((float) $row->total_amount, 2);
            if ($amount <= 0) {
                continue;
            }

            $direction = (string) $row->direction;
            $catId = $row->cash_category_id ? (int) $row->cash_category_id : null;
            $catName = trim((string) ($row->master_name ?: $row->raw_category ?: ''));
            $extCode = $row->external_account_code ? (string) $row->external_account_code : null;
            $classification = $row->classification ? (string) $row->classification : $this->inferLegacyClassification($direction, $catName);

            if ($catName === '') {
                $catName = $direction === 'out' ? 'Beban Lainnya (Belum Terkategori)' : 'Kas Masuk Lainnya';
            }

            $bucketKey = $catId !== null ? "id:{$catId}" : "legacy:{$direction}:".mb_strtolower($catName);

            if ($classification === CashCategoryClassification::OtherIncome->value && $direction === 'in') {
                if (! isset($otherIncomeMap[$bucketKey])) {
                    $otherIncomeMap[$bucketKey] = [
                        'cash_category_id' => $catId,
                        'category_name' => $catName,
                        'external_account_code' => $extCode,
                        'total' => 0.0,
                        'transaction_count' => 0,
                    ];
                }
                $otherIncomeMap[$bucketKey]['total'] = round($otherIncomeMap[$bucketKey]['total'] + $amount, 2);
                $otherIncomeMap[$bucketKey]['transaction_count'] += (int) $row->tx_count;
            } elseif ($classification === CashCategoryClassification::OperatingExpense->value && $direction === 'out') {
                if (! isset($expenseMap[$bucketKey])) {
                    $expenseMap[$bucketKey] = [
                        'cash_category_id' => $catId,
                        'category_name' => $catName,
                        'external_account_code' => $extCode,
                        'total' => 0.0,
                        'transaction_count' => 0,
                    ];
                }
                $expenseMap[$bucketKey]['total'] = round($expenseMap[$bucketKey]['total'] + $amount, 2);
                $expenseMap[$bucketKey]['transaction_count'] += (int) $row->tx_count;
            } else {
                if ($direction === 'in') {
                    $nonOpIn = round($nonOpIn + $amount, 2);
                } else {
                    $nonOpOut = round($nonOpOut + $amount, 2);
                }
                $nonOpItems[] = [
                    'cash_category_id' => $catId,
                    'category_name' => $catName,
                    'direction' => $direction,
                    'external_account_code' => $extCode,
                    'total' => $amount,
                    'transaction_count' => (int) $row->tx_count,
                ];
            }
        }

        $otherIncomeItems = array_values($otherIncomeMap);
        usort($otherIncomeItems, fn ($a, $b) => $b['total'] <=> $a['total']);

        $expenseItems = array_values($expenseMap);
        usort($expenseItems, fn ($a, $b) => $b['total'] <=> $a['total']);

        $otherIncomeTotal = round(array_sum(array_column($otherIncomeItems, 'total')), 2);
        $expenseTotal = round(array_sum(array_column($expenseItems, 'total')), 2);

        return [
            'other_income' => [
                'total' => $otherIncomeTotal,
                'items' => $otherIncomeItems,
            ],
            'operating_expenses' => [
                'total' => $expenseTotal,
                'items' => $expenseItems,
            ],
            'non_operating' => [
                'total_in' => $nonOpIn,
                'total_out' => $nonOpOut,
                'items' => $nonOpItems,
            ],
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{total: float, items: array<int, array{mutation_type: string, label: string, total: float}>}
     */
    private function aggregateInventoryLosses(
        int $merchantId,
        array $branchIds,
        bool $includeUnassigned,
        Carbon $startUtc,
        Carbon $endUtc,
    ): array {
        if (! Schema::hasTable('stock_mutations')) {
            return ['total' => 0.0, 'items' => []];
        }

        $lossTypes = [
            'stock_opname' => 'Selisih Stock Opname (Minus)',
            'stock_adjustment' => 'Penyesuaian Stok Keluar / Rusak',
            'expiry_writeoff' => 'Penghapusan Barang Kedaluwarsa',
        ];

        $query = DB::table('stock_mutations as sm')
            ->where('sm.merchant_id', $merchantId)
            ->whereIn('sm.mutation_type', array_keys($lossTypes))
            ->where('sm.total_cost', '<', 0)
            ->whereBetween('sm.mutated_at', [$startUtc, $endUtc]);

        if (! $includeUnassigned) {
            $warehouseIds = $this->resolveWarehouseIdsForBranches($merchantId, $branchIds);
            if (empty($warehouseIds)) {
                return ['total' => 0.0, 'items' => []];
            }
            $query->whereIn('sm.warehouse_id', $warehouseIds);
        }

        $rows = $query
            ->selectRaw('sm.mutation_type, COALESCE(SUM(ABS(sm.total_cost)), 0) as loss_amount')
            ->groupBy('sm.mutation_type')
            ->get();

        $items = [];
        $total = 0.0;
        foreach ($rows as $row) {
            $amt = round((float) $row->loss_amount, 2);
            if ($amt <= 0) {
                continue;
            }
            $type = (string) $row->mutation_type;
            $items[] = [
                'mutation_type' => $type,
                'label' => $lossTypes[$type] ?? $type,
                'total' => $amt,
            ];
            $total = round($total + $amt, 2);
        }

        return [
            'total' => $total,
            'items' => $items,
        ];
    }

    /**
     * @param  array<int, array{id: int, code: string, name: string, is_main: bool}>  $branches
     * @return array<int, array<string, mixed>>
     */
    private function computeBranchBreakdown(
        int $merchantId,
        array $branches,
        bool $includeUnassigned,
        Carbon $startUtc,
        Carbon $endUtc,
        bool $includeInventoryLoss,
    ): array {
        $rows = [];
        foreach ($branches as $branch) {
            $bId = (int) $branch['id'];
            $snap = $this->computeSnapshot($merchantId, [$bId], false, $startUtc, $endUtc, $includeInventoryLoss);
            $rows[] = [
                'branch_id' => $bId,
                'branch_name' => $branch['name'],
                'net_sales' => $snap['revenue']['net_sales'],
                'net_cogs' => $snap['cogs']['net_cogs'],
                'gross_profit' => $snap['gross_profit'],
                'other_income' => $snap['other_income']['total'],
                'operating_expenses' => $snap['operating_expenses']['total'],
                'inventory_losses' => $snap['inventory_losses']['total'],
                'net_profit' => $snap['net_profit'],
            ];
        }

        if ($includeUnassigned) {
            $overhead = $this->aggregateCashFlows($merchantId, [], true, $startUtc, $endUtc);
            if ($overhead['operating_expenses']['total'] > 0 || $overhead['other_income']['total'] > 0) {
                $rows[] = [
                    'branch_id' => null,
                    'branch_name' => 'Umum / Pusat (Tanpa Cabang)',
                    'net_sales' => 0.0,
                    'net_cogs' => 0.0,
                    'gross_profit' => 0.0,
                    'other_income' => $overhead['other_income']['total'],
                    'operating_expenses' => $overhead['operating_expenses']['total'],
                    'inventory_losses' => 0.0,
                    'net_profit' => round($overhead['other_income']['total'] - $overhead['operating_expenses']['total'], 2),
                ];
            }
        }

        return $rows;
    }

    /**
     * @return array{branch_ids: array<int, int>, requested_branch_id: int|null, include_unassigned: bool, branches: array<int, array{id: int, code: string, name: string, is_main: bool}>}
     */
    private function resolveBranchScope(int $merchantId, ?int $requestedBranchId): array
    {
        if (! Schema::hasTable('branches')) {
            return [
                'branch_ids' => [],
                'requested_branch_id' => null,
                'include_unassigned' => true,
                'branches' => [],
            ];
        }

        /** @var User|null $user */
        $user = Auth::guard('merchant')->user();
        $isAllBranches = ! $user || $user->hasRole('owner') || (bool) ($user->is_all_branches ?? false);

        $query = DB::table('branches')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderByDesc('is_main')
            ->orderBy('name');

        if (! $isAllBranches && Schema::hasTable('user_branches')) {
            $assigned = DB::table('user_branches')
                ->where('user_id', $user->id)
                ->pluck('branch_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $query->whereIn('id', $assigned ?: [-1]);
        }

        $branchRows = $query->get(['id', 'code', 'name', 'is_main']);
        $allowedIds = $branchRows->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $branches = $branchRows->map(fn ($b) => [
            'id' => (int) $b->id,
            'code' => (string) ($b->code ?? ''),
            'name' => (string) $b->name,
            'is_main' => (bool) ($b->is_main ?? false),
        ])->values()->all();

        if ($requestedBranchId !== null) {
            abort_unless(in_array($requestedBranchId, $allowedIds, true), 403, 'Anda tidak memiliki akses ke cabang tersebut.');

            return [
                'branch_ids' => [$requestedBranchId],
                'requested_branch_id' => $requestedBranchId,
                'include_unassigned' => false,
                'branches' => $branches,
            ];
        }

        return [
            'branch_ids' => $allowedIds,
            'requested_branch_id' => null,
            'include_unassigned' => $isAllBranches,
            'branches' => $branches,
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<int, int>
     */
    private function resolveWarehouseIdsForBranches(int $merchantId, array $branchIds): array
    {
        if (empty($branchIds)) {
            return [];
        }

        $ids = [];
        if (Schema::hasTable('branch_warehouses')) {
            $ids = DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $branchIds)
                ->pluck('warehouse_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if (Schema::hasTable('branches') && Schema::hasColumn('branches', 'primary_warehouse_id')) {
            $primaryIds = DB::table('branches')
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $branchIds)
                ->whereNotNull('primary_warehouse_id')
                ->pluck('primary_warehouse_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $ids = array_merge($ids, $primaryIds);
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{date_from: string, date_to: string, prev_date_from: string, prev_date_to: string, days: int, start_utc: Carbon, end_utc: Carbon, prev_start_utc: Carbon, prev_end_utc: Carbon}
     */
    private function resolvePeriod(array $filters, string $timezone): array
    {
        $nowLocal = Carbon::now($timezone);
        $fromLocal = ! empty($filters['date_from'])
            ? Carbon::parse((string) $filters['date_from'], $timezone)->startOfDay()
            : $nowLocal->copy()->startOfMonth()->startOfDay();
        $toLocal = ! empty($filters['date_to'])
            ? Carbon::parse((string) $filters['date_to'], $timezone)->endOfDay()
            : $nowLocal->copy()->endOfDay();

        if ($toLocal->lt($fromLocal)) {
            $toLocal = $fromLocal->copy()->endOfDay();
        }

        $days = (int) $fromLocal->copy()->startOfDay()->diffInDays($toLocal->copy()->startOfDay()) + 1;
        $prevToLocal = $fromLocal->copy()->subDay()->endOfDay();
        $prevFromLocal = $prevToLocal->copy()->subDays($days - 1)->startOfDay();

        return [
            'date_from' => $fromLocal->toDateString(),
            'date_to' => $toLocal->toDateString(),
            'prev_date_from' => $prevFromLocal->toDateString(),
            'prev_date_to' => $prevToLocal->toDateString(),
            'days' => $days,
            'start_utc' => $fromLocal->copy()->utc(),
            'end_utc' => $toLocal->copy()->utc(),
            'prev_start_utc' => $prevFromLocal->copy()->utc(),
            'prev_end_utc' => $prevToLocal->copy()->utc(),
        ];
    }

    private function inferLegacyClassification(string $direction, string $categoryName): string
    {
        $lower = mb_strtolower($categoryName);
        if ($direction === 'in') {
            if (str_contains($lower, 'pendapatan') || str_contains($lower, 'komisi') || str_contains($lower, 'cashback')) {
                return CashCategoryClassification::OtherIncome->value;
            }

            return CashCategoryClassification::NonOperating->value;
        }

        if (str_contains($lower, 'prive') || str_contains($lower, 'modal') || str_contains($lower, 'aset') || str_contains($lower, 'pinjaman')) {
            return CashCategoryClassification::NonOperating->value;
        }

        return CashCategoryClassification::OperatingExpense->value;
    }

    private function deltaPct(float $current, float $previous): ?float
    {
        if (abs($previous) < 0.005) {
            return abs($current) < 0.005 ? 0.0 : null;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }

    private function resolveMerchantTimezone(int $merchantId, ?string $tz): string
    {
        if (is_string($tz) && trim($tz) !== '') {
            return trim($tz);
        }

        if (Schema::hasTable('merchants') && Schema::hasColumn('merchants', 'timezone')) {
            $dbTz = DB::table('merchants')->where('id', $merchantId)->value('timezone');
            if (is_string($dbTz) && trim($dbTz) !== '') {
                return trim($dbTz);
            }
        }

        return 'Asia/Jakarta';
    }

    private function csvSafe(string $value): string
    {
        $trimmed = ltrim($value);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'".$value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }
}
