<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Operational\Models\Branch;
use Modules\Sales\Models\SalesItemVoidLog;
use Modules\User\Models\User;

class KitchenVoidReportService
{
    private const EXPORT_MAX_ROWS = 5000;

    /**
     * Daftar audit log pembatalan item yang sudah dikirim ke dapur (paginated, format useDataTable).
     *
     * @param  array<string, mixed>  $params
     */
    public function list(array $params = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $query = SalesItemVoidLog::query()
            ->where('merchant_id', $merchantId)
            ->with([
                'branch:id,name',
                'transaction:id,transaction_number,status,hold_label',
                'diningTable:id,code,name',
                'requester:id,name',
                'authorizer:id,name',
            ]);

        $this->applyFilters($query, $params, $timezone);

        $sortParam = (string) ($params['sort'] ?? '-created_at');
        $direction = str_starts_with($sortParam, '-') ? 'desc' : 'asc';
        $column = ltrim($sortParam, '-');
        $allowedSorts = ['created_at', 'voided_amount', 'voided_qty', 'unit_price', 'item_name', 'reason_code'];

        if (in_array($column, $allowedSorts, true)) {
            $query->orderBy($column, $direction)->orderByDesc('id');
        } else {
            $query->orderByDesc('created_at')->orderByDesc('id');
        }

        $perPage = min(max((int) ($params['per_page'] ?? 15), 1), 100);

        return $query->paginate($perPage);
    }

    /**
     * Ringkasan KPI anti-fraud pembatalan item dapur sesuai filter aktif.
     *
     * @param  array<string, mixed>  $params
     * @return array{
     *     total_logs: int,
     *     total_voided_qty: float,
     *     total_voided_amount: float,
     *     unique_transactions_count: int,
     *     top_reason: array{code: string, label: string, count: int, total_amount: float}|null,
     *     reason_breakdown: array<int, array{code: string, label: string, count: int, total_qty: float, total_amount: float}>,
     *     top_requester: array{id: int, name: string, count: int, total_amount: float}|null
     * }
     */
    public function summary(array $params = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $baseQuery = SalesItemVoidLog::query()->where('merchant_id', $merchantId);
        $this->applyFilters($baseQuery, $params, $timezone);

        $agg = (clone $baseQuery)->selectRaw(
            'COUNT(*) as total_logs,
            COALESCE(SUM(voided_qty), 0) as total_voided_qty,
            COALESCE(SUM(voided_amount), 0) as total_voided_amount,
            COUNT(DISTINCT sales_transaction_id) as unique_transactions_count'
        )->first();

        $reasonRows = (clone $baseQuery)
            ->selectRaw(
                'reason_code,
                COUNT(*) as total_count,
                COALESCE(SUM(voided_qty), 0) as total_qty,
                COALESCE(SUM(voided_amount), 0) as total_amount'
            )
            ->groupBy('reason_code')
            ->orderByDesc('total_count')
            ->orderByDesc('total_amount')
            ->get();

        $reasonBreakdown = $reasonRows->map(fn ($row) => [
            'code' => (string) $row->reason_code,
            'label' => SalesItemVoidLog::reasonLabel((string) $row->reason_code),
            'count' => (int) $row->total_count,
            'total_qty' => round((float) $row->total_qty, 4),
            'total_amount' => round((float) $row->total_amount, 2),
        ])->values()->all();

        $topReason = isset($reasonBreakdown[0]) ? [
            'code' => $reasonBreakdown[0]['code'],
            'label' => $reasonBreakdown[0]['label'],
            'count' => $reasonBreakdown[0]['count'],
            'total_amount' => $reasonBreakdown[0]['total_amount'],
        ] : null;

        $topRequesterRow = (clone $baseQuery)
            ->whereNotNull('requested_by')
            ->selectRaw(
                'requested_by,
                COUNT(*) as total_count,
                COALESCE(SUM(voided_amount), 0) as total_amount'
            )
            ->groupBy('requested_by')
            ->orderByDesc('total_amount')
            ->orderByDesc('total_count')
            ->first();

        $topRequester = null;
        if ($topRequesterRow && $topRequesterRow->requested_by) {
            $requesterUser = User::query()
                ->where('merchant_id', $merchantId)
                ->where('id', (int) $topRequesterRow->requested_by)
                ->first(['id', 'name']);

            $topRequester = [
                'id' => (int) $topRequesterRow->requested_by,
                'name' => $requesterUser?->name ?? 'Pengguna #'.$topRequesterRow->requested_by,
                'count' => (int) $topRequesterRow->total_count,
                'total_amount' => round((float) $topRequesterRow->total_amount, 2),
            ];
        }

        return [
            'total_logs' => (int) ($agg->total_logs ?? 0),
            'total_voided_qty' => round((float) ($agg->total_voided_qty ?? 0), 4),
            'total_voided_amount' => round((float) ($agg->total_voided_amount ?? 0), 2),
            'unique_transactions_count' => (int) ($agg->unique_transactions_count ?? 0),
            'top_reason' => $topReason,
            'reason_breakdown' => $reasonBreakdown,
            'top_requester' => $topRequester,
        ];
    }

    /**
     * Opsi filter dropdown terisolasi per merchant.
     *
     * @return array{
     *     branches: array<int, array{id: int, name: string}>,
     *     reasons: array<int, array{value: string, label: string}>,
     *     requesters: array<int, array{id: int, name: string}>,
     *     authorizers: array<int, array{id: int, name: string}>
     * }
     */
    public function options(): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $branches = Branch::query()
            ->where('merchant_id', $merchantId)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Branch $branch) => [
                'id' => (int) $branch->id,
                'name' => (string) $branch->name,
            ])
            ->values()
            ->all();

        $reasons = [];
        foreach (SalesItemVoidLog::REASON_LABELS as $value => $label) {
            $reasons[] = ['value' => $value, 'label' => $label];
        }

        $requesterIds = SalesItemVoidLog::query()
            ->where('merchant_id', $merchantId)
            ->whereNotNull('requested_by')
            ->distinct()
            ->pluck('requested_by')
            ->map(fn ($id) => (int) $id)
            ->all();

        $authorizerIds = SalesItemVoidLog::query()
            ->where('merchant_id', $merchantId)
            ->whereNotNull('authorized_by')
            ->distinct()
            ->pluck('authorized_by')
            ->map(fn ($id) => (int) $id)
            ->all();

        $allUserIds = array_values(array_unique(array_merge($requesterIds, $authorizerIds)));
        $usersById = empty($allUserIds)
            ? collect()
            : User::query()
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $allUserIds)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->keyBy('id');

        $requesters = collect($requesterIds)
            ->map(fn (int $id) => $usersById->get($id))
            ->filter()
            ->sortBy('name')
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => (string) $u->name])
            ->values()
            ->all();

        $authorizers = collect($authorizerIds)
            ->map(fn (int $id) => $usersById->get($id))
            ->filter()
            ->sortBy('name')
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => (string) $u->name])
            ->values()
            ->all();

        return [
            'branches' => $branches,
            'reasons' => $reasons,
            'requesters' => $requesters,
            'authorizers' => $authorizers,
        ];
    }

    /**
     * Ekspor CSV log pembatalan item dapur dengan perlindungan CSV formula injection.
     *
     * @param  array<string, mixed>  $params
     * @return array{filename: string, content: string}
     */
    public function exportCsv(array $params = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $query = SalesItemVoidLog::query()
            ->where('merchant_id', $merchantId)
            ->with([
                'branch:id,name',
                'transaction:id,transaction_number,hold_label',
                'diningTable:id,code,name',
                'requester:id,name',
                'authorizer:id,name',
            ]);

        $this->applyFilters($query, $params, $timezone);

        $rows = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::EXPORT_MAX_ROWS)
            ->get();

        $lines = [
            'Waktu,Cabang,No. Transaksi,Meja,Menu / Item,Qty Void,Harga Satuan,Nominal Void,Alasan,Catatan,Kasir (Pemohon),Supervisor (Otorisasi)',
        ];

        foreach ($rows as $row) {
            $localTime = $row->created_at
                ? $row->created_at->copy()->setTimezone($timezone)->format('Y-m-d H:i:s')
                : '';

            $tableLabel = $row->diningTable
                ? trim(($row->diningTable->code ?? '').($row->diningTable->name ? ' - '.$row->diningTable->name : ''))
                : ($row->transaction?->hold_label ?? '-');

            $cells = [
                $this->csvSafe($localTime),
                $this->csvSafe((string) ($row->branch?->name ?? '-')),
                $this->csvSafe((string) ($row->transaction?->transaction_number ?? '#'.$row->sales_transaction_id)),
                $this->csvSafe($tableLabel !== '' ? $tableLabel : '-'),
                $this->csvSafe((string) $row->item_name),
                $this->csvSafe(rtrim(rtrim(number_format((float) $row->voided_qty, 4, '.', ''), '0'), '.')),
                $this->csvSafe(number_format((float) $row->unit_price, 2, '.', '')),
                $this->csvSafe(number_format((float) $row->voided_amount, 2, '.', '')),
                $this->csvSafe(SalesItemVoidLog::reasonLabel((string) $row->reason_code)),
                $this->csvSafe((string) ($row->reason_note ?? '')),
                $this->csvSafe((string) ($row->requester?->name ?? '-')),
                $this->csvSafe((string) ($row->authorizer?->name ?? '-')),
            ];

            $lines[] = implode(',', $cells);
        }

        $stamp = Carbon::now($timezone)->format('Ymd-His');

        return [
            'filename' => "audit-void-dapur-{$stamp}.csv",
            'content' => "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n",
        ];
    }

    /**
     * @param  Builder<SalesItemVoidLog>  $query
     * @param  array<string, mixed>  $params
     */
    private function applyFilters(Builder $query, array $params, string $timezone): void
    {
        $filter = is_array($params['filter'] ?? null) ? $params['filter'] : [];

        $search = trim((string) ($filter['search'] ?? $params['search'] ?? ''));
        $branchId = $filter['branch_id'] ?? $params['branch_id'] ?? null;
        $reasonCode = trim((string) ($filter['reason_code'] ?? $params['reason_code'] ?? ''));
        $requestedBy = $filter['requested_by'] ?? $params['requested_by'] ?? null;
        $authorizedBy = $filter['authorized_by'] ?? $params['authorized_by'] ?? null;
        $dateFrom = trim((string) ($filter['date_from'] ?? $params['date_from'] ?? ''));
        $dateTo = trim((string) ($filter['date_to'] ?? $params['date_to'] ?? ''));

        if ($branchId !== null && $branchId !== '') {
            $query->where('branch_id', (int) $branchId);
        }

        if ($reasonCode !== '') {
            $query->where('reason_code', $reasonCode);
        }

        if ($requestedBy !== null && $requestedBy !== '') {
            $query->where('requested_by', (int) $requestedBy);
        }

        if ($authorizedBy !== null && $authorizedBy !== '') {
            $query->where('authorized_by', (int) $authorizedBy);
        }

        if ($dateFrom !== '') {
            $startUtc = Carbon::parse($dateFrom, $timezone)->startOfDay()->utc();
            $query->where('created_at', '>=', $startUtc);
        }

        if ($dateTo !== '') {
            $endUtc = Carbon::parse($dateTo, $timezone)->endOfDay()->utc();
            $query->where('created_at', '<=', $endUtc);
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $sub) use ($like) {
                $sub->whereRaw('LOWER(item_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(reason_note, \'\')) LIKE ?', [$like])
                    ->orWhereHas('transaction', function (Builder $txQuery) use ($like) {
                        $txQuery->whereRaw('LOWER(transaction_number) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(hold_label, \'\')) LIKE ?', [$like]);
                    })
                    ->orWhereHas('diningTable', function (Builder $tableQuery) use ($like) {
                        $tableQuery->whereRaw('LOWER(code) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(name, \'\')) LIKE ?', [$like]);
                    })
                    ->orWhereHas('requester', function (Builder $uQuery) use ($like) {
                        $uQuery->whereRaw('LOWER(name) LIKE ?', [$like]);
                    })
                    ->orWhereHas('authorizer', function (Builder $uQuery) use ($like) {
                        $uQuery->whereRaw('LOWER(name) LIKE ?', [$like]);
                    });
            });
        }
    }

    private function resolveMerchantTimezone(int $merchantId): string
    {
        $merchant = MerchantContext::get();
        if ($merchant && (int) $merchant->id === $merchantId && ! empty($merchant->timezone)) {
            return (string) $merchant->timezone;
        }

        if (Schema::hasTable('merchants') && Schema::hasColumn('merchants', 'timezone')) {
            $tz = DB::table('merchants')->where('id', $merchantId)->value('timezone');
            if (is_string($tz) && trim($tz) !== '') {
                return trim($tz);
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
