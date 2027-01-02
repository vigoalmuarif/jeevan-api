<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Operational\Models\Branch;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\User\Models\User;

class PurchaseReportService
{
    /**
     * Laporan Rekap Pembelian per Supplier & Produk (Purchase Summary Report).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters = []): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);

        $requestedBranchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $requestedSupplierId = isset($filters['supplier_id']) && $filters['supplier_id'] !== ''
            ? (int) $filters['supplier_id']
            : null;
        $scope = $this->resolveBranchScope($merchantId, $requestedBranchId);
        $search = trim((string) ($filters['search'] ?? ''));

        $nowLocal = Carbon::now($timezone);
        $dateFrom = is_string($filters['date_from'] ?? null) && $filters['date_from'] !== ''
            ? $filters['date_from']
            : $nowLocal->copy()->startOfMonth()->format('Y-m-d');
        $dateTo = is_string($filters['date_to'] ?? null) && $filters['date_to'] !== ''
            ? $filters['date_to']
            : $nowLocal->format('Y-m-d');

        $suppliersList = Schema::hasTable('suppliers')
            ? DB::table('suppliers')
                ->where('merchant_id', $merchantId)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn ($s): array => ['id' => (int) $s->id, 'name' => (string) $s->name])
                ->values()
                ->all()
            : [];

        $bySupplier = [];
        $byProduct = [];
        $invoiceCount = 0;
        $grossPurchase = 0.0;
        $discountTotal = 0.0;
        $taxTotal = 0.0;
        $returnTotal = 0.0;
        $paidTotal = 0.0;
        $outstandingTotal = 0.0;

        if (! empty($scope['branch_ids']) && Schema::hasTable('purchase_invoices')) {
            $posted = DocumentStatus::Posted->value;

            // 1. Agregasi per supplier dari purchase_invoices
            $invQuery = DB::table('purchase_invoices as pi')
                ->leftJoin('suppliers as s', 's.id', '=', 'pi.supplier_id')
                ->where('pi.merchant_id', $merchantId)
                ->whereIn('pi.branch_id', $scope['branch_ids'])
                ->whereNull('pi.deleted_at')
                ->where('pi.status', $posted)
                ->whereBetween('pi.invoice_date', [$dateFrom, $dateTo]);

            if ($requestedSupplierId !== null) {
                $invQuery->where('pi.supplier_id', $requestedSupplierId);
            }

            if ($search !== '') {
                $like = '%'.strtolower($search).'%';
                $invQuery->whereRaw("LOWER(COALESCE(s.name, '')) LIKE ?", [$like]);
            }

            $rawSuppliers = $invQuery
                ->selectRaw("
                    COALESCE(pi.supplier_id, 0) as supplier_id,
                    COALESCE(s.name, 'Supplier Terhapus') as supplier_name,
                    COUNT(pi.id) as invoice_count,
                    COALESCE(SUM(pi.grand_total), 0) as gross_purchase,
                    COALESCE(SUM(pi.discount_amount), 0) as discount_total,
                    COALESCE(SUM(pi.tax_amount), 0) as tax_total,
                    COALESCE(SUM(pi.paid_amount), 0) as paid_total,
                    COALESCE(SUM(pi.grand_total - pi.paid_amount), 0) as outstanding_balance
                ")
                ->groupByRaw("COALESCE(pi.supplier_id, 0), COALESCE(s.name, 'Supplier Terhapus')")
                ->get();

            // 2. Agregasi retur pembelian per supplier
            $returnsBySupplier = [];
            if (Schema::hasTable('purchase_returns')) {
                $retQuery = DB::table('purchase_returns as pr')
                    ->where('pr.merchant_id', $merchantId)
                    ->whereIn('pr.branch_id', $scope['branch_ids'])
                    ->whereNull('pr.deleted_at')
                    ->where('pr.status', $posted)
                    ->whereBetween('pr.return_date', [$dateFrom, $dateTo]);

                if ($requestedSupplierId !== null) {
                    $retQuery->where('pr.supplier_id', $requestedSupplierId);
                }

                $rawReturns = $retQuery
                    ->selectRaw('COALESCE(pr.supplier_id, 0) as supplier_id, COALESCE(SUM(pr.grand_total), 0) as return_total')
                    ->groupByRaw('COALESCE(pr.supplier_id, 0)')
                    ->get();

                foreach ($rawReturns as $rr) {
                    $returnsBySupplier[(int) $rr->supplier_id] = round((float) $rr->return_total, 2);
                }
            }

            $totalNetForShare = 0.0;
            $supplierTmp = [];
            foreach ($rawSuppliers as $rs) {
                $sid = (int) $rs->supplier_id;
                $gross = round((float) $rs->gross_purchase, 2);
                $ret = $returnsBySupplier[$sid] ?? 0.0;
                $net = round($gross - $ret, 2);
                $paid = round((float) $rs->paid_total, 2);
                $bal = max(0.0, round((float) $rs->outstanding_balance, 2));

                $invoiceCount += (int) $rs->invoice_count;
                $grossPurchase += $gross;
                $discountTotal += round((float) $rs->discount_total, 2);
                $taxTotal += round((float) $rs->tax_total, 2);
                $returnTotal += $ret;
                $paidTotal += $paid;
                $outstandingTotal += $bal;
                $totalNetForShare += max(0.0, $net);

                $supplierTmp[] = [
                    'supplier_id' => $sid,
                    'supplier_name' => (string) $rs->supplier_name,
                    'invoice_count' => (int) $rs->invoice_count,
                    'gross_purchase' => $gross,
                    'return_total' => $ret,
                    'net_purchase' => $net,
                    'paid_total' => $paid,
                    'outstanding_balance' => $bal,
                ];
            }

            foreach ($supplierTmp as $st) {
                $bySupplier[] = array_merge($st, [
                    'share_pct' => $totalNetForShare > 0 ? round((max(0.0, $st['net_purchase']) / $totalNetForShare) * 100, 1) : 0.0,
                ]);
            }
            usort($bySupplier, static fn (array $a, array $b): int => $b['net_purchase'] <=> $a['net_purchase']);

            // 3. Agregasi per produk dari purchase_invoice_items
            if (Schema::hasTable('purchase_invoice_items')) {
                $itemQuery = DB::table('purchase_invoice_items as pii')
                    ->join('purchase_invoices as pi', 'pi.id', '=', 'pii.purchase_invoice_id')
                    ->leftJoin('product_variants as pv', 'pv.id', '=', 'pii.product_variant_id')
                    ->leftJoin('products as p', 'p.id', '=', 'pv.product_id')
                    ->where('pi.merchant_id', $merchantId)
                    ->where('pii.merchant_id', $merchantId)
                    ->whereIn('pi.branch_id', $scope['branch_ids'])
                    ->whereNull('pi.deleted_at')
                    ->where('pi.status', $posted)
                    ->whereBetween('pi.invoice_date', [$dateFrom, $dateTo]);

                if ($requestedSupplierId !== null) {
                    $itemQuery->where('pi.supplier_id', $requestedSupplierId);
                }

                if ($search !== '') {
                    $like = '%'.strtolower($search).'%';
                    $itemQuery->where(function ($q) use ($like): void {
                        $q->whereRaw("LOWER(COALESCE(p.name, pii.description, '')) LIKE ?", [$like])
                            ->orWhereRaw("LOWER(COALESCE(pv.sku, '')) LIKE ?", [$like]);
                    });
                }

                $rawItems = $itemQuery
                    ->selectRaw("
                        COALESCE(pii.product_variant_id, 0) as product_variant_id,
                        COALESCE(p.name, pii.description, 'Item Pembelian') as product_name,
                        COALESCE(pv.sku, '') as sku,
                        COUNT(DISTINCT pii.purchase_invoice_id) as invoice_count,
                        COALESCE(SUM(pii.unit_quantity), 0) as qty_purchased,
                        COALESCE(MIN(pii.unit_price), 0) as min_unit_price,
                        COALESCE(MAX(pii.unit_price), 0) as max_unit_price,
                        COALESCE(SUM(pii.line_total), 0) as total_amount
                    ")
                    ->groupByRaw("COALESCE(pii.product_variant_id, 0), COALESCE(p.name, pii.description, 'Item Pembelian'), COALESCE(pv.sku, '')")
                    ->orderByDesc('total_amount')
                    ->get();

                $totalItemAmount = 0.0;
                foreach ($rawItems as $ri) {
                    $totalItemAmount += max(0.0, round((float) $ri->total_amount, 2));
                }

                foreach ($rawItems as $ri) {
                    $qty = round((float) $ri->qty_purchased, 4);
                    $amt = round((float) $ri->total_amount, 2);
                    $avgPrice = $qty > 0 ? round($amt / $qty, 2) : 0.0;

                    $byProduct[] = [
                        'product_variant_id' => (int) $ri->product_variant_id,
                        'product_name' => (string) $ri->product_name,
                        'sku' => (string) $ri->sku,
                        'invoice_count' => (int) $ri->invoice_count,
                        'qty_purchased' => $qty,
                        'avg_unit_price' => $avgPrice,
                        'min_unit_price' => round((float) $ri->min_unit_price, 2),
                        'max_unit_price' => round((float) $ri->max_unit_price, 2),
                        'total_amount' => $amt,
                        'share_pct' => $totalItemAmount > 0 ? round((max(0.0, $amt) / $totalItemAmount) * 100, 1) : 0.0,
                    ];
                }
            }
        }

        $grossPurchase = round($grossPurchase, 2);
        $returnTotal = round($returnTotal, 2);

        return [
            'merchant_name' => (string) $merchant->name,
            'period' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'timezone' => $timezone,
            ],
            'filters' => [
                'branch_id' => $scope['requested_branch_id'],
                'branch_name' => $this->resolveBranchName($scope['branches'], $scope['requested_branch_id']),
                'supplier_id' => $requestedSupplierId,
                'search' => $search,
            ],
            'branches' => $scope['branches'],
            'suppliers' => $suppliersList,
            'summary' => [
                'invoice_count' => $invoiceCount,
                'supplier_count' => count($bySupplier),
                'gross_purchase' => $grossPurchase,
                'discount_total' => round($discountTotal, 2),
                'tax_total' => round($taxTotal, 2),
                'return_total' => $returnTotal,
                'net_purchase' => round($grossPurchase - $returnTotal, 2),
                'paid_total' => round($paidTotal, 2),
                'outstanding_balance' => round($outstandingTotal, 2),
            ],
            'by_supplier' => $bySupplier,
            'by_product' => $byProduct,
        ];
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

        return is_string($merchantTimezone) && trim($merchantTimezone) !== ''
            ? trim($merchantTimezone)
            : 'Asia/Jakarta';
    }
}
