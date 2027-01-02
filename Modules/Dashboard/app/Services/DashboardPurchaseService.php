<?php

declare(strict_types=1);

namespace Modules\Dashboard\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Dashboard\Support\DashboardPeriod;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Enums\PaymentStatus;
use Modules\Purchase\Enums\PurchaseOrderStatus;

class DashboardPurchaseService
{
    private const COMMITTED_PO_STATUSES = [
        PurchaseOrderStatus::Approved->value,
        PurchaseOrderStatus::PartiallyReceived->value,
        PurchaseOrderStatus::Received->value,
        PurchaseOrderStatus::Closed->value,
    ];

    public function __construct(
        private readonly DashboardCapabilityService $capabilityService,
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
        $canPayable = (bool) $context['capabilities']['purchase_payable'];

        $requestedBranchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $branchIds = $this->capabilityService->resolveBranchScope($context, $requestedBranchId);

        $period = DashboardPeriod::resolve($filters, $timezone, '30d');

        $includeUnassignedBranch = $requestedBranchId === null && count($branchIds) >= (int) $context['merchant']['branch_count'];

        // 1. Total Pembelian periode aktif & sebelumnya (PO committed)
        $currentPurchase = $this->aggregatePoWindow($merchantId, $branchIds, $includeUnassignedBranch, $period->dateFrom, $period->dateTo);
        $prevPurchase = $this->aggregatePoWindow($merchantId, $branchIds, $includeUnassignedBranch, $period->previousDateFrom, $period->previousDateTo);

        // 2. PO Aktif Menunggu Penerimaan
        $openPo = $this->aggregateOpenPo($merchantId, $branchIds, $includeUnassignedBranch);

        // 3. Antrean Approval (PR submitted + PO pending_approval)
        $pendingApprovals = $this->fetchPendingApprovals($merchantId, $branchIds, $includeUnassignedBranch);

        // 4. Hutang Supplier (AP) — hanya jika punya capability purchase_payable
        $payable = $canPayable
            ? $this->fetchPayableSummary($merchantId, $branchIds, $includeUnassignedBranch, $timezone)
            : [
                'outstanding_payable' => null,
                'overdue_invoices_count' => null,
                'due_invoices' => [],
            ];

        // 5. Charts (Tren Pembelian, Pipeline PO, Top 5 Supplier)
        $purchaseTrend = $this->buildPurchaseTrend($merchantId, $branchIds, $includeUnassignedBranch, $period);
        $poPipeline = $this->buildPoPipeline($merchantId, $branchIds, $includeUnassignedBranch, $period);
        $topSuppliers = $this->buildTopSuppliers($merchantId, $branchIds, $includeUnassignedBranch, $period, 5);

        // 6. PO Menunggu Penerimaan Barang
        $pendingReceipts = $this->fetchPendingReceipts($merchantId, $branchIds, $includeUnassignedBranch, 8);

        return [
            'period' => $period->toArray(),
            'kpis' => [
                'total_purchase_amount' => $currentPurchase['total_amount'],
                'previous_purchase_pct' => DashboardPeriod::deltaPct(
                    $currentPurchase['total_amount'],
                    $prevPurchase['total_amount']
                ),
                'open_po_count' => $openPo['count'],
                'open_po_amount' => $openPo['amount'],
                'pending_approval_count' => $pendingApprovals['total_count'],
                'outstanding_payable' => $payable['outstanding_payable'],
                'overdue_invoices_count' => $payable['overdue_invoices_count'],
            ],
            'charts' => [
                'purchase_trend' => $purchaseTrend,
                'po_pipeline' => $poPipeline,
                'top_suppliers' => $topSuppliers,
            ],
            'queues' => [
                'due_invoices' => $payable['due_invoices'],
                'pending_receipts' => $pendingReceipts,
                'pending_approvals' => $pendingApprovals['items'],
            ],
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{total_amount: float, count: int}
     */
    private function aggregatePoWindow(int $merchantId, array $branchIds, bool $includeUnassigned, string $dateFrom, string $dateTo): array
    {
        if (empty($branchIds)) {
            return ['total_amount' => 0.0, 'count' => 0];
        }

        $query = DB::table('purchase_orders')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->whereIn('status', self::COMMITTED_PO_STATUSES)
            ->whereBetween('order_date', [$dateFrom, $dateTo]);

        $this->applyBranchFilter($query, 'branch_id', $branchIds, $includeUnassigned);

        $row = $query
            ->selectRaw('COALESCE(SUM(grand_total), 0) as total_amount, COUNT(*) as total_count')
            ->first();

        return [
            'total_amount' => round((float) ($row->total_amount ?? 0), 2),
            'count' => (int) ($row->total_count ?? 0),
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{count: int, amount: float}
     */
    private function aggregateOpenPo(int $merchantId, array $branchIds, bool $includeUnassigned): array
    {
        if (empty($branchIds)) {
            return ['count' => 0, 'amount' => 0.0];
        }

        $query = DB::table('purchase_orders')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->whereIn('status', [
                PurchaseOrderStatus::Approved->value,
                PurchaseOrderStatus::PartiallyReceived->value,
            ]);

        $this->applyBranchFilter($query, 'branch_id', $branchIds, $includeUnassigned);

        $row = $query
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(grand_total), 0) as total_amount')
            ->first();

        return [
            'count' => (int) ($row->total_count ?? 0),
            'amount' => round((float) ($row->total_amount ?? 0), 2),
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{
     *     outstanding_payable: float,
     *     overdue_invoices_count: int,
     *     due_invoices: array<int, array<string, mixed>>
     * }
     */
    private function fetchPayableSummary(int $merchantId, array $branchIds, bool $includeUnassigned, string $timezone): array
    {
        if (empty($branchIds) || ! Schema::hasTable('purchase_invoices')) {
            return [
                'outstanding_payable' => 0.0,
                'overdue_invoices_count' => 0,
                'due_invoices' => [],
            ];
        }

        $todayStr = Carbon::now($timezone)->toDateString();
        $todayLocal = Carbon::now($timezone)->startOfDay();

        $base = DB::table('purchase_invoices as pi')
            ->join('suppliers as s', 's.id', '=', 'pi.supplier_id')
            ->where('pi.merchant_id', $merchantId)
            ->whereNull('pi.deleted_at')
            ->where('pi.status', DocumentStatus::Posted->value)
            ->where('pi.payment_status', '!=', PaymentStatus::Paid->value);

        $this->applyBranchFilter($base, 'pi.branch_id', $branchIds, $includeUnassigned);

        $agg = (clone $base)
            ->selectRaw(
                'COALESCE(SUM(pi.grand_total - COALESCE(pi.paid_amount, 0)), 0) as outstanding_balance,
                 COALESCE(SUM(CASE WHEN pi.due_date IS NOT NULL AND pi.due_date < ? THEN 1 ELSE 0 END), 0) as overdue_count',
                [$todayStr]
            )
            ->first();

        $rows = (clone $base)
            ->selectRaw(
                'pi.id,
                 pi.document_number,
                 s.name as supplier_name,
                 pi.due_date,
                 pi.grand_total,
                 (pi.grand_total - COALESCE(pi.paid_amount, 0)) as balance_amount,
                 pi.payment_status'
            )
            ->orderByRaw('CASE WHEN pi.due_date IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('pi.due_date')
            ->limit(8)
            ->get();

        $dueInvoices = $rows->map(static function ($row) use ($todayLocal, $timezone): array {
            $daysOverdue = 0;
            $dueDateStr = $row->due_date ? (string) $row->due_date : null;
            if ($dueDateStr) {
                $due = Carbon::parse($dueDateStr, $timezone)->startOfDay();
                $daysOverdue = (int) $due->diffInDays($todayLocal, false);
            }

            $paymentStatus = (string) $row->payment_status;

            return [
                'id' => (int) $row->id,
                'document_number' => (string) $row->document_number,
                'supplier_name' => (string) $row->supplier_name,
                'due_date' => $dueDateStr,
                'days_overdue' => $daysOverdue,
                'grand_total' => round((float) $row->grand_total, 2),
                'balance_amount' => round((float) $row->balance_amount, 2),
                'payment_status' => $paymentStatus,
                'payment_status_label' => PaymentStatus::tryFrom($paymentStatus)?->label() ?? ucfirst($paymentStatus),
            ];
        })->values()->all();

        return [
            'outstanding_payable' => round((float) ($agg->outstanding_balance ?? 0), 2),
            'overdue_invoices_count' => (int) ($agg->overdue_count ?? 0),
            'due_invoices' => $dueInvoices,
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<int, array{bucket: string, label: string, amount: float, order_count: int}>
     */
    private function buildPurchaseTrend(int $merchantId, array $branchIds, bool $includeUnassigned, DashboardPeriod $period): array
    {
        // Purchase order menggunakan kolom tanggal (order_date), selalu granularitas harian.
        $dayPeriod = $period->granularity === 'hour'
            ? DashboardPeriod::resolve([
                'preset' => 'custom',
                'date_from' => $period->dateFrom,
                'date_to' => $period->dateTo,
            ], $period->timezone)
            : $period;

        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $cursor = Carbon::parse($dayPeriod->dateFrom, $dayPeriod->timezone)->startOfDay();
        $end = Carbon::parse($dayPeriod->dateTo, $dayPeriod->timezone)->startOfDay();

        $map = [];
        while ($cursor->lte($end)) {
            $key = $cursor->toDateString();
            $map[$key] = [
                'bucket' => $key,
                'label' => $cursor->day.' '.($months[$cursor->month - 1] ?? $cursor->format('M')),
                'amount' => 0.0,
                'order_count' => 0,
            ];
            $cursor->addDay();
        }

        if (! empty($branchIds)) {
            $query = DB::table('purchase_orders')
                ->where('merchant_id', $merchantId)
                ->whereNull('deleted_at')
                ->whereIn('status', self::COMMITTED_PO_STATUSES)
                ->whereBetween('order_date', [$dayPeriod->dateFrom, $dayPeriod->dateTo]);

            $this->applyBranchFilter($query, 'branch_id', $branchIds, $includeUnassigned);

            $rows = $query
                ->groupBy('order_date')
                ->selectRaw('order_date, COALESCE(SUM(grand_total), 0) as total_amount, COUNT(*) as order_count')
                ->get();

            foreach ($rows as $row) {
                $key = Carbon::parse((string) $row->order_date)->toDateString();
                if (! isset($map[$key])) {
                    continue;
                }
                $map[$key]['amount'] = round((float) $row->total_amount, 2);
                $map[$key]['order_count'] = (int) $row->order_count;
            }
        }

        return array_values($map);
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<int, array{key: string, label: string, count: int, amount: float, percentage: float}>
     */
    private function buildPoPipeline(int $merchantId, array $branchIds, bool $includeUnassigned, DashboardPeriod $period): array
    {
        if (empty($branchIds)) {
            return [];
        }

        $query = DB::table('purchase_orders')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->whereBetween('order_date', [$period->dateFrom, $period->dateTo])
            ->whereNotIn('status', [
                PurchaseOrderStatus::Cancelled->value,
                PurchaseOrderStatus::Rejected->value,
            ]);

        $this->applyBranchFilter($query, 'branch_id', $branchIds, $includeUnassigned);

        $rows = $query
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) as total_count, COALESCE(SUM(grand_total), 0) as total_amount')
            ->get();

        $totalCount = (int) $rows->sum('total_count');
        if ($totalCount === 0) {
            return [];
        }

        return $rows->map(static function ($row) use ($totalCount): array {
            $status = (string) $row->status;
            $count = (int) $row->total_count;

            return [
                'key' => $status,
                'label' => PurchaseOrderStatus::tryFrom($status)?->label() ?? ucfirst($status),
                'count' => $count,
                'amount' => round((float) $row->total_amount, 2),
                'percentage' => round(($count / $totalCount) * 100, 1),
            ];
        })->sortByDesc('count')->values()->all();
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<int, array{supplier_id: int, supplier_name: string, total_amount: float, order_count: int}>
     */
    private function buildTopSuppliers(int $merchantId, array $branchIds, bool $includeUnassigned, DashboardPeriod $period, int $limit): array
    {
        if (empty($branchIds)) {
            return [];
        }

        $query = DB::table('purchase_orders as po')
            ->join('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->where('po.merchant_id', $merchantId)
            ->whereNull('po.deleted_at')
            ->whereIn('po.status', self::COMMITTED_PO_STATUSES)
            ->whereBetween('po.order_date', [$period->dateFrom, $period->dateTo]);

        $this->applyBranchFilter($query, 'po.branch_id', $branchIds, $includeUnassigned);

        return $query
            ->groupBy('po.supplier_id', 's.name')
            ->selectRaw('po.supplier_id, s.name as supplier_name, COALESCE(SUM(po.grand_total), 0) as total_amount, COUNT(po.id) as order_count')
            ->orderByDesc('total_amount')
            ->limit($limit)
            ->get()
            ->map(static fn ($r) => [
                'supplier_id' => (int) $r->supplier_id,
                'supplier_name' => (string) $r->supplier_name,
                'total_amount' => round((float) $r->total_amount, 2),
                'order_count' => (int) $r->order_count,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array<int, array<string, mixed>>
     */
    private function fetchPendingReceipts(int $merchantId, array $branchIds, bool $includeUnassigned, int $limit): array
    {
        if (empty($branchIds)) {
            return [];
        }

        $query = DB::table('purchase_orders as po')
            ->join('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'po.warehouse_id')
            ->where('po.merchant_id', $merchantId)
            ->whereNull('po.deleted_at')
            ->whereIn('po.status', [
                PurchaseOrderStatus::Approved->value,
                PurchaseOrderStatus::PartiallyReceived->value,
            ]);

        $this->applyBranchFilter($query, 'po.branch_id', $branchIds, $includeUnassigned);

        return $query
            ->select([
                'po.id',
                'po.document_number',
                's.name as supplier_name',
                'w.name as warehouse_name',
                'po.status',
                'po.order_date',
                'po.expected_date',
                'po.grand_total',
            ])
            ->orderByRaw('CASE WHEN po.expected_date IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('po.expected_date')
            ->limit($limit)
            ->get()
            ->map(static function ($r): array {
                $status = (string) $r->status;

                return [
                    'id' => (int) $r->id,
                    'document_number' => (string) $r->document_number,
                    'supplier_name' => (string) $r->supplier_name,
                    'warehouse_name' => $r->warehouse_name ? (string) $r->warehouse_name : '—',
                    'status' => $status,
                    'status_label' => PurchaseOrderStatus::tryFrom($status)?->label() ?? ucfirst($status),
                    'order_date' => $r->order_date ? (string) $r->order_date : null,
                    'expected_date' => $r->expected_date ? (string) $r->expected_date : null,
                    'grand_total' => round((float) $r->grand_total, 2),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{total_count: int, items: array<int, array<string, mixed>>}
     */
    private function fetchPendingApprovals(int $merchantId, array $branchIds, bool $includeUnassigned): array
    {
        if (empty($branchIds)) {
            return ['total_count' => 0, 'items' => []];
        }

        $poBase = DB::table('purchase_orders as po')
            ->join('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->where('po.merchant_id', $merchantId)
            ->whereNull('po.deleted_at')
            ->where('po.status', PurchaseOrderStatus::PendingApproval->value);

        $this->applyBranchFilter($poBase, 'po.branch_id', $branchIds, $includeUnassigned);

        $poCount = (int) (clone $poBase)->count();
        $poItems = (clone $poBase)
            ->select(['po.id', 'po.document_number', 's.name as supplier_name', 'po.order_date', 'po.grand_total'])
            ->orderByDesc('po.id')
            ->limit(5)
            ->get()
            ->map(static fn ($r) => [
                'type' => 'purchase_order',
                'id' => (int) $r->id,
                'document_number' => (string) $r->document_number,
                'label' => (string) $r->supplier_name,
                'date' => $r->order_date ? (string) $r->order_date : null,
                'status' => PurchaseOrderStatus::PendingApproval->value,
                'status_label' => PurchaseOrderStatus::PendingApproval->label(),
                'amount' => round((float) $r->grand_total, 2),
            ])
            ->all();

        $prCount = 0;
        $prItems = [];
        if (Schema::hasTable('purchase_requests')) {
            $prBase = DB::table('purchase_requests as pr')
                ->leftJoin('warehouses as w', 'w.id', '=', 'pr.warehouse_id')
                ->where('pr.merchant_id', $merchantId)
                ->whereNull('pr.deleted_at')
                ->where('pr.status', 'submitted');

            $this->applyBranchFilter($prBase, 'pr.branch_id', $branchIds, $includeUnassigned);

            $prCount = (int) (clone $prBase)->count();
            $prItems = (clone $prBase)
                ->select(['pr.id', 'pr.document_number', 'w.name as warehouse_name', 'pr.request_date'])
                ->orderByDesc('pr.id')
                ->limit(5)
                ->get()
                ->map(static fn ($r) => [
                    'type' => 'purchase_request',
                    'id' => (int) $r->id,
                    'document_number' => (string) $r->document_number,
                    'label' => $r->warehouse_name ? (string) $r->warehouse_name : 'Permintaan Pembelian',
                    'date' => $r->request_date ? (string) $r->request_date : null,
                    'status' => 'submitted',
                    'status_label' => 'Diajukan',
                    'amount' => null,
                ])
                ->all();
        }

        $merged = array_slice(array_merge($poItems, $prItems), 0, 8);

        return [
            'total_count' => $poCount + $prCount,
            'items' => $merged,
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     */
    private function applyBranchFilter(Builder $query, string $column, array $branchIds, bool $includeUnassigned): void
    {
        if ($includeUnassigned) {
            $query->where(function ($sub) use ($column, $branchIds) {
                $sub->whereIn($column, $branchIds)->orWhereNull($column);
            });
        } else {
            $query->whereIn($column, $branchIds);
        }
    }
}
