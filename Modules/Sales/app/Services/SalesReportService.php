<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Operational\Models\Branch;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Enums\SalesPaymentMethod;
use Modules\Sales\Enums\SalesReturnStatus;
use Modules\Sales\Enums\SalesTransactionStatus;
use Modules\Sales\Enums\TransactionDiscountSource;
use Modules\User\Models\User;

class SalesReportService
{
    /**
     * Opsi filter laporan penjualan yang ter-scope ke merchant & cabang user.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);
        $scope = $this->resolveBranchScope($merchantId, null);

        return [
            'merchant_name' => (string) $merchant->name,
            'timezone' => $timezone,
            'currency' => (string) ($merchant->currency ?? 'IDR'),
            'can_view_profit' => $this->canViewProfit(),
            'branches' => $scope['branches'],
        ];
    }

    /**
     * Laporan 1: Ringkasan Penjualan (Sales Summary) — KPI, komparasi periode, tren harian/bulanan, & per cabang.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters = []): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);
        $canViewProfit = $this->canViewProfit();

        $requestedBranchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $scope = $this->resolveBranchScope($merchantId, $requestedBranchId);
        $period = $this->resolvePeriod($filters, $timezone);
        $groupBy = ($filters['group_by'] ?? 'day') === 'month' ? 'month' : 'day';

        $current = $this->aggregateSummaryWindow($merchantId, $scope['branch_ids'], $period['start_utc'], $period['end_utc']);
        $previous = $this->aggregateSummaryWindow($merchantId, $scope['branch_ids'], $period['prev_start_utc'], $period['prev_end_utc']);

        $series = $this->buildSummarySeries(
            $merchantId,
            $scope['branch_ids'],
            $period['start_utc'],
            $period['end_utc'],
            $period['date_from'],
            $period['date_to'],
            $timezone,
            $groupBy,
            $canViewProfit,
        );

        $branchBreakdown = [];
        if ($scope['requested_branch_id'] === null && count($scope['branches']) > 1) {
            $branchBreakdown = $this->buildBranchBreakdown(
                $merchantId,
                $scope['branches'],
                $period['start_utc'],
                $period['end_utc'],
                $canViewProfit,
            );
        }

        return [
            'merchant_name' => (string) $merchant->name,
            'period' => $this->formatPeriodMeta($period, $timezone),
            'filters' => [
                'branch_id' => $scope['requested_branch_id'],
                'branch_name' => $this->resolveBranchName($scope['branches'], $scope['requested_branch_id']),
                'group_by' => $groupBy,
            ],
            'can_view_profit' => $canViewProfit,
            'branches' => $scope['branches'],
            'summary' => [
                'gross_sales' => $current['gross_sales'],
                'subtotal' => $current['subtotal'],
                'discount_total' => $current['discount_total'],
                'service_charge_total' => $current['service_charge_total'],
                'tax_total' => $current['tax_total'],
                'returns_total' => $current['returns_total'],
                'net_sales' => $current['net_sales'],
                'net_sales_excl_tax' => $current['net_sales_excl_tax'],
                'total_cogs' => $canViewProfit ? $current['net_cogs'] : null,
                'gross_profit' => $canViewProfit ? $current['gross_profit'] : null,
                'gross_margin_pct' => $canViewProfit ? $current['gross_margin_pct'] : null,
                'transaction_count' => $current['transaction_count'],
                'voided_count' => $current['voided_count'],
                'average_order_value' => $current['aov'],
                'comparison' => [
                    'net_sales_pct' => $this->deltaPct($current['net_sales'], $previous['net_sales']),
                    'gross_profit_pct' => $canViewProfit ? $this->deltaPct($current['gross_profit'], $previous['gross_profit']) : null,
                    'transaction_count_pct' => $this->deltaPct((float) $current['transaction_count'], (float) $previous['transaction_count']),
                    'aov_pct' => $this->deltaPct($current['aov'], $previous['aov']),
                ],
            ],
            'series' => $series,
            'branch_breakdown' => $branchBreakdown,
        ];
    }

    /**
     * Laporan 2: Penjualan per Produk, Varian & Kategori (Item Sales & Margin).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function items(array $filters = []): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);
        $canViewProfit = $this->canViewProfit();

        $requestedBranchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $scope = $this->resolveBranchScope($merchantId, $requestedBranchId);
        $period = $this->resolvePeriod($filters, $timezone);

        $groupBy = in_array($filters['group_by'] ?? 'product', ['product', 'variant', 'category'], true)
            ? (string) ($filters['group_by'] ?? 'product')
            : 'product';
        $search = trim((string) ($filters['search'] ?? ''));

        $rows = [];
        if (! empty($scope['branch_ids'])) {
            $primaryCategorySub = DB::table('product_categories')
                ->selectRaw('product_id, COALESCE(MAX(CASE WHEN is_primary THEN category_id END), MIN(category_id)) as category_id')
                ->groupBy('product_id');

            $query = DB::table('sales_transaction_items as sti')
                ->join('sales_transactions as st', 'st.id', '=', 'sti.sales_transaction_id')
                ->leftJoin('products as p', 'p.id', '=', 'sti.product_id')
                ->leftJoin('product_variants as pv', 'pv.id', '=', 'sti.product_variant_id')
                ->leftJoinSub($primaryCategorySub, 'pc', 'pc.product_id', '=', 'p.id')
                ->leftJoin('categories as c', 'c.id', '=', 'pc.category_id')
                ->where('st.merchant_id', $merchantId)
                ->where('sti.merchant_id', $merchantId)
                ->whereIn('st.branch_id', $scope['branch_ids'])
                ->whereNull('st.deleted_at')
                ->where('st.status', SalesTransactionStatus::Completed->value)
                ->whereBetween('st.sold_at', [$period['start_utc'], $period['end_utc']]);

            if ($search !== '') {
                $like = '%'.strtolower($search).'%';
                $query->where(function ($q) use ($like): void {
                    $q->whereRaw('LOWER(COALESCE(sti.product_name, p.name, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(sti.sku, pv.sku, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(c.name, \'\')) LIKE ?', [$like]);
                });
            }

            if ($groupBy === 'category') {
                $rawRows = $query
                    ->selectRaw("
                        COALESCE(pc.category_id, 0) as group_id,
                        COALESCE(c.name, 'Tanpa Kategori') as label,
                        '' as sku,
                        COALESCE(c.name, 'Tanpa Kategori') as category_name,
                        COALESCE(SUM(sti.quantity), 0) as qty_sold,
                        COUNT(DISTINCT sti.sales_transaction_id) as tx_count,
                        COALESCE(SUM(sti.subtotal + sti.discount_amount), 0) as gross_sales,
                        COALESCE(SUM(sti.discount_amount), 0) as item_discount,
                        COALESCE(SUM(COALESCE(sti.order_discount_allocated, 0)), 0) as order_discount_allocated,
                        COALESCE(SUM(sti.tax_amount), 0) as tax_amount,
                        COALESCE(SUM(sti.subtotal - COALESCE(sti.order_discount_allocated, 0)), 0) as net_sales,
                        COALESCE(SUM(sti.total_cogs), 0) as total_cogs
                    ")
                    ->groupByRaw("COALESCE(pc.category_id, 0), COALESCE(c.name, 'Tanpa Kategori')")
                    ->orderByDesc('net_sales')
                    ->get();
            } elseif ($groupBy === 'variant') {
                $rawRows = $query
                    ->selectRaw("
                        COALESCE(sti.product_variant_id, 0) as group_id,
                        COALESCE(sti.product_name, p.name, 'Produk Terhapus') as label,
                        COALESCE(sti.sku, pv.sku, '') as sku,
                        COALESCE(c.name, 'Tanpa Kategori') as category_name,
                        COALESCE(SUM(sti.quantity), 0) as qty_sold,
                        COUNT(DISTINCT sti.sales_transaction_id) as tx_count,
                        COALESCE(SUM(sti.subtotal + sti.discount_amount), 0) as gross_sales,
                        COALESCE(SUM(sti.discount_amount), 0) as item_discount,
                        COALESCE(SUM(COALESCE(sti.order_discount_allocated, 0)), 0) as order_discount_allocated,
                        COALESCE(SUM(sti.tax_amount), 0) as tax_amount,
                        COALESCE(SUM(sti.subtotal - COALESCE(sti.order_discount_allocated, 0)), 0) as net_sales,
                        COALESCE(SUM(sti.total_cogs), 0) as total_cogs
                    ")
                    ->groupByRaw("COALESCE(sti.product_variant_id, 0), COALESCE(sti.product_name, p.name, 'Produk Terhapus'), COALESCE(sti.sku, pv.sku, ''), COALESCE(c.name, 'Tanpa Kategori')")
                    ->orderByDesc('net_sales')
                    ->get();
            } else {
                $rawRows = $query
                    ->selectRaw("
                        COALESCE(sti.product_id, 0) as group_id,
                        COALESCE(p.name, sti.product_name, 'Produk Terhapus') as label,
                        COALESCE(MIN(sti.sku), '') as sku,
                        COALESCE(c.name, 'Tanpa Kategori') as category_name,
                        COALESCE(SUM(sti.quantity), 0) as qty_sold,
                        COUNT(DISTINCT sti.sales_transaction_id) as tx_count,
                        COALESCE(SUM(sti.subtotal + sti.discount_amount), 0) as gross_sales,
                        COALESCE(SUM(sti.discount_amount), 0) as item_discount,
                        COALESCE(SUM(COALESCE(sti.order_discount_allocated, 0)), 0) as order_discount_allocated,
                        COALESCE(SUM(sti.tax_amount), 0) as tax_amount,
                        COALESCE(SUM(sti.subtotal - COALESCE(sti.order_discount_allocated, 0)), 0) as net_sales,
                        COALESCE(SUM(sti.total_cogs), 0) as total_cogs
                    ")
                    ->groupByRaw("COALESCE(sti.product_id, 0), COALESCE(p.name, sti.product_name, 'Produk Terhapus'), COALESCE(c.name, 'Tanpa Kategori')")
                    ->orderByDesc('net_sales')
                    ->get();
            }

            $totalNetSales = 0.0;
            foreach ($rawRows as $r) {
                $totalNetSales += max(0.0, round((float) $r->net_sales, 2));
            }

            foreach ($rawRows as $r) {
                $gross = round((float) $r->gross_sales, 2);
                $itemDisc = round((float) $r->item_discount, 2);
                $orderDisc = round((float) $r->order_discount_allocated, 2);
                $totalDisc = round($itemDisc + $orderDisc, 2);
                $net = round((float) $r->net_sales, 2);
                $tax = round((float) $r->tax_amount, 2);
                $cogs = round((float) $r->total_cogs, 2);
                $profit = round($net - $cogs, 2);
                $marginPct = $net > 0 ? round(($profit / $net) * 100, 1) : 0.0;
                $sharePct = $totalNetSales > 0 ? round((max(0.0, $net) / $totalNetSales) * 100, 1) : 0.0;

                $rows[] = [
                    'id' => (int) $r->group_id,
                    'label' => (string) $r->label,
                    'sku' => (string) $r->sku,
                    'category_name' => (string) $r->category_name,
                    'qty_sold' => round((float) $r->qty_sold, 4),
                    'tx_count' => (int) $r->tx_count,
                    'gross_sales' => $gross,
                    'item_discount' => $itemDisc,
                    'order_discount_allocated' => $orderDisc,
                    'total_discount' => $totalDisc,
                    'tax_amount' => $tax,
                    'net_sales' => $net,
                    'total_cogs' => $canViewProfit ? $cogs : null,
                    'gross_profit' => $canViewProfit ? $profit : null,
                    'gross_margin_pct' => $canViewProfit ? $marginPct : null,
                    'revenue_share_pct' => $sharePct,
                ];
            }
        }

        $sumQty = round(array_sum(array_column($rows, 'qty_sold')), 4);
        $sumGross = round(array_sum(array_column($rows, 'gross_sales')), 2);
        $sumDiscount = round(array_sum(array_column($rows, 'total_discount')), 2);
        $sumNet = round(array_sum(array_column($rows, 'net_sales')), 2);
        $sumCogs = $canViewProfit ? round(array_sum(array_map(static fn (array $r): float => (float) ($r['total_cogs'] ?? 0), $rows)), 2) : null;
        $sumProfit = $canViewProfit && $sumCogs !== null ? round($sumNet - $sumCogs, 2) : null;
        $sumMarginPct = $canViewProfit && $sumProfit !== null && $sumNet > 0 ? round(($sumProfit / $sumNet) * 100, 1) : ($canViewProfit ? 0.0 : null);

        return [
            'merchant_name' => (string) $merchant->name,
            'period' => $this->formatPeriodMeta($period, $timezone),
            'filters' => [
                'branch_id' => $scope['requested_branch_id'],
                'branch_name' => $this->resolveBranchName($scope['branches'], $scope['requested_branch_id']),
                'group_by' => $groupBy,
                'search' => $search,
            ],
            'can_view_profit' => $canViewProfit,
            'branches' => $scope['branches'],
            'summary' => [
                'total_items_count' => count($rows),
                'total_qty_sold' => $sumQty,
                'gross_sales' => $sumGross,
                'total_discount' => $sumDiscount,
                'net_sales' => $sumNet,
                'total_cogs' => $sumCogs,
                'gross_profit' => $sumProfit,
                'gross_margin_pct' => $sumMarginPct,
            ],
            'top_items' => array_slice($rows, 0, 10),
            'rows' => $rows,
        ];
    }

    /**
     * Laporan 3: Metode Pembayaran & Channel Penjualan (Payment & Channel Reconciliation).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function payments(array $filters = []): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);

        $requestedBranchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $scope = $this->resolveBranchScope($merchantId, $requestedBranchId);
        $period = $this->resolvePeriod($filters, $timezone);

        $paymentMethods = [];
        $channels = [];
        $totalTxCount = 0;

        if (! empty($scope['branch_ids'])) {
            $hasPaymentMethodName = Schema::hasColumn('sales_payments', 'payment_method_name');
            $hasFeeAmount = Schema::hasColumn('sales_payments', 'fee_amount');

            $methodLabelExpr = $hasPaymentMethodName
                ? "COALESCE(NULLIF(sp.payment_method_name, ''), sp.payment_method)"
                : 'sp.payment_method';
            $feeExpr = $hasFeeAmount ? 'COALESCE(SUM(sp.fee_amount), 0)' : '0';

            $rawPayments = DB::table('sales_payments as sp')
                ->join('sales_transactions as st', 'st.id', '=', 'sp.sales_transaction_id')
                ->where('st.merchant_id', $merchantId)
                ->where('sp.merchant_id', $merchantId)
                ->whereIn('st.branch_id', $scope['branch_ids'])
                ->whereNull('st.deleted_at')
                ->where('st.status', SalesTransactionStatus::Completed->value)
                ->whereBetween('st.sold_at', [$period['start_utc'], $period['end_utc']])
                ->selectRaw("
                    sp.payment_method as method_code,
                    {$methodLabelExpr} as method_label,
                    COUNT(sp.id) as payment_count,
                    COUNT(DISTINCT sp.sales_transaction_id) as tx_count,
                    COALESCE(SUM(sp.amount), 0) as gross_amount,
                    {$feeExpr} as mdr_fee_amount
                ")
                ->groupByRaw("sp.payment_method, {$methodLabelExpr}")
                ->orderByDesc('gross_amount')
                ->get();

            $totalGrossReceived = 0.0;
            foreach ($rawPayments as $p) {
                $totalGrossReceived += round((float) $p->gross_amount, 2);
            }

            foreach ($rawPayments as $p) {
                $code = (string) $p->method_code;
                $rawLabel = (string) $p->method_label;
                $enum = SalesPaymentMethod::tryFrom($code);
                $label = ($rawLabel !== '' && $rawLabel !== $code)
                    ? $rawLabel
                    : ($enum?->label() ?? ucfirst($code));

                $gross = round((float) $p->gross_amount, 2);
                $fee = round((float) $p->mdr_fee_amount, 2);
                $net = round($gross - $fee, 2);
                $share = $totalGrossReceived > 0 ? round(($gross / $totalGrossReceived) * 100, 1) : 0.0;

                $paymentMethods[] = [
                    'method_code' => $code,
                    'label' => $label,
                    'payment_count' => (int) $p->payment_count,
                    'tx_count' => (int) $p->tx_count,
                    'gross_amount' => $gross,
                    'mdr_fee_amount' => $fee,
                    'net_settlement' => $net,
                    'share_pct' => $share,
                ];
            }

            // Channel & Order Type breakdown
            $hasOrderType = Schema::hasColumn('sales_transactions', 'order_type');
            $hasSalesChannel = Schema::hasColumn('sales_transactions', 'sales_channel');
            $hasPriceListId = Schema::hasColumn('sales_transactions', 'price_list_id');

            $orderTypeExpr = $hasOrderType ? "COALESCE(st.order_type, 'retail')" : "'retail'";
            $channelExpr = $hasSalesChannel ? "COALESCE(NULLIF(st.sales_channel, ''), '')" : "''";

            $channelQuery = DB::table('sales_transactions as st')
                ->where('st.merchant_id', $merchantId)
                ->whereIn('st.branch_id', $scope['branch_ids'])
                ->whereNull('st.deleted_at')
                ->where('st.status', SalesTransactionStatus::Completed->value)
                ->whereBetween('st.sold_at', [$period['start_utc'], $period['end_utc']]);

            if ($hasPriceListId && Schema::hasTable('price_lists')) {
                $channelQuery->leftJoin('price_lists as pl', 'pl.id', '=', 'st.price_list_id');
                $priceListExpr = "COALESCE(pl.name, '')";
            } else {
                $priceListExpr = "''";
            }

            $rawChannels = $channelQuery
                ->selectRaw("
                    {$orderTypeExpr} as order_type,
                    {$channelExpr} as sales_channel,
                    {$priceListExpr} as price_list_name,
                    COUNT(st.id) as tx_count,
                    COALESCE(SUM(st.subtotal), 0) as subtotal,
                    COALESCE(SUM(st.discount_amount), 0) as order_discount,
                    COALESCE(SUM(st.grand_total), 0) as gross_sales
                ")
                ->groupByRaw("{$orderTypeExpr}, {$channelExpr}, {$priceListExpr}")
                ->orderByDesc('gross_sales')
                ->get();

            $totalChannelGross = 0.0;
            foreach ($rawChannels as $ch) {
                $totalChannelGross += round((float) $ch->gross_sales, 2);
                $totalTxCount += (int) $ch->tx_count;
            }

            foreach ($rawChannels as $ch) {
                $orderTypeCode = (string) $ch->order_type;
                $orderTypeLabel = SalesOrderType::tryFrom($orderTypeCode)?->label() ?? ucfirst(str_replace('_', ' ', $orderTypeCode));
                $channelName = trim((string) $ch->sales_channel);
                $priceListName = trim((string) $ch->price_list_name);

                $label = $orderTypeLabel;
                if ($channelName !== '') {
                    $label = $orderTypeLabel.' — '.$channelName;
                } elseif ($priceListName !== '') {
                    $label = $orderTypeLabel.' — '.$priceListName;
                }

                $txCount = (int) $ch->tx_count;
                $gross = round((float) $ch->gross_sales, 2);
                $aov = $txCount > 0 ? round($gross / $txCount, 2) : 0.0;
                $share = $totalChannelGross > 0 ? round(($gross / $totalChannelGross) * 100, 1) : 0.0;

                $channels[] = [
                    'order_type' => $orderTypeCode,
                    'order_type_label' => $orderTypeLabel,
                    'sales_channel' => $channelName !== '' ? $channelName : ($priceListName !== '' ? $priceListName : 'Reguler'),
                    'label' => $label,
                    'tx_count' => $txCount,
                    'gross_sales' => $gross,
                    'average_order_value' => $aov,
                    'share_pct' => $share,
                ];
            }
        }

        $totalReceived = round(array_sum(array_column($paymentMethods, 'gross_amount')), 2);
        $totalMdrFee = round(array_sum(array_column($paymentMethods, 'mdr_fee_amount')), 2);
        $totalNetSettlement = round(array_sum(array_column($paymentMethods, 'net_settlement')), 2);
        $totalPaymentCount = array_sum(array_column($paymentMethods, 'payment_count'));

        return [
            'merchant_name' => (string) $merchant->name,
            'period' => $this->formatPeriodMeta($period, $timezone),
            'filters' => [
                'branch_id' => $scope['requested_branch_id'],
                'branch_name' => $this->resolveBranchName($scope['branches'], $scope['requested_branch_id']),
            ],
            'branches' => $scope['branches'],
            'summary' => [
                'total_received' => $totalReceived,
                'total_mdr_fee' => $totalMdrFee,
                'total_net_settlement' => $totalNetSettlement,
                'total_payments' => $totalPaymentCount,
                'transaction_count' => $totalTxCount,
            ],
            'payment_methods' => $paymentMethods,
            'channels' => $channels,
        ];
    }

    /**
     * Laporan 4: Pajak & Service Charge (Tax & PB1/PPN Report).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function taxes(array $filters = []): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);

        $requestedBranchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $scope = $this->resolveBranchScope($merchantId, $requestedBranchId);
        $period = $this->resolvePeriod($filters, $timezone);

        $byRate = [];
        $dailyBuckets = [];
        $taxableBaseTotal = 0.0;
        $nonTaxableTotal = 0.0;
        $taxCollected = 0.0;
        $serviceChargeTotal = 0.0;
        $returnTaxReversed = 0.0;
        $grossSalesInclTax = 0.0;
        $txCount = 0;

        if (! empty($scope['branch_ids'])) {
            // 1. Breakdown per tarif pajak (dari sales_transaction_items)
            $rawRates = DB::table('sales_transaction_items as sti')
                ->join('sales_transactions as st', 'st.id', '=', 'sti.sales_transaction_id')
                ->where('st.merchant_id', $merchantId)
                ->where('sti.merchant_id', $merchantId)
                ->whereIn('st.branch_id', $scope['branch_ids'])
                ->whereNull('st.deleted_at')
                ->where('st.status', SalesTransactionStatus::Completed->value)
                ->whereBetween('st.sold_at', [$period['start_utc'], $period['end_utc']])
                ->selectRaw('
                    COALESCE(sti.tax_rate, 0) as tax_rate,
                    COUNT(sti.id) as line_count,
                    COALESCE(SUM(sti.subtotal - COALESCE(sti.order_discount_allocated, 0)), 0) as net_base,
                    COALESCE(SUM(sti.tax_amount), 0) as tax_amount
                ')
                ->groupBy('sti.tax_rate')
                ->orderByDesc('tax_rate')
                ->get();

            foreach ($rawRates as $r) {
                $rate = round((float) $r->tax_rate, 2);
                $base = round((float) $r->net_base, 2);
                $tax = round((float) $r->tax_amount, 2);

                if ($rate > 0 || $tax > 0) {
                    $taxableBaseTotal += $base;
                } else {
                    $nonTaxableTotal += $base;
                }

                $byRate[] = [
                    'tax_rate' => $rate,
                    'label' => $rate > 0 ? sprintf('Pajak %s%%', rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.')) : 'Bebas Pajak (0%)',
                    'line_count' => (int) $r->line_count,
                    'taxable_base' => $base,
                    'tax_amount' => $tax,
                ];
            }

            // 2. Breakdown harian (dalam timezone merchant DEC-06)
            $hasServiceCharge = Schema::hasColumn('sales_transactions', 'service_charge_amount');
            $txRows = DB::table('sales_transactions')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $scope['branch_ids'])
                ->whereNull('deleted_at')
                ->where('status', SalesTransactionStatus::Completed->value)
                ->whereBetween('sold_at', [$period['start_utc'], $period['end_utc']])
                ->select([
                    'sold_at',
                    'grand_total',
                    'tax_amount',
                    $hasServiceCharge ? 'service_charge_amount' : DB::raw('0 as service_charge_amount'),
                ])
                ->get();

            foreach ($txRows as $tx) {
                $localDate = Carbon::parse((string) $tx->sold_at, 'UTC')->setTimezone($timezone)->format('Y-m-d');
                if (! isset($dailyBuckets[$localDate])) {
                    $dailyBuckets[$localDate] = [
                        'date' => $localDate,
                        'tx_count' => 0,
                        'gross_sales' => 0.0,
                        'taxable_base' => 0.0,
                        'tax_collected' => 0.0,
                        'return_tax_reversed' => 0.0,
                        'net_tax_payable' => 0.0,
                        'service_charge_amount' => 0.0,
                    ];
                }

                $grand = round((float) $tx->grand_total, 2);
                $tax = round((float) $tx->tax_amount, 2);
                $sc = round((float) $tx->service_charge_amount, 2);

                $dailyBuckets[$localDate]['tx_count']++;
                $dailyBuckets[$localDate]['gross_sales'] += $grand;
                $dailyBuckets[$localDate]['taxable_base'] += max(0.0, $grand - $tax - $sc);
                $dailyBuckets[$localDate]['tax_collected'] += $tax;
                $dailyBuckets[$localDate]['service_charge_amount'] += $sc;

                $txCount++;
                $grossSalesInclTax += $grand;
                $taxCollected += $tax;
                $serviceChargeTotal += $sc;
            }

            if (Schema::hasTable('sales_returns')) {
                $retRows = DB::table('sales_returns')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('branch_id', $scope['branch_ids'])
                    ->whereNull('deleted_at')
                    ->where('status', SalesReturnStatus::Completed->value)
                    ->whereBetween('returned_at', [$period['start_utc'], $period['end_utc']])
                    ->select(['returned_at', 'tax_amount'])
                    ->get();

                foreach ($retRows as $ret) {
                    $localDate = Carbon::parse((string) $ret->returned_at, 'UTC')->setTimezone($timezone)->format('Y-m-d');
                    if (! isset($dailyBuckets[$localDate])) {
                        $dailyBuckets[$localDate] = [
                            'date' => $localDate,
                            'tx_count' => 0,
                            'gross_sales' => 0.0,
                            'taxable_base' => 0.0,
                            'tax_collected' => 0.0,
                            'return_tax_reversed' => 0.0,
                            'net_tax_payable' => 0.0,
                            'service_charge_amount' => 0.0,
                        ];
                    }

                    $retTax = round((float) $ret->tax_amount, 2);
                    $dailyBuckets[$localDate]['return_tax_reversed'] += $retTax;
                    $returnTaxReversed += $retTax;
                }
            }
        }

        ksort($dailyBuckets);
        $daily = [];
        foreach ($dailyBuckets as $bucket) {
            $collected = round($bucket['tax_collected'], 2);
            $reversed = round($bucket['return_tax_reversed'], 2);
            $daily[] = [
                'date' => $bucket['date'],
                'tx_count' => $bucket['tx_count'],
                'gross_sales' => round($bucket['gross_sales'], 2),
                'taxable_base' => round($bucket['taxable_base'], 2),
                'tax_collected' => $collected,
                'return_tax_reversed' => $reversed,
                'net_tax_payable' => round($collected - $reversed, 2),
                'service_charge_amount' => round($bucket['service_charge_amount'], 2),
            ];
        }

        $taxCollected = round($taxCollected, 2);
        $returnTaxReversed = round($returnTaxReversed, 2);
        $netTaxPayable = round($taxCollected - $returnTaxReversed, 2);

        return [
            'merchant_name' => (string) $merchant->name,
            'period' => $this->formatPeriodMeta($period, $timezone),
            'filters' => [
                'branch_id' => $scope['requested_branch_id'],
                'branch_name' => $this->resolveBranchName($scope['branches'], $scope['requested_branch_id']),
            ],
            'branches' => $scope['branches'],
            'summary' => [
                'taxable_base' => round($taxableBaseTotal, 2),
                'non_taxable_sales' => round($nonTaxableTotal, 2),
                'tax_collected' => $taxCollected,
                'return_tax_reversed' => $returnTaxReversed,
                'net_tax_payable' => $netTaxPayable,
                'service_charge_total' => round($serviceChargeTotal, 2),
                'gross_sales_incl_tax' => round($grossSalesInclTax, 2),
                'transaction_count' => $txCount,
            ],
            'by_rate' => $byRate,
            'daily' => $daily,
        ];
    }

    /**
     * Laporan 5 (Fase 2): Audit Diskon, Promo Otomatis & Voucher.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function discounts(array $filters = []): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);

        $requestedBranchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $scope = $this->resolveBranchScope($merchantId, $requestedBranchId);
        $period = $this->resolvePeriod($filters, $timezone);
        $sourceType = is_string($filters['source_type'] ?? null) && $filters['source_type'] !== ''
            ? $filters['source_type']
            : null;
        $search = trim((string) ($filters['search'] ?? ''));

        $bySource = [];
        $byName = [];
        $logs = [];
        $totalDiscountAmount = 0.0;
        $totalUsages = 0;
        $affectedTxIds = [];
        $manualAmount = 0.0;
        $promoVoucherAmount = 0.0;
        $pinAuthorizedCount = 0;
        $totalGrossSales = 0.0;

        if (! empty($scope['branch_ids']) && Schema::hasTable('sales_transaction_discounts')) {
            $totalGrossSales = round((float) DB::table('sales_transactions')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $scope['branch_ids'])
                ->whereNull('deleted_at')
                ->where('status', SalesTransactionStatus::Completed->value)
                ->whereBetween('sold_at', [$period['start_utc'], $period['end_utc']])
                ->sum('grand_total'), 2);

            $hasReasonCodes = Schema::hasTable('reason_codes');
            $query = DB::table('sales_transaction_discounts as std')
                ->join('sales_transactions as st', 'st.id', '=', 'std.sales_transaction_id')
                ->leftJoin('branches as b', 'b.id', '=', 'st.branch_id')
                ->leftJoin('users as cashier', 'cashier.id', '=', 'st.created_by')
                ->leftJoin('users as auth_user', 'auth_user.id', '=', 'std.authorized_by')
                ->where('st.merchant_id', $merchantId)
                ->where('std.merchant_id', $merchantId)
                ->whereIn('st.branch_id', $scope['branch_ids'])
                ->whereNull('st.deleted_at')
                ->where('st.status', SalesTransactionStatus::Completed->value)
                ->whereBetween('st.sold_at', [$period['start_utc'], $period['end_utc']]);

            if ($hasReasonCodes) {
                $query->leftJoin('reason_codes as rc', 'rc.id', '=', 'std.reason_code_id');
            }

            if ($sourceType !== null) {
                $query->where('std.source_type', $sourceType);
            }

            if ($search !== '') {
                $like = '%'.strtolower($search).'%';
                $query->where(function ($q) use ($like): void {
                    $q->whereRaw('LOWER(std.name) LIKE ?', [$like])
                        ->orWhereRaw("LOWER(COALESCE(std.source_code, '')) LIKE ?", [$like])
                        ->orWhereRaw('LOWER(st.transaction_number) LIKE ?', [$like])
                        ->orWhereRaw("LOWER(COALESCE(cashier.name, '')) LIKE ?", [$like]);
                });
            }

            $selectCols = [
                'std.id',
                'std.sales_transaction_id',
                'std.source_type',
                'std.source_code',
                'std.name',
                'std.scope',
                'std.discount_type',
                'std.discount_value',
                'std.discount_amount',
                'std.reason_note',
                'std.authorized_by',
                'st.transaction_number',
                'st.sold_at',
                'b.name as branch_name',
                'cashier.name as cashier_name',
                'auth_user.name as authorizer_name',
            ];
            if ($hasReasonCodes) {
                $selectCols[] = 'rc.name as reason_label';
            }

            $records = $query
                ->select($selectCols)
                ->orderByDesc('st.sold_at')
                ->orderByDesc('std.id')
                ->get();

            $sourceMap = [];
            $nameMap = [];

            foreach ($records as $rec) {
                $amt = round((float) $rec->discount_amount, 2);
                $src = (string) $rec->source_type;
                $srcLabel = TransactionDiscountSource::tryFrom($src)?->label() ?? ucfirst(str_replace('_', ' ', $src));
                $txId = (int) $rec->sales_transaction_id;

                $totalDiscountAmount += $amt;
                $totalUsages++;
                $affectedTxIds[$txId] = true;

                if (in_array($src, ['manual_ad_hoc', 'manual_preset'], true)) {
                    $manualAmount += $amt;
                } else {
                    $promoVoucherAmount += $amt;
                }

                if ($rec->authorized_by !== null) {
                    $pinAuthorizedCount++;
                }

                if (! isset($sourceMap[$src])) {
                    $sourceMap[$src] = [
                        'source_type' => $src,
                        'label' => $srcLabel,
                        'usage_count' => 0,
                        'tx_ids' => [],
                        'discount_amount' => 0.0,
                    ];
                }
                $sourceMap[$src]['usage_count']++;
                $sourceMap[$src]['tx_ids'][$txId] = true;
                $sourceMap[$src]['discount_amount'] += $amt;

                $nameKey = $src.'|'.(string) $rec->name.'|'.(string) ($rec->source_code ?? '');
                if (! isset($nameMap[$nameKey])) {
                    $nameMap[$nameKey] = [
                        'source_type' => $src,
                        'source_label' => $srcLabel,
                        'name' => (string) $rec->name,
                        'source_code' => (string) ($rec->source_code ?? ''),
                        'usage_count' => 0,
                        'tx_ids' => [],
                        'discount_amount' => 0.0,
                    ];
                }
                $nameMap[$nameKey]['usage_count']++;
                $nameMap[$nameKey]['tx_ids'][$txId] = true;
                $nameMap[$nameKey]['discount_amount'] += $amt;

                if (count($logs) < 200) {
                    $logs[] = [
                        'id' => (int) $rec->id,
                        'sold_at' => Carbon::parse((string) $rec->sold_at, 'UTC')->setTimezone($timezone)->format('Y-m-d H:i'),
                        'transaction_number' => (string) $rec->transaction_number,
                        'branch_name' => (string) ($rec->branch_name ?? '—'),
                        'source_type' => $src,
                        'source_label' => $srcLabel,
                        'name' => (string) $rec->name,
                        'source_code' => (string) ($rec->source_code ?? ''),
                        'scope' => (string) $rec->scope,
                        'discount_amount' => $amt,
                        'cashier_name' => (string) ($rec->cashier_name ?? '—'),
                        'authorizer_name' => $rec->authorizer_name ? (string) $rec->authorizer_name : null,
                        'reason_label' => $hasReasonCodes && isset($rec->reason_label) ? (string) $rec->reason_label : null,
                        'reason_note' => $rec->reason_note ? (string) $rec->reason_note : null,
                    ];
                }
            }

            $totalDiscountAmount = round($totalDiscountAmount, 2);

            foreach ($sourceMap as $sRow) {
                $amt = round($sRow['discount_amount'], 2);
                $bySource[] = [
                    'source_type' => $sRow['source_type'],
                    'label' => $sRow['label'],
                    'usage_count' => $sRow['usage_count'],
                    'tx_count' => count($sRow['tx_ids']),
                    'discount_amount' => $amt,
                    'share_pct' => $totalDiscountAmount > 0 ? round(($amt / $totalDiscountAmount) * 100, 1) : 0.0,
                ];
            }
            usort($bySource, static fn (array $a, array $b): int => $b['discount_amount'] <=> $a['discount_amount']);

            foreach ($nameMap as $nRow) {
                $amt = round($nRow['discount_amount'], 2);
                $byName[] = [
                    'source_type' => $nRow['source_type'],
                    'source_label' => $nRow['source_label'],
                    'name' => $nRow['name'],
                    'source_code' => $nRow['source_code'],
                    'usage_count' => $nRow['usage_count'],
                    'tx_count' => count($nRow['tx_ids']),
                    'discount_amount' => $amt,
                    'share_pct' => $totalDiscountAmount > 0 ? round(($amt / $totalDiscountAmount) * 100, 1) : 0.0,
                ];
            }
            usort($byName, static fn (array $a, array $b): int => $b['discount_amount'] <=> $a['discount_amount']);
        }

        $discountToSalesPct = $totalGrossSales > 0
            ? round(($totalDiscountAmount / ($totalGrossSales + $totalDiscountAmount)) * 100, 1)
            : 0.0;

        return [
            'merchant_name' => (string) $merchant->name,
            'period' => $this->formatPeriodMeta($period, $timezone),
            'filters' => [
                'branch_id' => $scope['requested_branch_id'],
                'branch_name' => $this->resolveBranchName($scope['branches'], $scope['requested_branch_id']),
                'source_type' => $sourceType,
                'search' => $search,
            ],
            'branches' => $scope['branches'],
            'summary' => [
                'total_discount_amount' => round($totalDiscountAmount, 2),
                'total_usages' => $totalUsages,
                'affected_transactions' => count($affectedTxIds),
                'manual_discount_amount' => round($manualAmount, 2),
                'promo_voucher_amount' => round($promoVoucherAmount, 2),
                'pin_authorized_count' => $pinAuthorizedCount,
                'discount_to_sales_pct' => $discountToSalesPct,
            ],
            'by_source' => $bySource,
            'by_name' => $byName,
            'logs' => $logs,
        ];
    }

    /**
     * Laporan 6 (Fase 2): Rekap Shift & Selisih Kasir (Cashier Performance & Variance).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function shifts(array $filters = []): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);

        $requestedBranchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $scope = $this->resolveBranchScope($merchantId, $requestedBranchId);
        $period = $this->resolvePeriod($filters, $timezone);
        $search = trim((string) ($filters['search'] ?? ''));

        $shifts = [];
        $byCashier = [];
        $totalShifts = 0;
        $closedShifts = 0;
        $openShifts = 0;
        $totalSales = 0.0;
        $totalVariance = 0.0;
        $shortCount = 0;
        $overCount = 0;
        $balancedCount = 0;
        $totalShortAmount = 0.0;
        $totalOverAmount = 0.0;

        if (! empty($scope['branch_ids']) && Schema::hasTable('cashier_shifts')) {
            $query = DB::table('cashier_shifts as cs')
                ->leftJoin('users as u', 'u.id', '=', 'cs.user_id')
                ->leftJoin('users as cu', 'cu.id', '=', 'cs.closed_by')
                ->leftJoin('branches as b', 'b.id', '=', 'cs.branch_id')
                ->where('cs.merchant_id', $merchantId)
                ->whereIn('cs.branch_id', $scope['branch_ids'])
                ->whereBetween('cs.opened_at', [$period['start_utc'], $period['end_utc']]);

            if ($search !== '') {
                $like = '%'.strtolower($search).'%';
                $query->where(function ($q) use ($like): void {
                    $q->whereRaw("LOWER(COALESCE(u.name, '')) LIKE ?", [$like])
                        ->orWhereRaw("LOWER(COALESCE(b.name, '')) LIKE ?", [$like]);
                });
            }

            $rawShifts = $query
                ->select([
                    'cs.id',
                    'cs.branch_id',
                    'cs.user_id',
                    'cs.status',
                    'cs.opening_cash',
                    'cs.expected_cash',
                    'cs.actual_cash',
                    'cs.variance',
                    'cs.opened_at',
                    'cs.closed_at',
                    'u.name as cashier_name',
                    'cu.name as closed_by_name',
                    'b.name as branch_name',
                ])
                ->orderByDesc('cs.opened_at')
                ->orderByDesc('cs.id')
                ->get();

            $shiftIds = $rawShifts->pluck('id')->map(static fn ($id): int => (int) $id)->all();

            $txByShift = [];
            if (! empty($shiftIds)) {
                $completed = SalesTransactionStatus::Completed->value;
                $voided = SalesTransactionStatus::Voided->value;

                $txAggs = DB::table('sales_transactions')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('cashier_shift_id', $shiftIds)
                    ->whereNull('deleted_at')
                    ->selectRaw('
                        cashier_shift_id,
                        COALESCE(SUM(CASE WHEN status = ? THEN grand_total ELSE 0 END), 0) as total_sales,
                        COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as tx_count,
                        COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as voided_count
                    ', [$completed, $completed, $voided])
                    ->groupBy('cashier_shift_id')
                    ->get();

                foreach ($txAggs as $agg) {
                    $txByShift[(int) $agg->cashier_shift_id] = [
                        'total_sales' => round((float) $agg->total_sales, 2),
                        'tx_count' => (int) $agg->tx_count,
                        'voided_count' => (int) $agg->voided_count,
                    ];
                }
            }

            $retByShift = [];
            if (! empty($shiftIds) && Schema::hasTable('sales_returns') && Schema::hasColumn('sales_returns', 'cashier_shift_id')) {
                $retAggs = DB::table('sales_returns')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('cashier_shift_id', $shiftIds)
                    ->whereNull('deleted_at')
                    ->where('status', SalesReturnStatus::Completed->value)
                    ->selectRaw('cashier_shift_id, COALESCE(SUM(total_refund), 0) as total_refund')
                    ->groupBy('cashier_shift_id')
                    ->get();

                foreach ($retAggs as $rAgg) {
                    $retByShift[(int) $rAgg->cashier_shift_id] = round((float) $rAgg->total_refund, 2);
                }
            }

            $cashierMap = [];

            foreach ($rawShifts as $s) {
                $sid = (int) $s->id;
                $uid = (int) ($s->user_id ?? 0);
                $cashierName = (string) ($s->cashier_name ?? 'Kasir #'.$uid);
                $status = (string) $s->status;
                $isClosed = $status === 'closed';

                $txInfo = $txByShift[$sid] ?? ['total_sales' => 0.0, 'tx_count' => 0, 'voided_count' => 0];
                $retTotal = $retByShift[$sid] ?? 0.0;
                $variance = $isClosed && $s->variance !== null ? round((float) $s->variance, 2) : null;

                $totalShifts++;
                $totalSales += $txInfo['total_sales'];

                if ($isClosed) {
                    $closedShifts++;
                    if ($variance !== null) {
                        $totalVariance += $variance;
                        if ($variance < -0.01) {
                            $shortCount++;
                            $totalShortAmount += abs($variance);
                        } elseif ($variance > 0.01) {
                            $overCount++;
                            $totalOverAmount += $variance;
                        } else {
                            $balancedCount++;
                        }
                    }
                } else {
                    $openShifts++;
                }

                if (! isset($cashierMap[$uid])) {
                    $cashierMap[$uid] = [
                        'user_id' => $uid,
                        'cashier_name' => $cashierName,
                        'shift_count' => 0,
                        'tx_count' => 0,
                        'voided_count' => 0,
                        'total_sales' => 0.0,
                        'net_variance' => 0.0,
                        'short_count' => 0,
                        'over_count' => 0,
                    ];
                }
                $cashierMap[$uid]['shift_count']++;
                $cashierMap[$uid]['tx_count'] += $txInfo['tx_count'];
                $cashierMap[$uid]['voided_count'] += $txInfo['voided_count'];
                $cashierMap[$uid]['total_sales'] += $txInfo['total_sales'];
                if ($variance !== null) {
                    $cashierMap[$uid]['net_variance'] += $variance;
                    if ($variance < -0.01) {
                        $cashierMap[$uid]['short_count']++;
                    } elseif ($variance > 0.01) {
                        $cashierMap[$uid]['over_count']++;
                    }
                }

                $shifts[] = [
                    'id' => $sid,
                    'branch_name' => (string) ($s->branch_name ?? '—'),
                    'cashier_name' => $cashierName,
                    'closed_by_name' => $s->closed_by_name ? (string) $s->closed_by_name : null,
                    'status' => $status,
                    'opened_at' => Carbon::parse((string) $s->opened_at, 'UTC')->setTimezone($timezone)->format('Y-m-d H:i'),
                    'closed_at' => $s->closed_at ? Carbon::parse((string) $s->closed_at, 'UTC')->setTimezone($timezone)->format('Y-m-d H:i') : null,
                    'opening_cash' => round((float) ($s->opening_cash ?? 0), 2),
                    'expected_cash' => $s->expected_cash !== null ? round((float) $s->expected_cash, 2) : null,
                    'actual_cash' => $s->actual_cash !== null ? round((float) $s->actual_cash, 2) : null,
                    'variance' => $variance,
                    'tx_count' => $txInfo['tx_count'],
                    'voided_count' => $txInfo['voided_count'],
                    'total_sales' => $txInfo['total_sales'],
                    'returns_total' => $retTotal,
                ];
            }

            foreach ($cashierMap as $c) {
                $byCashier[] = [
                    'user_id' => $c['user_id'],
                    'cashier_name' => $c['cashier_name'],
                    'shift_count' => $c['shift_count'],
                    'tx_count' => $c['tx_count'],
                    'voided_count' => $c['voided_count'],
                    'total_sales' => round($c['total_sales'], 2),
                    'net_variance' => round($c['net_variance'], 2),
                    'short_count' => $c['short_count'],
                    'over_count' => $c['over_count'],
                ];
            }
            usort($byCashier, static fn (array $a, array $b): int => $b['total_sales'] <=> $a['total_sales']);
        }

        return [
            'merchant_name' => (string) $merchant->name,
            'period' => $this->formatPeriodMeta($period, $timezone),
            'filters' => [
                'branch_id' => $scope['requested_branch_id'],
                'branch_name' => $this->resolveBranchName($scope['branches'], $scope['requested_branch_id']),
                'search' => $search,
            ],
            'branches' => $scope['branches'],
            'summary' => [
                'total_shifts' => $totalShifts,
                'closed_shifts' => $closedShifts,
                'open_shifts' => $openShifts,
                'total_sales' => round($totalSales, 2),
                'total_variance' => round($totalVariance, 2),
                'short_shifts_count' => $shortCount,
                'over_shifts_count' => $overCount,
                'balanced_shifts_count' => $balancedCount,
                'total_short_amount' => round($totalShortAmount, 2),
                'total_over_amount' => round($totalOverAmount, 2),
            ],
            'by_cashier' => $byCashier,
            'shifts' => $shifts,
        ];
    }

    /**
     * Laporan 9 (Fase 3): Menu Engineering (BCG Matrix), Peak Hours Heatmap, Table Turnover & KDS SLA.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function fnbAnalytics(array $filters = []): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);
        $canViewProfit = $this->canViewProfit();

        $requestedBranchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $scope = $this->resolveBranchScope($merchantId, $requestedBranchId);
        $period = $this->resolvePeriod($filters, $timezone);
        $slaMinutes = 15;

        // 1. Menu Engineering (Kasavana & Smith 4-Quadrant BCG Matrix)
        $menuItems = [];
        $quadrantCounts = ['star' => 0, 'plowhorse' => 0, 'puzzle' => 0, 'dog' => 0];
        $avgUnitCm = 0.0;
        $popularityBenchmarkPct = 0.0;
        $totalMenuQty = 0.0;
        $totalMenuCm = 0.0;

        // 2. Peak Hours (7 days x 24 hours in merchant timezone)
        $dayNames = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];
        $hourly = [];
        for ($h = 0; $h < 24; $h++) {
            $hourly[$h] = ['hour' => $h, 'label' => sprintf('%02d:00', $h), 'tx_count' => 0, 'net_sales' => 0.0];
        }
        $heatmapGrid = [];
        foreach ($dayNames as $dow => $dName) {
            $cells = [];
            for ($h = 0; $h < 24; $h++) {
                $cells[$h] = ['hour' => $h, 'tx_count' => 0, 'net_sales' => 0.0];
            }
            $heatmapGrid[$dow] = ['day_of_week' => $dow, 'day_name' => $dName, 'tx_count' => 0, 'net_sales' => 0.0, 'hours' => $cells];
        }

        // 3. Table Turnover
        $turnoverDurations = [];
        $tableStatsMap = [];
        $dineInTxCount = 0;
        $dineInRevenue = 0.0;

        // 4. KDS SLA
        $kdsTotalTickets = 0;
        $kdsCompletedTickets = 0;
        $kdsOnTimeTickets = 0;
        $kdsPrepSum = 0.0;
        $kdsByStation = [];

        if (! empty($scope['branch_ids'])) {
            // A. Menu Engineering Query
            $hasProductCategories = Schema::hasTable('product_categories') && Schema::hasTable('categories');
            $itemQuery = DB::table('sales_transaction_items as sti')
                ->join('sales_transactions as st', 'st.id', '=', 'sti.sales_transaction_id')
                ->leftJoin('products as p', 'p.id', '=', 'sti.product_id')
                ->where('st.merchant_id', $merchantId)
                ->where('sti.merchant_id', $merchantId)
                ->whereIn('st.branch_id', $scope['branch_ids'])
                ->whereNull('st.deleted_at')
                ->where('st.status', SalesTransactionStatus::Completed->value)
                ->whereBetween('st.sold_at', [$period['start_utc'], $period['end_utc']]);

            if ($hasProductCategories) {
                $primaryCatSub = DB::table('product_categories')
                    ->selectRaw('product_id, COALESCE(MAX(CASE WHEN is_primary THEN category_id END), MIN(category_id)) as category_id')
                    ->groupBy('product_id');

                $itemQuery->leftJoinSub($primaryCatSub, 'pc', 'pc.product_id', '=', 'p.id')
                    ->leftJoin('categories as c', 'c.id', '=', 'pc.category_id');
                $catExpr = "COALESCE(c.name, 'Tanpa Kategori')";
            } else {
                $catExpr = "'Tanpa Kategori'";
            }

            $rawMenu = $itemQuery
                ->selectRaw("
                    COALESCE(sti.product_id, 0) as product_id,
                    COALESCE(p.name, sti.product_name, 'Menu Terhapus') as product_name,
                    {$catExpr} as category_name,
                    COALESCE(SUM(sti.quantity), 0) as qty_sold,
                    COALESCE(SUM(sti.subtotal - COALESCE(sti.order_discount_allocated, 0)), 0) as net_sales,
                    COALESCE(SUM(sti.total_cogs), 0) as total_cogs
                ")
                ->groupByRaw("COALESCE(sti.product_id, 0), COALESCE(p.name, sti.product_name, 'Menu Terhapus'), {$catExpr}")
                ->havingRaw('SUM(sti.quantity) > 0')
                ->orderByDesc('qty_sold')
                ->get();

            $rawMenuList = [];
            foreach ($rawMenu as $rm) {
                $qty = round((float) $rm->qty_sold, 4);
                $net = round((float) $rm->net_sales, 2);
                $cogs = round((float) $rm->total_cogs, 2);
                $cmTotal = round($net - $cogs, 2);
                $totalMenuQty += $qty;
                $totalMenuCm += $cmTotal;

                $rawMenuList[] = [
                    'product_id' => (int) $rm->product_id,
                    'product_name' => (string) $rm->product_name,
                    'category_name' => (string) $rm->category_name,
                    'qty_sold' => $qty,
                    'net_sales' => $net,
                    'total_cogs' => $cogs,
                    'cm_total' => $cmTotal,
                ];
            }

            $menuCount = count($rawMenuList);
            $avgUnitCm = $totalMenuQty > 0 ? round($totalMenuCm / $totalMenuQty, 2) : 0.0;
            $popularityBenchmarkPct = $menuCount > 0 ? round((100 / $menuCount) * 0.70, 2) : 0.0;

            foreach ($rawMenuList as $m) {
                $mixPct = $totalMenuQty > 0 ? round(($m['qty_sold'] / $totalMenuQty) * 100, 2) : 0.0;
                $avgPrice = $m['qty_sold'] > 0 ? round($m['net_sales'] / $m['qty_sold'], 2) : 0.0;
                $avgCost = $m['qty_sold'] > 0 ? round($m['total_cogs'] / $m['qty_sold'], 2) : 0.0;
                $unitCm = round($avgPrice - $avgCost, 2);
                $marginPct = $m['net_sales'] > 0 ? round(($m['cm_total'] / $m['net_sales']) * 100, 1) : 0.0;

                $isPopular = $mixPct >= $popularityBenchmarkPct;
                $isHighMargin = $unitCm >= $avgUnitCm;

                $quadrant = null;
                $quadrantLabel = null;
                $recommendation = null;

                if ($canViewProfit) {
                    if ($isPopular && $isHighMargin) {
                        $quadrant = 'star';
                        $quadrantLabel = 'Stars';
                        $recommendation = 'Pertahankan kualitas, porsi, dan visibilitas unggulan.';
                    } elseif ($isPopular && ! $isHighMargin) {
                        $quadrant = 'plowhorse';
                        $quadrantLabel = 'Plowhorses';
                        $recommendation = 'Optimasi HPP resep, tambah modifier upsell, atau sesuaikan harga.';
                    } elseif (! $isPopular && $isHighMargin) {
                        $quadrant = 'puzzle';
                        $quadrantLabel = 'Puzzles';
                        $recommendation = 'Dorong promosi, jadikan rekomendasi kasir atau highlight Menu QR.';
                    } else {
                        $quadrant = 'dog';
                        $quadrantLabel = 'Dogs';
                        $recommendation = 'Evaluasi ulang resep/harga atau pertimbangkan hapus dari menu.';
                    }
                    $quadrantCounts[$quadrant]++;
                }

                $menuItems[] = [
                    'product_id' => $m['product_id'],
                    'product_name' => $m['product_name'],
                    'category_name' => $m['category_name'],
                    'qty_sold' => $m['qty_sold'],
                    'mix_pct' => $mixPct,
                    'avg_price' => $avgPrice,
                    'net_sales' => $m['net_sales'],
                    'avg_cost' => $canViewProfit ? $avgCost : null,
                    'unit_cm' => $canViewProfit ? $unitCm : null,
                    'total_cogs' => $canViewProfit ? $m['total_cogs'] : null,
                    'cm_total' => $canViewProfit ? $m['cm_total'] : null,
                    'margin_pct' => $canViewProfit ? $marginPct : null,
                    'quadrant' => $quadrant,
                    'quadrant_label' => $quadrantLabel,
                    'recommendation' => $recommendation,
                ];
            }

            // B. Peak Hours + Table Turnover Query
            $hasOrderType = Schema::hasColumn('sales_transactions', 'order_type');
            $hasDiningTable = Schema::hasColumn('sales_transactions', 'dining_table_id');
            $hasDiningTablesTable = Schema::hasTable('dining_tables');

            $txQuery = DB::table('sales_transactions as st')
                ->where('st.merchant_id', $merchantId)
                ->whereIn('st.branch_id', $scope['branch_ids'])
                ->whereNull('st.deleted_at')
                ->where('st.status', SalesTransactionStatus::Completed->value)
                ->whereBetween('st.sold_at', [$period['start_utc'], $period['end_utc']]);

            if ($hasDiningTable && $hasDiningTablesTable) {
                $txQuery->leftJoin('dining_tables as dt', 'dt.id', '=', 'st.dining_table_id');
            }

            $txSelect = ['st.id', 'st.grand_total', 'st.created_at', 'st.sold_at'];
            $txSelect[] = $hasOrderType ? 'st.order_type' : DB::raw("'retail' as order_type");
            $txSelect[] = $hasDiningTable ? 'st.dining_table_id' : DB::raw('NULL as dining_table_id');
            if ($hasDiningTable && $hasDiningTablesTable) {
                $txSelect[] = 'dt.code as table_code';
                $txSelect[] = 'dt.name as table_name';
            }

            $txRows = $txQuery->select($txSelect)->get();

            foreach ($txRows as $tx) {
                $soldLocal = Carbon::parse((string) $tx->sold_at, 'UTC')->setTimezone($timezone);
                $hour = (int) $soldLocal->format('G');
                $dow = (int) $soldLocal->format('N'); // 1 (Mon) .. 7 (Sun)
                $amt = round((float) $tx->grand_total, 2);

                $hourly[$hour]['tx_count']++;
                $hourly[$hour]['net_sales'] += $amt;

                $heatmapGrid[$dow]['tx_count']++;
                $heatmapGrid[$dow]['net_sales'] += $amt;
                $heatmapGrid[$dow]['hours'][$hour]['tx_count']++;
                $heatmapGrid[$dow]['hours'][$hour]['net_sales'] += $amt;

                if ($tx->order_type === 'dine_in' && $tx->dining_table_id !== null) {
                    $dineInTxCount++;
                    $dineInRevenue += $amt;

                    $tid = (int) $tx->dining_table_id;
                    $tLabel = trim((string) ($tx->table_name ?? $tx->table_code ?? 'Meja #'.$tid));
                    if (! isset($tableStatsMap[$tid])) {
                        $tableStatsMap[$tid] = [
                            'table_id' => $tid,
                            'table_label' => $tLabel,
                            'tx_count' => 0,
                            'total_sales' => 0.0,
                            'durations' => [],
                        ];
                    }
                    $tableStatsMap[$tid]['tx_count']++;
                    $tableStatsMap[$tid]['total_sales'] += $amt;

                    if ($tx->created_at && $tx->sold_at) {
                        $startTs = Carbon::parse((string) $tx->created_at, 'UTC');
                        $endTs = Carbon::parse((string) $tx->sold_at, 'UTC');
                        $mins = $startTs->diffInSeconds($endTs, false) / 60;
                        if ($mins >= 1 && $mins <= 480) {
                            $roundedMins = round($mins, 1);
                            $turnoverDurations[] = $roundedMins;
                            $tableStatsMap[$tid]['durations'][] = $roundedMins;
                        }
                    }
                }
            }

            // C. KDS SLA Query
            if (Schema::hasTable('kitchen_tickets')) {
                $hasStations = Schema::hasTable('kitchen_stations');
                $kdsQuery = DB::table('kitchen_tickets as kt')
                    ->where('kt.merchant_id', $merchantId)
                    ->whereIn('kt.branch_id', $scope['branch_ids'])
                    ->where('kt.status', '!=', 'voided')
                    ->whereBetween('kt.sent_at', [$period['start_utc'], $period['end_utc']]);

                if ($hasStations) {
                    $kdsQuery->leftJoin('kitchen_stations as ks', 'ks.id', '=', 'kt.kitchen_station_id');
                }

                $kdsRows = $kdsQuery->select([
                    'kt.id',
                    'kt.kitchen_station_id',
                    'kt.sent_at',
                    'kt.ready_at',
                    $hasStations ? DB::raw("COALESCE(ks.name, 'Dapur Utama') as station_name") : DB::raw("'Dapur Utama' as station_name"),
                ])->get();

                $stationMap = [];
                foreach ($kdsRows as $kr) {
                    $kdsTotalTickets++;
                    $stKey = (int) ($kr->kitchen_station_id ?? 0);
                    $stName = (string) $kr->station_name;

                    if (! isset($stationMap[$stKey])) {
                        $stationMap[$stKey] = [
                            'station_id' => $stKey,
                            'station_name' => $stName,
                            'total_tickets' => 0,
                            'completed_tickets' => 0,
                            'on_time_tickets' => 0,
                            'prep_sum' => 0.0,
                        ];
                    }
                    $stationMap[$stKey]['total_tickets']++;

                    if ($kr->sent_at && $kr->ready_at) {
                        $mins = Carbon::parse((string) $kr->sent_at, 'UTC')
                            ->diffInSeconds(Carbon::parse((string) $kr->ready_at, 'UTC'), false) / 60;
                        if ($mins >= 0 && $mins <= 240) {
                            $kdsCompletedTickets++;
                            $kdsPrepSum += $mins;
                            $stationMap[$stKey]['completed_tickets']++;
                            $stationMap[$stKey]['prep_sum'] += $mins;
                            if ($mins <= $slaMinutes) {
                                $kdsOnTimeTickets++;
                                $stationMap[$stKey]['on_time_tickets']++;
                            }
                        }
                    }
                }

                foreach ($stationMap as $st) {
                    $comp = $st['completed_tickets'];
                    $kdsByStation[] = [
                        'station_id' => $st['station_id'],
                        'station_name' => $st['station_name'],
                        'total_tickets' => $st['total_tickets'],
                        'completed_tickets' => $comp,
                        'avg_prep_minutes' => $comp > 0 ? round($st['prep_sum'] / $comp, 1) : 0.0,
                        'on_time_rate_pct' => $comp > 0 ? round(($st['on_time_tickets'] / $comp) * 100, 1) : 0.0,
                    ];
                }
                usort($kdsByStation, static fn (array $a, array $b): int => $b['total_tickets'] <=> $a['total_tickets']);
            }
        }

        // Format Peak Hours
        $peakHourRow = null;
        foreach ($hourly as &$hRow) {
            $hRow['net_sales'] = round($hRow['net_sales'], 2);
            if ($peakHourRow === null || $hRow['tx_count'] > $peakHourRow['tx_count']) {
                $peakHourRow = $hRow;
            }
        }
        unset($hRow);

        $heatmapOut = [];
        $peakDayRow = null;
        $maxCellTx = 0;
        foreach ($heatmapGrid as $dayRow) {
            $dayRow['net_sales'] = round($dayRow['net_sales'], 2);
            $hoursArr = [];
            foreach ($dayRow['hours'] as $cell) {
                $cell['net_sales'] = round($cell['net_sales'], 2);
                if ($cell['tx_count'] > $maxCellTx) {
                    $maxCellTx = $cell['tx_count'];
                }
                $hoursArr[] = $cell;
            }
            $dayRow['hours'] = $hoursArr;
            if ($peakDayRow === null || $dayRow['tx_count'] > $peakDayRow['tx_count']) {
                $peakDayRow = ['day_name' => $dayRow['day_name'], 'tx_count' => $dayRow['tx_count'], 'net_sales' => $dayRow['net_sales']];
            }
            $heatmapOut[] = $dayRow;
        }

        // Format Table Turnover
        sort($turnoverDurations);
        $durCount = count($turnoverDurations);
        $avgTurnover = $durCount > 0 ? round(array_sum($turnoverDurations) / $durCount, 1) : 0.0;
        $medianTurnover = $durCount > 0 ? $turnoverDurations[(int) floor($durCount / 2)] : 0.0;

        $byTable = [];
        foreach ($tableStatsMap as $ts) {
            $dCnt = count($ts['durations']);
            $byTable[] = [
                'table_id' => $ts['table_id'],
                'table_label' => $ts['table_label'],
                'tx_count' => $ts['tx_count'],
                'total_sales' => round($ts['total_sales'], 2),
                'avg_check' => $ts['tx_count'] > 0 ? round($ts['total_sales'] / $ts['tx_count'], 2) : 0.0,
                'avg_turnover_minutes' => $dCnt > 0 ? round(array_sum($ts['durations']) / $dCnt, 1) : 0.0,
            ];
        }
        usort($byTable, static fn (array $a, array $b): int => $b['total_sales'] <=> $a['total_sales']);

        return [
            'merchant_name' => (string) $merchant->name,
            'period' => $this->formatPeriodMeta($period, $timezone),
            'filters' => [
                'branch_id' => $scope['requested_branch_id'],
                'branch_name' => $this->resolveBranchName($scope['branches'], $scope['requested_branch_id']),
                'sla_minutes' => $slaMinutes,
            ],
            'can_view_profit' => $canViewProfit,
            'branches' => $scope['branches'],
            'menu_engineering' => [
                'total_menu_items' => count($menuItems),
                'total_qty_sold' => round($totalMenuQty, 4),
                'avg_unit_cm' => $canViewProfit ? $avgUnitCm : null,
                'popularity_benchmark_pct' => $popularityBenchmarkPct,
                'quadrant_counts' => $canViewProfit ? $quadrantCounts : null,
                'items' => $menuItems,
            ],
            'peak_hours' => [
                'peak_hour' => $peakHourRow && $peakHourRow['tx_count'] > 0 ? $peakHourRow : null,
                'peak_day' => $peakDayRow && $peakDayRow['tx_count'] > 0 ? $peakDayRow : null,
                'max_cell_tx' => $maxCellTx,
                'by_hour' => array_values($hourly),
                'heatmap' => $heatmapOut,
            ],
            'table_turnover' => [
                'dine_in_tx_count' => $dineInTxCount,
                'dine_in_revenue' => round($dineInRevenue, 2),
                'avg_check' => $dineInTxCount > 0 ? round($dineInRevenue / $dineInTxCount, 2) : 0.0,
                'avg_turnover_minutes' => $avgTurnover,
                'median_turnover_minutes' => $medianTurnover,
                'by_table' => array_slice($byTable, 0, 50),
            ],
            'kds_sla' => [
                'sla_target_minutes' => $slaMinutes,
                'total_tickets' => $kdsTotalTickets,
                'completed_tickets' => $kdsCompletedTickets,
                'avg_prep_minutes' => $kdsCompletedTickets > 0 ? round($kdsPrepSum / $kdsCompletedTickets, 1) : 0.0,
                'on_time_rate_pct' => $kdsCompletedTickets > 0 ? round(($kdsOnTimeTickets / $kdsCompletedTickets) * 100, 1) : 0.0,
                'by_station' => $kdsByStation,
            ],
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<string, float|int>
     */
    private function aggregateSummaryWindow(int $merchantId, array $branchIds, Carbon $startUtc, Carbon $endUtc): array
    {
        if (empty($branchIds)) {
            return [
                'gross_sales' => 0.0,
                'subtotal' => 0.0,
                'discount_total' => 0.0,
                'service_charge_total' => 0.0,
                'tax_total' => 0.0,
                'returns_total' => 0.0,
                'net_sales' => 0.0,
                'net_sales_excl_tax' => 0.0,
                'net_cogs' => 0.0,
                'gross_profit' => 0.0,
                'gross_margin_pct' => 0.0,
                'transaction_count' => 0,
                'voided_count' => 0,
                'aov' => 0.0,
            ];
        }

        $completed = SalesTransactionStatus::Completed->value;
        $voided = SalesTransactionStatus::Voided->value;
        $hasSc = Schema::hasColumn('sales_transactions', 'service_charge_amount');
        $scExpr = $hasSc
            ? 'COALESCE(SUM(CASE WHEN status = ? THEN service_charge_amount ELSE 0 END), 0)'
            : '0';
        $bindings = $hasSc
            ? [$completed, $completed, $completed, $completed, $completed, $completed, $completed, $voided]
            : [$completed, $completed, $completed, $completed, $completed, $completed, $voided];

        $tx = DB::table('sales_transactions')
            ->where('merchant_id', $merchantId)
            ->whereIn('branch_id', $branchIds)
            ->whereNull('deleted_at')
            ->whereBetween('sold_at', [$startUtc, $endUtc])
            ->selectRaw("
                COALESCE(SUM(CASE WHEN status = ? THEN grand_total ELSE 0 END), 0) as gross_sales,
                COALESCE(SUM(CASE WHEN status = ? THEN subtotal ELSE 0 END), 0) as subtotal,
                COALESCE(SUM(CASE WHEN status = ? THEN discount_amount ELSE 0 END), 0) as order_discount,
                {$scExpr} as service_charge_total,
                COALESCE(SUM(CASE WHEN status = ? THEN tax_amount ELSE 0 END), 0) as tax_total,
                COALESCE(SUM(CASE WHEN status = ? THEN total_cogs ELSE 0 END), 0) as total_cogs,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as tx_count,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as voided_count
            ", $bindings)
            ->first();

        $itemDiscount = (float) (DB::table('sales_transaction_items as sti')
            ->join('sales_transactions as st', 'st.id', '=', 'sti.sales_transaction_id')
            ->where('st.merchant_id', $merchantId)
            ->where('sti.merchant_id', $merchantId)
            ->whereIn('st.branch_id', $branchIds)
            ->whereNull('st.deleted_at')
            ->where('st.status', $completed)
            ->whereBetween('st.sold_at', [$startUtc, $endUtc])
            ->sum('sti.discount_amount'));

        $returnsNet = 0.0;
        $returnTax = 0.0;
        $returnCogsReversed = 0.0;

        if (Schema::hasTable('sales_returns')) {
            $ret = DB::table('sales_returns')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $branchIds)
                ->whereNull('deleted_at')
                ->where('status', SalesReturnStatus::Completed->value)
                ->whereBetween('returned_at', [$startUtc, $endUtc])
                ->selectRaw('
                    COALESCE(SUM(CASE WHEN total_refund > COALESCE(exchange_total, 0) THEN total_refund - COALESCE(exchange_total, 0) ELSE 0 END), 0) as returns_net,
                    COALESCE(SUM(tax_amount), 0) as return_tax,
                    COALESCE(SUM(COALESCE(total_cogs_reversed, 0) - COALESCE(total_cogs_exchange, 0)), 0) as net_cogs_reversed
                ')
                ->first();

            $returnsNet = round((float) ($ret->returns_net ?? 0), 2);
            $returnTax = round((float) ($ret->return_tax ?? 0), 2);
            $returnCogsReversed = round((float) ($ret->net_cogs_reversed ?? 0), 2);
        }

        $grossSales = round((float) ($tx->gross_sales ?? 0), 2);
        $subtotal = round((float) ($tx->subtotal ?? 0), 2);
        $discountTotal = round((float) ($tx->order_discount ?? 0) + $itemDiscount, 2);
        $serviceChargeTotal = round((float) ($tx->service_charge_total ?? 0), 2);
        $taxTotal = round((float) ($tx->tax_total ?? 0), 2);
        $netTax = round($taxTotal - $returnTax, 2);

        $netSales = round($grossSales - $returnsNet, 2);
        $netSalesExclTax = round($netSales - $netTax, 2);
        $netCogs = round((float) ($tx->total_cogs ?? 0) - $returnCogsReversed, 2);
        $grossProfit = round($netSalesExclTax - $netCogs, 2);
        $grossMarginPct = $netSalesExclTax > 0 ? round(($grossProfit / $netSalesExclTax) * 100, 1) : 0.0;

        $txCount = (int) ($tx->tx_count ?? 0);
        $aov = $txCount > 0 ? round($netSales / $txCount, 2) : 0.0;

        return [
            'gross_sales' => $grossSales,
            'subtotal' => $subtotal,
            'discount_total' => $discountTotal,
            'service_charge_total' => $serviceChargeTotal,
            'tax_total' => $taxTotal,
            'returns_total' => $returnsNet,
            'net_sales' => $netSales,
            'net_sales_excl_tax' => $netSalesExclTax,
            'net_cogs' => $netCogs,
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $grossMarginPct,
            'transaction_count' => $txCount,
            'voided_count' => (int) ($tx->voided_count ?? 0),
            'aov' => $aov,
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<int, array<string, mixed>>
     */
    private function buildSummarySeries(
        int $merchantId,
        array $branchIds,
        Carbon $startUtc,
        Carbon $endUtc,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        string $groupBy,
        bool $canViewProfit,
    ): array {
        $buckets = [];
        $cursor = Carbon::createFromFormat('Y-m-d', $dateFrom, $timezone)->startOfDay();
        $end = Carbon::createFromFormat('Y-m-d', $dateTo, $timezone)->startOfDay();

        while ($cursor->lte($end)) {
            $key = $groupBy === 'month' ? $cursor->format('Y-m') : $cursor->format('Y-m-d');
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'period' => $key,
                    'label' => $groupBy === 'month' ? $cursor->translatedFormat('M Y') : $cursor->format('d/m'),
                    'tx_count' => 0,
                    'gross_sales' => 0.0,
                    'discount_total' => 0.0,
                    'returns_total' => 0.0,
                    'tax_total' => 0.0,
                    'return_tax' => 0.0,
                    'service_charge_total' => 0.0,
                    'total_cogs' => 0.0,
                    'return_cogs' => 0.0,
                ];
            }

            if ($groupBy === 'month') {
                $cursor->addMonthNoOverflow()->startOfMonth();
            } else {
                $cursor->addDay();
            }
        }

        if (! empty($branchIds)) {
            $hasSc = Schema::hasColumn('sales_transactions', 'service_charge_amount');
            $txRows = DB::table('sales_transactions')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $branchIds)
                ->whereNull('deleted_at')
                ->where('status', SalesTransactionStatus::Completed->value)
                ->whereBetween('sold_at', [$startUtc, $endUtc])
                ->select([
                    'id',
                    'sold_at',
                    'grand_total',
                    'discount_amount',
                    'tax_amount',
                    'total_cogs',
                    $hasSc ? 'service_charge_amount' : DB::raw('0 as service_charge_amount'),
                ])
                ->get();

            $itemDiscountsByTx = DB::table('sales_transaction_items')
                ->where('merchant_id', $merchantId)
                ->whereIn('sales_transaction_id', $txRows->pluck('id')->all() ?: [-1])
                ->selectRaw('sales_transaction_id, COALESCE(SUM(discount_amount), 0) as item_discount')
                ->groupBy('sales_transaction_id')
                ->pluck('item_discount', 'sales_transaction_id');

            foreach ($txRows as $tx) {
                $local = Carbon::parse((string) $tx->sold_at, 'UTC')->setTimezone($timezone);
                $key = $groupBy === 'month' ? $local->format('Y-m') : $local->format('Y-m-d');
                if (! isset($buckets[$key])) {
                    continue;
                }

                $buckets[$key]['tx_count']++;
                $buckets[$key]['gross_sales'] += (float) $tx->grand_total;
                $buckets[$key]['discount_total'] += (float) $tx->discount_amount + (float) ($itemDiscountsByTx[$tx->id] ?? 0);
                $buckets[$key]['tax_total'] += (float) $tx->tax_amount;
                $buckets[$key]['service_charge_total'] += (float) $tx->service_charge_amount;
                $buckets[$key]['total_cogs'] += (float) $tx->total_cogs;
            }

            if (Schema::hasTable('sales_returns')) {
                $retRows = DB::table('sales_returns')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('branch_id', $branchIds)
                    ->whereNull('deleted_at')
                    ->where('status', SalesReturnStatus::Completed->value)
                    ->whereBetween('returned_at', [$startUtc, $endUtc])
                    ->select(['returned_at', 'total_refund', 'exchange_total', 'tax_amount', 'total_cogs_reversed', 'total_cogs_exchange'])
                    ->get();

                foreach ($retRows as $ret) {
                    $local = Carbon::parse((string) $ret->returned_at, 'UTC')->setTimezone($timezone);
                    $key = $groupBy === 'month' ? $local->format('Y-m') : $local->format('Y-m-d');
                    if (! isset($buckets[$key])) {
                        continue;
                    }

                    $netRefund = max(0.0, (float) $ret->total_refund - (float) ($ret->exchange_total ?? 0));
                    $buckets[$key]['returns_total'] += $netRefund;
                    $buckets[$key]['return_tax'] += (float) $ret->tax_amount;
                    $buckets[$key]['return_cogs'] += (float) ($ret->total_cogs_reversed ?? 0) - (float) ($ret->total_cogs_exchange ?? 0);
                }
            }
        }

        $series = [];
        foreach ($buckets as $b) {
            $gross = round($b['gross_sales'], 2);
            $returns = round($b['returns_total'], 2);
            $net = round($gross - $returns, 2);
            $tax = round($b['tax_total'] - $b['return_tax'], 2);
            $cogs = round($b['total_cogs'] - $b['return_cogs'], 2);
            $profit = round(($net - $tax) - $cogs, 2);

            $series[] = [
                'period' => $b['period'],
                'label' => $b['label'],
                'tx_count' => $b['tx_count'],
                'gross_sales' => $gross,
                'discount_total' => round($b['discount_total'], 2),
                'returns_total' => $returns,
                'tax_total' => round($b['tax_total'], 2),
                'service_charge_total' => round($b['service_charge_total'], 2),
                'net_sales' => $net,
                'total_cogs' => $canViewProfit ? $cogs : null,
                'gross_profit' => $canViewProfit ? $profit : null,
            ];
        }

        return $series;
    }

    /**
     * @param  array<int, array{id: int, code: string, name: string, is_main: bool}>  $branches
     * @return array<int, array<string, mixed>>
     */
    private function buildBranchBreakdown(
        int $merchantId,
        array $branches,
        Carbon $startUtc,
        Carbon $endUtc,
        bool $canViewProfit,
    ): array {
        $rows = [];
        foreach ($branches as $branch) {
            $agg = $this->aggregateSummaryWindow($merchantId, [$branch['id']], $startUtc, $endUtc);
            $rows[] = [
                'branch_id' => $branch['id'],
                'branch_name' => $branch['name'],
                'tx_count' => $agg['transaction_count'],
                'gross_sales' => $agg['gross_sales'],
                'discount_total' => $agg['discount_total'],
                'returns_total' => $agg['returns_total'],
                'net_sales' => $agg['net_sales'],
                'tax_total' => $agg['tax_total'],
                'total_cogs' => $canViewProfit ? $agg['net_cogs'] : null,
                'gross_profit' => $canViewProfit ? $agg['gross_profit'] : null,
                'gross_margin_pct' => $canViewProfit ? $agg['gross_margin_pct'] : null,
                'average_order_value' => $agg['aov'],
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['net_sales'] <=> $a['net_sales']);

        return $rows;
    }

    /**
     * @return array{
     *     requested_branch_id: int|null,
     *     branch_ids: array<int, int>,
     *     branches: array<int, array{id: int, code: string, name: string, is_main: bool}>
     * }
     */
    private function resolveBranchScope(int $merchantId, ?int $requestedBranchId): array
    {
        $user = Auth::guard('merchant')->user();
        $isOwner = $user instanceof User && $user->hasRole('owner');
        $isAllBranches = $isOwner || ($user instanceof User && (bool) $user->is_all_branches);

        $query = Branch::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderByDesc('is_main')
            ->orderBy('name');

        if (! $isAllBranches && $user instanceof User) {
            $assignedBranchIds = DB::table('user_branches')
                ->where('user_id', $user->id)
                ->pluck('branch_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $query->whereIn('id', $assignedBranchIds ?: [-1]);
        }

        $branchesCollection = $query->get(['id', 'code', 'name', 'is_main']);
        $allowedIds = $branchesCollection->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();

        $branches = $branchesCollection->map(static fn (Branch $b): array => [
            'id' => (int) $b->id,
            'code' => (string) ($b->code ?? ''),
            'name' => (string) $b->name,
            'is_main' => (bool) $b->is_main,
        ])->values()->all();

        if ($requestedBranchId !== null) {
            if (! in_array($requestedBranchId, $allowedIds, true)) {
                abort(403, 'Anda tidak memiliki akses ke cabang yang diminta.');
            }

            return [
                'requested_branch_id' => $requestedBranchId,
                'branch_ids' => [$requestedBranchId],
                'branches' => $branches,
            ];
        }

        return [
            'requested_branch_id' => null,
            'branch_ids' => $allowedIds,
            'branches' => $branches,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     date_from: string,
     *     date_to: string,
     *     prev_date_from: string,
     *     prev_date_to: string,
     *     days: int,
     *     start_utc: Carbon,
     *     end_utc: Carbon,
     *     prev_start_utc: Carbon,
     *     prev_end_utc: Carbon
     * }
     */
    private function resolvePeriod(array $filters, string $timezone): array
    {
        $nowLocal = Carbon::now($timezone);
        $dateFrom = is_string($filters['date_from'] ?? null) && $filters['date_from'] !== ''
            ? $filters['date_from']
            : $nowLocal->copy()->startOfMonth()->format('Y-m-d');
        $dateTo = is_string($filters['date_to'] ?? null) && $filters['date_to'] !== ''
            ? $filters['date_to']
            : $nowLocal->format('Y-m-d');

        $startLocal = Carbon::createFromFormat('Y-m-d', $dateFrom, $timezone)->startOfDay();
        $endLocal = Carbon::createFromFormat('Y-m-d', $dateTo, $timezone)->endOfDay();

        $days = (int) $startLocal->copy()->startOfDay()->diffInDays($endLocal->copy()->startOfDay()) + 1;
        $prevEndLocal = $startLocal->copy()->subDay()->endOfDay();
        $prevStartLocal = $prevEndLocal->copy()->subDays($days - 1)->startOfDay();

        return [
            'date_from' => $startLocal->format('Y-m-d'),
            'date_to' => $endLocal->format('Y-m-d'),
            'prev_date_from' => $prevStartLocal->format('Y-m-d'),
            'prev_date_to' => $prevEndLocal->format('Y-m-d'),
            'days' => $days,
            'start_utc' => $startLocal->copy()->utc(),
            'end_utc' => $endLocal->copy()->utc(),
            'prev_start_utc' => $prevStartLocal->copy()->utc(),
            'prev_end_utc' => $prevEndLocal->copy()->utc(),
        ];
    }

    /**
     * @param  array<string, mixed>  $period
     * @return array<string, mixed>
     */
    private function formatPeriodMeta(array $period, string $timezone): array
    {
        return [
            'date_from' => $period['date_from'],
            'date_to' => $period['date_to'],
            'prev_date_from' => $period['prev_date_from'],
            'prev_date_to' => $period['prev_date_to'],
            'days' => $period['days'],
            'timezone' => $timezone,
        ];
    }

    /**
     * @param  array<int, array{id: int, code: string, name: string, is_main: bool}>  $branches
     */
    private function resolveBranchName(array $branches, ?int $branchId): string
    {
        if ($branchId === null) {
            return 'Semua Cabang';
        }

        foreach ($branches as $b) {
            if ($b['id'] === $branchId) {
                return $b['name'];
            }
        }

        return 'Cabang #'.$branchId;
    }

    private function canViewProfit(): bool
    {
        $user = Auth::guard('merchant')->user();
        if (! $user instanceof User) {
            return false;
        }

        return $user->hasRole('owner') || $user->can('sales.report');
    }

    private function resolveMerchantTimezone(int $merchantId, ?string $merchantTimezone): string
    {
        if (Schema::hasTable('merchant_settings')) {
            $settingTz = DB::table('merchant_settings')
                ->where('merchant_id', $merchantId)
                ->where('key', 'general.timezone')
                ->value('value');

            if (is_string($settingTz) && trim($settingTz, '" ') !== '') {
                return trim($settingTz, '" ');
            }
        }

        if (is_string($merchantTimezone) && trim($merchantTimezone) !== '') {
            return trim($merchantTimezone);
        }

        return 'Asia/Jakarta';
    }

    private function deltaPct(float $current, float $previous): ?float
    {
        if (abs($previous) < 0.0001) {
            return abs($current) < 0.0001 ? 0.0 : null;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }
}
