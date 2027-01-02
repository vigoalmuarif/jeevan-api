<?php

declare(strict_types=1);

namespace Modules\Dashboard\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Dashboard\Support\DashboardPeriod;
use Modules\Sales\Enums\CashierShiftStatus;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Enums\SalesPaymentMethod;
use Modules\Sales\Enums\SalesReturnStatus;
use Modules\Sales\Enums\SalesTransactionStatus;
use Modules\Sales\Models\SalesTransaction;

class DashboardSalesService
{
    public function __construct(
        private readonly DashboardCapabilityService $capabilityService,
        private readonly DashboardInventoryService $inventoryService,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function overview(array $context, array $filters): array
    {
        $merchantId = (int) $context['merchant']['id'];
        $timezone = (string) $context['merchant']['timezone'];
        $capabilities = $context['capabilities'];

        $requestedBranchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $branchIds = $this->capabilityService->resolveBranchScope($context, $requestedBranchId);

        $period = DashboardPeriod::resolve($filters, $timezone, '7d');
        $topBy = ($filters['top_products_by'] ?? 'revenue') === 'quantity' ? 'quantity' : 'revenue';

        $canProfit = (bool) $capabilities['sales_profit'];
        $canFinance = (bool) $capabilities['finance'];
        $canInventory = (bool) $capabilities['inventory'];
        $canFnbOps = (bool) $capabilities['fnb_ops'];

        // 1. Agregasi KPI periode aktif & sebelumnya
        $currentSales = $this->aggregateSalesWindow($merchantId, $branchIds, $period->startUtc, $period->endUtc);
        $prevSales = $this->aggregateSalesWindow($merchantId, $branchIds, $period->prevStartUtc, $period->prevEndUtc);

        $currentReturns = $this->aggregateReturnsWindow($merchantId, $branchIds, $period->startUtc, $period->endUtc);
        $prevReturns = $this->aggregateReturnsWindow($merchantId, $branchIds, $period->prevStartUtc, $period->prevEndUtc);

        $grossSales = $currentSales['gross_sales'];
        $returnsNet = $currentReturns['net_refund'];
        $netSales = round($grossSales - $returnsNet, 2);

        $prevNetSales = round($prevSales['gross_sales'] - $prevReturns['net_refund'], 2);

        $netCogs = round($currentSales['total_cogs'] - $currentReturns['net_cogs_reversed'], 2);
        $prevNetCogs = round($prevSales['total_cogs'] - $prevReturns['net_cogs_reversed'], 2);

        $grossProfit = round($netSales - $netCogs, 2);
        $prevGrossProfit = round($prevNetSales - $prevNetCogs, 2);
        $grossMarginPct = $netSales > 0 ? round(($grossProfit / $netSales) * 100, 1) : 0.0;

        $txCount = $currentSales['transaction_count'];
        $prevTxCount = $prevSales['transaction_count'];
        $aov = $txCount > 0 ? round($netSales / $txCount, 2) : 0.0;
        $prevAov = $prevTxCount > 0 ? round($prevNetSales / $prevTxCount, 2) : 0.0;

        // 2. Saldo Kas & Bank (hanya jika berhak) + Shift Aktif
        $cashBankBalance = $canFinance
            ? $this->aggregateCashBankBalance($merchantId, $branchIds, $requestedBranchId === null)
            : null;

        $openShiftsCount = empty($branchIds)
            ? 0
            : (int) DB::table('cashier_shifts')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $branchIds)
                ->where('status', CashierShiftStatus::Open->value)
                ->count();

        // 3. Preview Stok Menipis (jika user punya capability inventory)
        $lowStockCount = null;
        $lowStockPreview = [];
        if ($canInventory) {
            $scopedWarehouseIds = $this->resolveWarehouseIdsForBranches(
                $merchantId,
                $branchIds,
                $context['allowed_warehouse_ids'],
                $requestedBranchId !== null
            );
            $lowStockSummary = $this->inventoryService->getLowStockSummary($merchantId, $scopedWarehouseIds, 5);
            $lowStockCount = $lowStockSummary['total_count'];
            $lowStockPreview = $lowStockSummary['items'];
        }

        // 4. Strip Operasional F&B (hanya jika merchant & user berhak)
        $fnbOps = $canFnbOps
            ? $this->fetchFnbOperations($merchantId, $branchIds, $timezone)
            : null;

        // 5. Charts (5 grafik utama — agregasi SQL native di PostgreSQL, single-scan di SQLite)
        ['sales_trend' => $salesTrend, 'peak_hours' => $peakHours] = $this->buildTrendAndPeakHours(
            $merchantId,
            $branchIds,
            $period,
            $canProfit
        );
        $paymentMethods = $this->buildPaymentMethods($merchantId, $branchIds, $period);
        $topProducts = $this->buildTopProducts($merchantId, $branchIds, $period, $topBy, $canProfit);
        $branchOrChannel = $this->buildBranchOrChannel(
            $merchantId,
            $branchIds,
            $period,
            $requestedBranchId === null && count($context['branches']) > 1
        );

        // 6. Transaksi Terbaru (8 terakhir)
        $recentTransactions = $this->fetchRecentTransactions($merchantId, $branchIds, 8);

        return [
            'period' => $period->toArray(),
            'kpis' => [
                'net_sales' => $netSales,
                'gross_sales' => $grossSales,
                'returns_total' => round($currentReturns['total_refund'], 2),
                'gross_profit' => $canProfit ? $grossProfit : null,
                'gross_margin_pct' => $canProfit ? $grossMarginPct : null,
                'transaction_count' => $txCount,
                'voided_count' => $currentSales['voided_count'],
                'average_order_value' => $aov,
                'total_cash_bank_balance' => $cashBankBalance,
                'open_shifts_count' => $openShiftsCount,
                'low_stock_count' => $lowStockCount,
                'comparison' => [
                    'net_sales_pct' => DashboardPeriod::deltaPct($netSales, $prevNetSales),
                    'gross_profit_pct' => $canProfit ? DashboardPeriod::deltaPct($grossProfit, $prevGrossProfit) : null,
                    'transaction_count_pct' => DashboardPeriod::deltaPct((float) $txCount, (float) $prevTxCount),
                    'aov_pct' => DashboardPeriod::deltaPct($aov, $prevAov),
                ],
            ],
            'fnb_ops' => $fnbOps,
            'charts' => [
                'sales_trend' => $salesTrend,
                'payment_methods' => $paymentMethods,
                'peak_hours' => $peakHours,
                'top_products' => $topProducts,
                'branch_or_channel' => $branchOrChannel,
            ],
            'low_stock_preview' => $lowStockPreview,
            'recent_transactions' => $recentTransactions,
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{gross_sales: float, total_cogs: float, transaction_count: int, voided_count: int}
     */
    private function aggregateSalesWindow(int $merchantId, array $branchIds, Carbon $startUtc, Carbon $endUtc): array
    {
        if (empty($branchIds)) {
            return [
                'gross_sales' => 0.0,
                'total_cogs' => 0.0,
                'transaction_count' => 0,
                'voided_count' => 0,
            ];
        }

        $completedStatus = SalesTransactionStatus::Completed->value;
        $voidedStatus = SalesTransactionStatus::Voided->value;

        $row = DB::table('sales_transactions')
            ->where('merchant_id', $merchantId)
            ->whereIn('branch_id', $branchIds)
            ->whereNull('deleted_at')
            ->whereBetween('sold_at', [$startUtc, $endUtc])
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? THEN grand_total ELSE 0 END), 0) as gross_sales,
                 COALESCE(SUM(CASE WHEN status = ? THEN total_cogs ELSE 0 END), 0) as total_cogs,
                 COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as tx_count,
                 COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as voided_count',
                [$completedStatus, $completedStatus, $completedStatus, $voidedStatus]
            )
            ->first();

        return [
            'gross_sales' => round((float) ($row->gross_sales ?? 0), 2),
            'total_cogs' => round((float) ($row->total_cogs ?? 0), 2),
            'transaction_count' => (int) ($row->tx_count ?? 0),
            'voided_count' => (int) ($row->voided_count ?? 0),
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{total_refund: float, net_refund: float, net_cogs_reversed: float}
     */
    private function aggregateReturnsWindow(int $merchantId, array $branchIds, Carbon $startUtc, Carbon $endUtc): array
    {
        if (empty($branchIds) || ! Schema::hasTable('sales_returns')) {
            return [
                'total_refund' => 0.0,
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
            ->where('status', SalesReturnStatus::Completed->value)
            ->whereNull('deleted_at')
            ->whereBetween('returned_at', [$startUtc, $endUtc])
            ->selectRaw(
                "COALESCE(SUM(total_refund), 0) as total_refund,
                 COALESCE(SUM(total_refund - {$exchangeExpr}), 0) as net_refund,
                 COALESCE(SUM({$cogsReversedExpr} - {$cogsExchangeExpr}), 0) as net_cogs_reversed"
            )
            ->first();

        return [
            'total_refund' => round((float) ($row->total_refund ?? 0), 2),
            'net_refund' => round((float) ($row->net_refund ?? 0), 2),
            'net_cogs_reversed' => round((float) ($row->net_cogs_reversed ?? 0), 2),
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     */
    private function aggregateCashBankBalance(int $merchantId, array $branchIds, bool $includeMerchantWide): float
    {
        if (! Schema::hasTable('cash_bank_accounts')) {
            return 0.0;
        }

        $balanceCol = Schema::hasColumn('cash_bank_accounts', 'current_balance')
            ? 'current_balance'
            : 'opening_balance';

        $query = DB::table('cash_bank_accounts')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        if (! $includeMerchantWide) {
            if (empty($branchIds)) {
                return 0.0;
            }
            $query->whereIn('branch_id', $branchIds);
        } elseif (! empty($branchIds)) {
            $query->where(function ($sub) use ($branchIds) {
                $sub->whereNull('branch_id')->orWhereIn('branch_id', $branchIds);
            });
        } else {
            $query->whereNull('branch_id');
        }

        return round((float) ($query->sum($balanceCol) ?? 0), 2);
    }

    /**
     * Menghitung tren penjualan & distribusi jam ramai secara hemat memori:
     * - PostgreSQL: GROUP BY native di SQL dengan AT TIME ZONE (maks. <=93 baris tren + 24 baris jam).
     * - SQLite (testing): single scan ringan (bukan 2x scan terpisah).
     *
     * @param  array<int, int>  $branchIds
     * @return array{
     *     sales_trend: array<int, array{bucket: string, label: string, net_sales: float, gross_profit: float|null, transaction_count: int}>,
     *     peak_hours: array<int, array{hour: int, label: string, net_sales: float, transaction_count: int}>
     * }
     */
    private function buildTrendAndPeakHours(int $merchantId, array $branchIds, DashboardPeriod $period, bool $canProfit): array
    {
        $buckets = $period->buckets();
        $trendMap = [];
        foreach ($buckets as $b) {
            $trendMap[$b['key']] = [
                'bucket' => $b['key'],
                'label' => $b['label'],
                'net_sales' => 0.0,
                'net_cogs' => 0.0,
                'transaction_count' => 0,
            ];
        }

        $hourSlots = [];
        for ($h = 0; $h < 24; $h++) {
            $hourSlots[$h] = [
                'hour' => $h,
                'label' => str_pad((string) $h, 2, '0', STR_PAD_LEFT).':00',
                'net_sales' => 0.0,
                'transaction_count' => 0,
            ];
        }

        if (! empty($branchIds)) {
            $isPgsql = DB::getDriverName() === 'pgsql';

            if ($isPgsql) {
                $bucketFormat = $period->granularity === 'hour' ? 'HH24' : 'YYYY-MM-DD';

                $trendRows = DB::table('sales_transactions')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('branch_id', $branchIds)
                    ->where('status', SalesTransactionStatus::Completed->value)
                    ->whereNull('deleted_at')
                    ->whereBetween('sold_at', [$period->startUtc, $period->endUtc])
                    ->selectRaw(
                        "TO_CHAR((sold_at AT TIME ZONE 'UTC') AT TIME ZONE ?, '{$bucketFormat}') as bucket_key,
                         COALESCE(SUM(grand_total), 0) as total_sales,
                         COALESCE(SUM(total_cogs), 0) as total_cogs,
                         COUNT(*) as tx_count",
                        [$period->timezone]
                    )
                    ->groupByRaw('1')
                    ->get();

                foreach ($trendRows as $row) {
                    $key = (string) $row->bucket_key;
                    if (! isset($trendMap[$key])) {
                        continue;
                    }
                    $trendMap[$key]['net_sales'] += (float) $row->total_sales;
                    $trendMap[$key]['net_cogs'] += (float) $row->total_cogs;
                    $trendMap[$key]['transaction_count'] += (int) $row->tx_count;
                }

                $hourRows = DB::table('sales_transactions')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('branch_id', $branchIds)
                    ->where('status', SalesTransactionStatus::Completed->value)
                    ->whereNull('deleted_at')
                    ->whereBetween('sold_at', [$period->startUtc, $period->endUtc])
                    ->selectRaw(
                        "EXTRACT(HOUR FROM ((sold_at AT TIME ZONE 'UTC') AT TIME ZONE ?))::int as hour_slot,
                         COALESCE(SUM(grand_total), 0) as total_sales,
                         COUNT(*) as tx_count",
                        [$period->timezone]
                    )
                    ->groupByRaw('1')
                    ->get();

                foreach ($hourRows as $row) {
                    $h = (int) $row->hour_slot;
                    if (! isset($hourSlots[$h])) {
                        continue;
                    }
                    $hourSlots[$h]['net_sales'] += (float) $row->total_sales;
                    $hourSlots[$h]['transaction_count'] += (int) $row->tx_count;
                }

                if (Schema::hasTable('sales_returns')) {
                    $hasExchange = Schema::hasColumn('sales_returns', 'exchange_total');
                    $hasCogsRev = Schema::hasColumn('sales_returns', 'total_cogs_reversed');
                    $hasCogsEx = Schema::hasColumn('sales_returns', 'total_cogs_exchange');

                    $exchangeExpr = $hasExchange ? 'COALESCE(exchange_total, 0)' : '0';
                    $cogsRevExpr = $hasCogsRev ? 'COALESCE(total_cogs_reversed, 0)' : '0';
                    $cogsExExpr = $hasCogsEx ? 'COALESCE(total_cogs_exchange, 0)' : '0';

                    $retRows = DB::table('sales_returns')
                        ->where('merchant_id', $merchantId)
                        ->whereIn('branch_id', $branchIds)
                        ->where('status', SalesReturnStatus::Completed->value)
                        ->whereNull('deleted_at')
                        ->whereBetween('returned_at', [$period->startUtc, $period->endUtc])
                        ->selectRaw(
                            "TO_CHAR((returned_at AT TIME ZONE 'UTC') AT TIME ZONE ?, '{$bucketFormat}') as bucket_key,
                             COALESCE(SUM(total_refund - {$exchangeExpr}), 0) as net_refund,
                             COALESCE(SUM({$cogsRevExpr} - {$cogsExExpr}), 0) as net_cogs_rev",
                            [$period->timezone]
                        )
                        ->groupByRaw('1')
                        ->get();

                    foreach ($retRows as $row) {
                        $key = (string) $row->bucket_key;
                        if (! isset($trendMap[$key])) {
                            continue;
                        }
                        $trendMap[$key]['net_sales'] -= (float) $row->net_refund;
                        $trendMap[$key]['net_cogs'] -= (float) $row->net_cogs_rev;
                    }
                }
            } else {
                // Single-scan fallback (SQLite / testing)
                $txRows = DB::table('sales_transactions')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('branch_id', $branchIds)
                    ->where('status', SalesTransactionStatus::Completed->value)
                    ->whereNull('deleted_at')
                    ->whereBetween('sold_at', [$period->startUtc, $period->endUtc])
                    ->get(['sold_at', 'grand_total', 'total_cogs']);

                foreach ($txRows as $row) {
                    if (! $row->sold_at) {
                        continue;
                    }
                    $local = Carbon::parse($row->sold_at)->setTimezone($period->timezone);
                    $bucketKey = $period->granularity === 'hour' ? $local->format('H') : $local->toDateString();
                    $hour = (int) $local->format('G');
                    $amount = (float) $row->grand_total;

                    if (isset($trendMap[$bucketKey])) {
                        $trendMap[$bucketKey]['net_sales'] += $amount;
                        $trendMap[$bucketKey]['net_cogs'] += (float) $row->total_cogs;
                        $trendMap[$bucketKey]['transaction_count']++;
                    }
                    if (isset($hourSlots[$hour])) {
                        $hourSlots[$hour]['net_sales'] += $amount;
                        $hourSlots[$hour]['transaction_count']++;
                    }
                }

                if (Schema::hasTable('sales_returns')) {
                    $hasExchange = Schema::hasColumn('sales_returns', 'exchange_total');
                    $hasCogsRev = Schema::hasColumn('sales_returns', 'total_cogs_reversed');
                    $hasCogsEx = Schema::hasColumn('sales_returns', 'total_cogs_exchange');

                    $cols = ['returned_at', 'total_refund'];
                    if ($hasExchange) {
                        $cols[] = 'exchange_total';
                    }
                    if ($hasCogsRev) {
                        $cols[] = 'total_cogs_reversed';
                    }
                    if ($hasCogsEx) {
                        $cols[] = 'total_cogs_exchange';
                    }

                    $retRows = DB::table('sales_returns')
                        ->where('merchant_id', $merchantId)
                        ->whereIn('branch_id', $branchIds)
                        ->where('status', SalesReturnStatus::Completed->value)
                        ->whereNull('deleted_at')
                        ->whereBetween('returned_at', [$period->startUtc, $period->endUtc])
                        ->get($cols);

                    foreach ($retRows as $row) {
                        if (! $row->returned_at) {
                            continue;
                        }
                        $key = $period->bucketKeyForTimestamp($row->returned_at);
                        if (! isset($trendMap[$key])) {
                            continue;
                        }
                        $exchange = $hasExchange ? (float) ($row->exchange_total ?? 0) : 0.0;
                        $cogsRev = $hasCogsRev ? (float) ($row->total_cogs_reversed ?? 0) : 0.0;
                        $cogsEx = $hasCogsEx ? (float) ($row->total_cogs_exchange ?? 0) : 0.0;

                        $trendMap[$key]['net_sales'] -= ((float) $row->total_refund - $exchange);
                        $trendMap[$key]['net_cogs'] -= ($cogsRev - $cogsEx);
                    }
                }
            }
        }

        $salesTrend = array_values(array_map(static function (array $entry) use ($canProfit): array {
            $netSales = round($entry['net_sales'], 2);
            $profit = $canProfit ? round($netSales - $entry['net_cogs'], 2) : null;

            return [
                'bucket' => $entry['bucket'],
                'label' => $entry['label'],
                'net_sales' => $netSales,
                'gross_profit' => $profit,
                'transaction_count' => $entry['transaction_count'],
            ];
        }, $trendMap));

        $peakHours = array_values(array_map(static fn (array $s) => [
            'hour' => $s['hour'],
            'label' => $s['label'],
            'net_sales' => round($s['net_sales'], 2),
            'transaction_count' => $s['transaction_count'],
        ], $hourSlots));

        return [
            'sales_trend' => $salesTrend,
            'peak_hours' => $peakHours,
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<int, array{key: string, label: string, amount: float, transaction_count: int, percentage: float}>
     */
    private function buildPaymentMethods(int $merchantId, array $branchIds, DashboardPeriod $period): array
    {
        if (empty($branchIds)) {
            return [];
        }

        $hasMasterLink = Schema::hasColumn('sales_payments', 'payment_method_id')
            && Schema::hasTable('payment_methods');

        $query = DB::table('sales_payments as sp')
            ->join('sales_transactions as st', 'st.id', '=', 'sp.sales_transaction_id')
            ->where('sp.merchant_id', $merchantId)
            ->where('st.merchant_id', $merchantId)
            ->whereIn('st.branch_id', $branchIds)
            ->where('st.status', SalesTransactionStatus::Completed->value)
            ->whereNull('st.deleted_at')
            ->whereBetween('st.sold_at', [$period->startUtc, $period->endUtc]);

        if ($hasMasterLink) {
            $query->leftJoin('payment_methods as pm', 'pm.id', '=', 'sp.payment_method_id')
                ->selectRaw('sp.payment_method, pm.name as master_name, COALESCE(SUM(sp.amount), 0) as total_amount, COUNT(DISTINCT sp.sales_transaction_id) as tx_count')
                ->groupBy('sp.payment_method', 'pm.name');
        } else {
            $query->selectRaw('sp.payment_method, NULL as master_name, COALESCE(SUM(sp.amount), 0) as total_amount, COUNT(DISTINCT sp.sales_transaction_id) as tx_count')
                ->groupBy('sp.payment_method');
        }

        $rows = $query->orderByDesc('total_amount')->get();

        // Gabungkan label identik jika ada
        $grouped = [];
        $grandTotal = 0.0;
        foreach ($rows as $row) {
            $methodCode = (string) $row->payment_method;
            $label = is_string($row->master_name) && trim($row->master_name) !== ''
                ? trim($row->master_name)
                : (SalesPaymentMethod::tryFrom($methodCode)?->label() ?? ucwords(str_replace('_', ' ', $methodCode)));

            $key = $methodCode.'::'.$label;
            $amount = round((float) $row->total_amount, 2);
            if ($amount <= 0) {
                continue;
            }

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'key' => $methodCode,
                    'label' => $label,
                    'amount' => 0.0,
                    'transaction_count' => 0,
                ];
            }

            $grouped[$key]['amount'] = round($grouped[$key]['amount'] + $amount, 2);
            $grouped[$key]['transaction_count'] += (int) $row->tx_count;
            $grandTotal += $amount;
        }

        usort($grouped, static fn (array $a, array $b) => $b['amount'] <=> $a['amount']);

        return array_values(array_map(static fn (array $item) => [
            'key' => $item['key'],
            'label' => $item['label'],
            'amount' => $item['amount'],
            'transaction_count' => $item['transaction_count'],
            'percentage' => $grandTotal > 0 ? round(($item['amount'] / $grandTotal) * 100, 1) : 0.0,
        ], $grouped));
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<int, array{product_id: int, product_variant_id: int, product_name: string, variant_name: string|null, sku: string|null, quantity_sold: float, net_revenue: float, gross_profit: float|null}>
     */
    private function buildTopProducts(int $merchantId, array $branchIds, DashboardPeriod $period, string $topBy, bool $canProfit): array
    {
        if (empty($branchIds)) {
            return [];
        }

        $hasOrderAlloc = Schema::hasColumn('sales_transaction_items', 'order_discount_allocated');
        $revenueExpr = $hasOrderAlloc
            ? 'COALESCE(SUM(sti.total - COALESCE(sti.order_discount_allocated, 0)), 0)'
            : 'COALESCE(SUM(sti.total), 0)';

        $query = DB::table('sales_transaction_items as sti')
            ->join('sales_transactions as st', 'st.id', '=', 'sti.sales_transaction_id')
            ->where('sti.merchant_id', $merchantId)
            ->where('st.merchant_id', $merchantId)
            ->whereIn('st.branch_id', $branchIds)
            ->where('st.status', SalesTransactionStatus::Completed->value)
            ->whereNull('st.deleted_at')
            ->whereBetween('st.sold_at', [$period->startUtc, $period->endUtc])
            ->groupBy('sti.product_id', 'sti.product_variant_id', 'sti.product_name', 'sti.variant_name', 'sti.sku')
            ->selectRaw(
                "sti.product_id,
                 sti.product_variant_id,
                 sti.product_name,
                 sti.variant_name,
                 sti.sku,
                 COALESCE(SUM(sti.quantity), 0) as qty_sold,
                 {$revenueExpr} as net_revenue,
                 COALESCE(SUM(sti.total_cogs), 0) as total_cogs"
            );

        if ($topBy === 'quantity') {
            $query->orderByDesc('qty_sold')->orderByDesc('net_revenue');
        } else {
            $query->orderByDesc('net_revenue')->orderByDesc('qty_sold');
        }

        return $query->limit(5)->get()->map(static function ($row) use ($canProfit): array {
            $netRevenue = round((float) $row->net_revenue, 2);
            $cogs = round((float) $row->total_cogs, 2);

            return [
                'product_id' => (int) $row->product_id,
                'product_variant_id' => (int) $row->product_variant_id,
                'product_name' => (string) $row->product_name,
                'variant_name' => $row->variant_name ? (string) $row->variant_name : null,
                'sku' => $row->sku ? (string) $row->sku : null,
                'quantity_sold' => round((float) $row->qty_sold, 4),
                'net_revenue' => $netRevenue,
                'gross_profit' => $canProfit ? round($netRevenue - $cogs, 2) : null,
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{mode: string, items: array<int, array{key: string, label: string, net_sales: float, transaction_count: int, percentage: float}>}
     */
    private function buildBranchOrChannel(int $merchantId, array $branchIds, DashboardPeriod $period, bool $compareBranches): array
    {
        if (empty($branchIds)) {
            return ['mode' => $compareBranches ? 'branches' : 'channels', 'items' => []];
        }

        if ($compareBranches) {
            $rows = DB::table('sales_transactions as st')
                ->join('branches as b', 'b.id', '=', 'st.branch_id')
                ->where('st.merchant_id', $merchantId)
                ->whereIn('st.branch_id', $branchIds)
                ->where('st.status', SalesTransactionStatus::Completed->value)
                ->whereNull('st.deleted_at')
                ->whereBetween('st.sold_at', [$period->startUtc, $period->endUtc])
                ->groupBy('b.id', 'b.name')
                ->selectRaw('b.id, b.name, COALESCE(SUM(st.grand_total), 0) as net_sales, COUNT(st.id) as tx_count')
                ->orderByDesc('net_sales')
                ->limit(8)
                ->get();

            $total = (float) $rows->sum('net_sales');

            return [
                'mode' => 'branches',
                'items' => $rows->map(static fn ($r) => [
                    'key' => (string) $r->id,
                    'label' => (string) $r->name,
                    'net_sales' => round((float) $r->net_sales, 2),
                    'transaction_count' => (int) $r->tx_count,
                    'percentage' => $total > 0 ? round(((float) $r->net_sales / $total) * 100, 1) : 0.0,
                ])->values()->all(),
            ];
        }

        $hasOrderType = Schema::hasColumn('sales_transactions', 'order_type');
        $hasPriceList = Schema::hasColumn('sales_transactions', 'price_list_id') && Schema::hasTable('price_lists');

        $query = DB::table('sales_transactions as st')
            ->where('st.merchant_id', $merchantId)
            ->whereIn('st.branch_id', $branchIds)
            ->where('st.status', SalesTransactionStatus::Completed->value)
            ->whereNull('st.deleted_at')
            ->whereBetween('st.sold_at', [$period->startUtc, $period->endUtc]);

        if ($hasPriceList && $hasOrderType) {
            $rows = $query
                ->leftJoin('price_lists as pl', 'pl.id', '=', 'st.price_list_id')
                ->groupBy('st.order_type', 'pl.name')
                ->selectRaw('COALESCE(st.order_type, \'retail\') as order_type, pl.name as price_list_name, COALESCE(SUM(st.grand_total), 0) as net_sales, COUNT(st.id) as tx_count')
                ->orderByDesc('net_sales')
                ->get();
        } elseif ($hasOrderType) {
            $rows = $query
                ->groupBy('st.order_type')
                ->selectRaw('COALESCE(st.order_type, \'retail\') as order_type, NULL as price_list_name, COALESCE(SUM(st.grand_total), 0) as net_sales, COUNT(st.id) as tx_count')
                ->orderByDesc('net_sales')
                ->get();
        } else {
            return ['mode' => 'channels', 'items' => []];
        }

        $total = (float) $rows->sum('net_sales');

        return [
            'mode' => 'channels',
            'items' => $rows->map(static function ($r) use ($total): array {
                $orderTypeCode = (string) ($r->order_type ?: 'retail');
                $baseLabel = SalesOrderType::tryFrom($orderTypeCode)?->label() ?? ucfirst($orderTypeCode);
                $plName = is_string($r->price_list_name) && trim($r->price_list_name) !== '' ? trim($r->price_list_name) : null;
                $label = $plName ? "{$baseLabel} · {$plName}" : $baseLabel;

                return [
                    'key' => $orderTypeCode.($plName ? '_'.strtolower($plName) : ''),
                    'label' => $label,
                    'net_sales' => round((float) $r->net_sales, 2),
                    'transaction_count' => (int) $r->tx_count,
                    'percentage' => $total > 0 ? round(((float) $r->net_sales / $total) * 100, 1) : 0.0,
                ];
            })->values()->all(),
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{occupied_tables: int, total_tables: int, pending_qr_orders: int, today_reservations: int}
     */
    private function fetchFnbOperations(int $merchantId, array $branchIds, string $timezone): array
    {
        if (empty($branchIds)) {
            return [
                'occupied_tables' => 0,
                'total_tables' => 0,
                'pending_qr_orders' => 0,
                'today_reservations' => 0,
            ];
        }

        $totalTables = 0;
        $occupiedTables = 0;
        if (Schema::hasTable('dining_tables')) {
            $tableAgg = DB::table('dining_tables')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $branchIds)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->selectRaw(
                    'COUNT(*) as total_tables,
                     COALESCE(SUM(CASE WHEN status = \'occupied\' OR active_transaction_id IS NOT NULL THEN 1 ELSE 0 END), 0) as occupied_tables'
                )
                ->first();

            $totalTables = (int) ($tableAgg->total_tables ?? 0);
            $occupiedTables = (int) ($tableAgg->occupied_tables ?? 0);
        }

        $pendingQr = 0;
        if (Schema::hasTable('qr_order_requests')) {
            $pendingQr = (int) DB::table('qr_order_requests')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $branchIds)
                ->where('status', 'pending')
                ->count();
        }

        $todayReservations = 0;
        if (Schema::hasTable('table_reservations')) {
            $todayStartUtc = Carbon::now($timezone)->startOfDay()->utc();
            $todayEndUtc = Carbon::now($timezone)->endOfDay()->utc();

            $todayReservations = (int) DB::table('table_reservations')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $branchIds)
                ->whereNull('deleted_at')
                ->whereIn('status', ['pending', 'confirmed'])
                ->whereBetween('reserved_at', [$todayStartUtc, $todayEndUtc])
                ->count();
        }

        return [
            'occupied_tables' => $occupiedTables,
            'total_tables' => $totalTables,
            'pending_qr_orders' => $pendingQr,
            'today_reservations' => $todayReservations,
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<int, array<string, mixed>>
     */
    private function fetchRecentTransactions(int $merchantId, array $branchIds, int $limit): array
    {
        if (empty($branchIds)) {
            return [];
        }

        $rows = SalesTransaction::query()
            ->where('merchant_id', $merchantId)
            ->whereIn('branch_id', $branchIds)
            ->with([
                'branch:id,name',
                'creator:id,name',
                'customer:id,name',
            ])
            ->orderByDesc('sold_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get([
                'id',
                'branch_id',
                'customer_id',
                'created_by',
                'transaction_number',
                'status',
                'order_type',
                'grand_total',
                'sold_at',
                'created_at',
            ]);

        return $rows->map(static function (SalesTransaction $tx): array {
            $status = $tx->status instanceof SalesTransactionStatus
                ? $tx->status->value
                : (string) $tx->status;
            $orderType = $tx->order_type instanceof SalesOrderType
                ? $tx->order_type->value
                : (string) ($tx->order_type ?? 'retail');

            return [
                'id' => (int) $tx->id,
                'transaction_number' => (string) $tx->transaction_number,
                'sold_at' => ($tx->sold_at ?? $tx->created_at)?->toIso8601String(),
                'branch_name' => $tx->branch?->name ?? '—',
                'order_type' => $orderType,
                'order_type_label' => SalesOrderType::tryFrom($orderType)?->label() ?? ucfirst($orderType),
                'status' => $status,
                'status_label' => SalesTransactionStatus::tryFrom($status)?->label() ?? ucfirst($status),
                'grand_total' => round((float) $tx->grand_total, 2),
                'cashier_name' => $tx->creator?->name ?? '—',
                'customer_name' => $tx->customer?->name,
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, int>  $branchIds
     * @param  array<int, int>  $allowedWarehouseIds
     * @return array<int, int>
     */
    private function resolveWarehouseIdsForBranches(int $merchantId, array $branchIds, array $allowedWarehouseIds, bool $filteredBySingleBranch): array
    {
        if (! $filteredBySingleBranch) {
            return $allowedWarehouseIds;
        }

        if (empty($branchIds) || empty($allowedWarehouseIds)) {
            return [];
        }

        $linked = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->whereIn('branch_id', $branchIds)
            ->where('is_active', true)
            ->pluck('warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $primary = DB::table('branches')
            ->where('merchant_id', $merchantId)
            ->whereIn('id', $branchIds)
            ->whereNotNull('primary_warehouse_id')
            ->pluck('primary_warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $branchWarehouses = array_values(array_unique(array_merge($linked, $primary)));

        return array_values(array_intersect($allowedWarehouseIds, $branchWarehouses));
    }
}
