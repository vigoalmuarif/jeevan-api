<?php

declare(strict_types=1);

namespace Modules\Core\Services\AccountingExport;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Enums\CashTransactionType;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\AccountingExportLog;
use Modules\User\Models\User;

class AccountingExportService
{
    private const EXPORT_MAX_ROWS = 10000;

    /** @var array<string, AccountingCsvFormatterInterface> */
    private array $formatters;

    public function __construct(
        GenericAccountingCsvFormatter $generic,
        AccurateCsvFormatter $accurate,
        MekariJurnalCsvFormatter $mekariJurnal,
    ) {
        $this->formatters = [
            $generic->preset() => $generic,
            $accurate->preset() => $accurate,
            $mekariJurnal->preset() => $mekariJurnal,
        ];
    }

    /**
     * Preview jumlah baris, total nominal, dan peringatan sebelum unduh CSV.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function preview(array $filters): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);

        $preset = $this->resolvePreset((string) ($filters['preset'] ?? 'generic'));
        $dataset = $this->resolveDataset((string) ($filters['dataset'] ?? 'sales_daily'));
        $scope = $this->resolveBranchScope($merchantId, isset($filters['branch_id']) && $filters['branch_id'] !== '' ? (int) $filters['branch_id'] : null);
        $period = $this->resolvePeriod($filters, $timezone);

        $extracted = $this->extractDataset(
            $merchantId,
            $dataset,
            $scope['branch_ids'],
            $scope['include_unassigned'],
            $period['start_utc'],
            $period['end_utc'],
            $period['date_from'],
            $period['date_to'],
            $timezone,
        );
        $formatted = $this->formatters[$preset]->format($dataset, $extracted['rows']);

        $warnings = [];
        if ($dataset === 'expenses_cash' && $extracted['unmapped_category_count'] > 0) {
            $warnings[] = "Terdapat {$extracted['unmapped_category_count']} transaksi kas/biaya tanpa Kode Akun Eksternal (akan memakai kode default 6199 / 4201).";
        }

        $previousExport = null;
        if (Schema::hasTable('accounting_export_logs')) {
            $lastLog = AccountingExportLog::query()
                ->where('merchant_id', $merchantId)
                ->where('preset', $preset)
                ->where('dataset', $dataset)
                ->whereDate('date_from', '<=', $period['date_to'])
                ->whereDate('date_to', '>=', $period['date_from'])
                ->when($scope['requested_branch_id'] !== null, fn ($q) => $q->where('branch_id', $scope['requested_branch_id']))
                ->orderByDesc('exported_at')
                ->first();

            if ($lastLog) {
                $previousExport = [
                    'id' => (int) $lastLog->id,
                    'date_from' => $lastLog->date_from?->toDateString(),
                    'date_to' => $lastLog->date_to?->toDateString(),
                    'exported_at' => $lastLog->exported_at?->toIso8601String(),
                    'filename' => (string) $lastLog->filename,
                ];
                $warnings[] = "Rentang tanggal ini bersinggungan dengan export sebelumnya ({$previousExport['date_from']} s/d {$previousExport['date_to']}). Pastikan tidak terjadi impor ganda.";
            }
        }

        return [
            'preset' => $preset,
            'preset_label' => $this->formatters[$preset]->label(),
            'dataset' => $dataset,
            'period' => [
                'date_from' => $period['date_from'],
                'date_to' => $period['date_to'],
                'timezone' => $timezone,
            ],
            'branch_id' => $scope['requested_branch_id'],
            'branches' => $scope['branches'],
            'source_row_count' => count($extracted['rows']),
            'csv_row_count' => count($formatted['rows']),
            'total_amount' => $extracted['total_amount'],
            'warnings' => $warnings,
            'previous_export' => $previousExport,
            'sample_headers' => $formatted['headers'],
            'sample_rows' => array_slice($formatted['rows'], 0, 5),
        ];
    }

    /**
     * Hasilkan file CSV akuntansi dan catat riwayat ke accounting_export_logs.
     *
     * @param  array<string, mixed>  $filters
     * @return array{filename: string, content: string, row_count: int, total_amount: float}
     */
    public function download(array $filters): array
    {
        $merchant = MerchantContext::getOrFail();
        $merchantId = (int) $merchant->id;
        $timezone = $this->resolveMerchantTimezone($merchantId, $merchant->timezone ?? null);

        $preset = $this->resolvePreset((string) ($filters['preset'] ?? 'generic'));
        $dataset = $this->resolveDataset((string) ($filters['dataset'] ?? 'sales_daily'));
        $scope = $this->resolveBranchScope($merchantId, isset($filters['branch_id']) && $filters['branch_id'] !== '' ? (int) $filters['branch_id'] : null);
        $period = $this->resolvePeriod($filters, $timezone);

        $extracted = $this->extractDataset(
            $merchantId,
            $dataset,
            $scope['branch_ids'],
            $scope['include_unassigned'],
            $period['start_utc'],
            $period['end_utc'],
            $period['date_from'],
            $period['date_to'],
            $timezone,
        );
        $formatted = $this->formatters[$preset]->format($dataset, $extracted['rows']);

        $lines = [];
        $lines[] = implode(',', array_map(fn (string $h) => $this->csvSafe($h), $formatted['headers']));
        foreach ($formatted['rows'] as $row) {
            $lines[] = implode(',', array_map(fn (string $c) => $this->csvSafe($c), $row));
        }

        $filename = sprintf(
            'export-%s-%s-%s-sd-%s.csv',
            $preset,
            str_replace('_', '-', $dataset),
            $period['date_from'],
            $period['date_to']
        );

        if (Schema::hasTable('accounting_export_logs')) {
            $log = new AccountingExportLog;
            $log->merchant_id = $merchantId;
            $log->fill([
                'branch_id' => $scope['requested_branch_id'],
                'preset' => $preset,
                'dataset' => $dataset,
                'date_from' => $period['date_from'],
                'date_to' => $period['date_to'],
                'row_count' => count($formatted['rows']),
                'total_amount' => $extracted['total_amount'],
                'filename' => $filename,
                'exported_by' => Auth::guard('merchant')->id(),
                'exported_at' => now(),
            ]);
            $log->save();
        }

        return [
            'filename' => $filename,
            'content' => "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n",
            'row_count' => count($formatted['rows']),
            'total_amount' => $extracted['total_amount'],
        ];
    }

    /**
     * Daftar riwayat export akuntansi terbaru milik merchant.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function history(array $filters = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId !== null, 403, 'Merchant context is required.');

        if (! Schema::hasTable('accounting_export_logs')) {
            return [];
        }

        $limit = min(max((int) ($filters['limit'] ?? 20), 1), 100);

        $logs = AccountingExportLog::query()
            ->where('merchant_id', $merchantId)
            ->with(['branch:id,name', 'exporter:id,name'])
            ->orderByDesc('exported_at')
            ->limit($limit)
            ->get();

        return $logs->map(fn (AccountingExportLog $log) => [
            'id' => (int) $log->id,
            'preset' => (string) $log->preset,
            'preset_label' => isset($this->formatters[$log->preset]) ? $this->formatters[$log->preset]->label() : (string) $log->preset,
            'dataset' => (string) $log->dataset,
            'date_from' => $log->date_from?->toDateString(),
            'date_to' => $log->date_to?->toDateString(),
            'row_count' => (int) $log->row_count,
            'total_amount' => round((float) $log->total_amount, 2),
            'filename' => (string) $log->filename,
            'branch_name' => $log->branch?->name ?? 'Semua Cabang',
            'exported_by_name' => $log->exporter?->name ?? '-',
            'exported_at' => $log->exported_at?->toIso8601String(),
        ])->values()->all();
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{rows: array<int, array<string, mixed>>, total_amount: float, unmapped_category_count: int}
     */
    private function extractDataset(
        int $merchantId,
        string $dataset,
        array $branchIds,
        bool $includeUnassigned,
        Carbon $startUtc,
        Carbon $endUtc,
        string $dateFrom,
        string $dateTo,
        string $timezone,
    ): array {
        return match ($dataset) {
            'sales_daily' => $this->extractSalesDaily($merchantId, $branchIds, $startUtc, $endUtc, $timezone),
            'sales_detail' => $this->extractSalesDetail($merchantId, $branchIds, $startUtc, $endUtc, $timezone),
            'purchases' => $this->extractPurchases($merchantId, $branchIds, $includeUnassigned, $dateFrom, $dateTo),
            'expenses_cash' => $this->extractExpensesCash($merchantId, $branchIds, $includeUnassigned, $startUtc, $endUtc, $timezone),
            default => ['rows' => [], 'total_amount' => 0.0, 'unmapped_category_count' => 0],
        };
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{rows: array<int, array<string, mixed>>, total_amount: float, unmapped_category_count: int}
     */
    private function extractSalesDaily(int $merchantId, array $branchIds, Carbon $startUtc, Carbon $endUtc, string $timezone): array
    {
        if (empty($branchIds) || ! Schema::hasTable('sales_transactions')) {
            return ['rows' => [], 'total_amount' => 0.0, 'unmapped_category_count' => 0];
        }

        $hasServiceCharge = Schema::hasColumn('sales_transactions', 'service_charge_amount');
        $txs = DB::table('sales_transactions as st')
            ->leftJoin('branches as b', 'b.id', '=', 'st.branch_id')
            ->where('st.merchant_id', $merchantId)
            ->whereIn('st.branch_id', $branchIds)
            ->where('st.status', 'completed')
            ->whereNull('st.deleted_at')
            ->whereBetween('st.sold_at', [$startUtc, $endUtc])
            ->orderBy('st.sold_at')
            ->limit(self::EXPORT_MAX_ROWS)
            ->get([
                'st.id',
                'st.sold_at',
                'st.branch_id',
                'b.name as branch_name',
                'st.discount_amount',
                $hasServiceCharge ? 'st.service_charge_amount' : DB::raw('0 as service_charge_amount'),
                'st.tax_amount',
                'st.grand_total',
                'st.total_cogs',
            ]);

        $paymentByTx = [];
        if ($txs->isNotEmpty() && Schema::hasTable('sales_payments')) {
            $txIds = $txs->pluck('id')->all();
            $payments = DB::table('sales_payments')
                ->where('merchant_id', $merchantId)
                ->whereIn('sales_transaction_id', $txIds)
                ->get(['sales_transaction_id', 'payment_method']);

            foreach ($payments as $p) {
                $tId = (int) $p->sales_transaction_id;
                if (! isset($paymentByTx[$tId])) {
                    $paymentByTx[$tId] = (string) $p->payment_method;
                }
            }
        }

        $grouped = [];
        $totalAmount = 0.0;

        foreach ($txs as $tx) {
            $localDate = Carbon::parse((string) $tx->sold_at, 'UTC')->setTimezone($timezone)->toDateString();
            $branchName = (string) ($tx->branch_name ?? 'Utama');
            $method = $paymentByTx[(int) $tx->id] ?? 'cash';
            $accountCode = match ($method) {
                'cash' => '1101',
                'qris', 'ewallet' => '1103',
                default => '1102',
            };

            $key = "{$localDate}|{$tx->branch_id}|{$method}";
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'date' => $localDate,
                    'branch_name' => $branchName,
                    'payment_method' => strtoupper($method),
                    'account_code' => $accountCode,
                    'tx_count' => 0,
                    'dpp' => 0.0,
                    'discount_total' => 0.0,
                    'service_charge_total' => 0.0,
                    'tax_amount' => 0.0,
                    'grand_total' => 0.0,
                    'total_cogs' => 0.0,
                ];
            }

            $grand = round((float) $tx->grand_total, 2);
            $tax = round((float) ($tx->tax_amount ?? 0), 2);
            $dpp = round($grand - $tax, 2);

            $grouped[$key]['tx_count']++;
            $grouped[$key]['dpp'] = round($grouped[$key]['dpp'] + $dpp, 2);
            $grouped[$key]['discount_total'] = round($grouped[$key]['discount_total'] + (float) ($tx->discount_amount ?? 0), 2);
            $grouped[$key]['service_charge_total'] = round($grouped[$key]['service_charge_total'] + (float) ($tx->service_charge_amount ?? 0), 2);
            $grouped[$key]['tax_amount'] = round($grouped[$key]['tax_amount'] + $tax, 2);
            $grouped[$key]['grand_total'] = round($grouped[$key]['grand_total'] + $grand, 2);
            $grouped[$key]['total_cogs'] = round($grouped[$key]['total_cogs'] + (float) ($tx->total_cogs ?? 0), 2);

            $totalAmount = round($totalAmount + $grand, 2);
        }

        return [
            'rows' => array_values($grouped),
            'total_amount' => $totalAmount,
            'unmapped_category_count' => 0,
        ];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{rows: array<int, array<string, mixed>>, total_amount: float, unmapped_category_count: int}
     */
    private function extractSalesDetail(int $merchantId, array $branchIds, Carbon $startUtc, Carbon $endUtc, string $timezone): array
    {
        if (empty($branchIds) || ! Schema::hasTable('sales_transactions')) {
            return ['rows' => [], 'total_amount' => 0.0, 'unmapped_category_count' => 0];
        }

        $hasServiceCharge = Schema::hasColumn('sales_transactions', 'service_charge_amount');
        $hasCustomers = Schema::hasTable('customers');

        $query = DB::table('sales_transactions as st')
            ->leftJoin('branches as b', 'b.id', '=', 'st.branch_id')
            ->where('st.merchant_id', $merchantId)
            ->whereIn('st.branch_id', $branchIds)
            ->where('st.status', 'completed')
            ->whereNull('st.deleted_at')
            ->whereBetween('st.sold_at', [$startUtc, $endUtc])
            ->orderBy('st.sold_at')
            ->limit(self::EXPORT_MAX_ROWS);

        if ($hasCustomers) {
            $query->leftJoin('customers as c', 'c.id', '=', 'st.customer_id');
        }

        $txs = $query->get([
            'st.id',
            'st.transaction_number',
            'st.sold_at',
            'b.name as branch_name',
            $hasCustomers ? 'c.name as customer_name' : DB::raw("'Umum' as customer_name"),
            'st.subtotal',
            'st.discount_amount',
            $hasServiceCharge ? 'st.service_charge_amount' : DB::raw('0 as service_charge_amount'),
            'st.tax_amount',
            'st.grand_total',
            'st.total_cogs',
        ]);

        $paymentByTx = [];
        if ($txs->isNotEmpty() && Schema::hasTable('sales_payments')) {
            $payments = DB::table('sales_payments')
                ->where('merchant_id', $merchantId)
                ->whereIn('sales_transaction_id', $txs->pluck('id')->all())
                ->get(['sales_transaction_id', 'payment_method']);

            foreach ($payments as $p) {
                $tId = (int) $p->sales_transaction_id;
                $paymentByTx[$tId][] = strtoupper((string) $p->payment_method);
            }
        }

        $rows = [];
        $totalAmount = 0.0;
        foreach ($txs as $tx) {
            $grand = round((float) $tx->grand_total, 2);
            $totalAmount = round($totalAmount + $grand, 2);
            $methods = isset($paymentByTx[(int) $tx->id]) ? implode('+', array_unique($paymentByTx[(int) $tx->id])) : 'CASH';

            $rows[] = [
                'date' => Carbon::parse((string) $tx->sold_at, 'UTC')->setTimezone($timezone)->toDateString(),
                'transaction_number' => (string) $tx->transaction_number,
                'branch_name' => (string) ($tx->branch_name ?? 'Utama'),
                'customer_name' => (string) ($tx->customer_name ?? 'Umum'),
                'subtotal' => round((float) $tx->subtotal, 2),
                'discount_amount' => round((float) ($tx->discount_amount ?? 0), 2),
                'service_charge_amount' => round((float) ($tx->service_charge_amount ?? 0), 2),
                'tax_amount' => round((float) ($tx->tax_amount ?? 0), 2),
                'grand_total' => $grand,
                'total_cogs' => round((float) ($tx->total_cogs ?? 0), 2),
                'payment_summary' => $methods,
            ];
        }

        return ['rows' => $rows, 'total_amount' => $totalAmount, 'unmapped_category_count' => 0];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{rows: array<int, array<string, mixed>>, total_amount: float, unmapped_category_count: int}
     */
    private function extractPurchases(
        int $merchantId,
        array $branchIds,
        bool $includeUnassigned,
        string $dateFrom,
        string $dateTo,
    ): array {
        if (! Schema::hasTable('purchase_invoices')) {
            return ['rows' => [], 'total_amount' => 0.0, 'unmapped_category_count' => 0];
        }

        $query = DB::table('purchase_invoices as pi')
            ->leftJoin('branches as b', 'b.id', '=', 'pi.branch_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'pi.supplier_id')
            ->where('pi.merchant_id', $merchantId)
            ->where('pi.status', 'posted')
            ->whereNull('pi.deleted_at')
            ->whereDate('pi.invoice_date', '>=', $dateFrom)
            ->whereDate('pi.invoice_date', '<=', $dateTo)
            ->orderBy('pi.invoice_date')
            ->limit(self::EXPORT_MAX_ROWS);

        if (! empty($branchIds)) {
            $query->where(function ($q) use ($branchIds, $includeUnassigned): void {
                $q->whereIn('pi.branch_id', $branchIds);
                if ($includeUnassigned) {
                    $q->orWhereNull('pi.branch_id');
                }
            });
        } elseif ($includeUnassigned) {
            $query->whereNull('pi.branch_id');
        } else {
            return ['rows' => [], 'total_amount' => 0.0, 'unmapped_category_count' => 0];
        }

        $invoices = $query->get([
            'pi.document_number',
            'pi.supplier_invoice_number',
            'pi.invoice_date',
            'b.name as branch_name',
            's.name as supplier_name',
            'pi.items_subtotal',
            'pi.discount_amount',
            'pi.tax_amount',
            'pi.grand_total',
            'pi.paid_amount',
            'pi.payment_status',
        ]);

        $rows = [];
        $totalAmount = 0.0;
        foreach ($invoices as $inv) {
            $grand = round((float) $inv->grand_total, 2);
            $totalAmount = round($totalAmount + $grand, 2);

            $rows[] = [
                'date' => (string) $inv->invoice_date,
                'document_number' => (string) $inv->document_number,
                'supplier_invoice_number' => (string) ($inv->supplier_invoice_number ?? ''),
                'branch_name' => (string) ($inv->branch_name ?? 'Utama'),
                'supplier_name' => (string) ($inv->supplier_name ?? '-'),
                'items_subtotal' => round((float) ($inv->items_subtotal ?? 0), 2),
                'discount_amount' => round((float) ($inv->discount_amount ?? 0), 2),
                'tax_amount' => round((float) ($inv->tax_amount ?? 0), 2),
                'grand_total' => $grand,
                'paid_amount' => round((float) ($inv->paid_amount ?? 0), 2),
                'payment_status' => (string) ($inv->payment_status ?? 'unpaid'),
            ];
        }

        return ['rows' => $rows, 'total_amount' => $totalAmount, 'unmapped_category_count' => 0];
    }

    /**
     * @param  array<int, int>  $branchIds
     * @return array{rows: array<int, array<string, mixed>>, total_amount: float, unmapped_category_count: int}
     */
    private function extractExpensesCash(
        int $merchantId,
        array $branchIds,
        bool $includeUnassigned,
        Carbon $startUtc,
        Carbon $endUtc,
        string $timezone,
    ): array {
        if (! Schema::hasTable('cash_transactions')) {
            return ['rows' => [], 'total_amount' => 0.0, 'unmapped_category_count' => 0];
        }

        $hasCategories = Schema::hasTable('cash_categories') && Schema::hasColumn('cash_transactions', 'cash_category_id');

        $query = DB::table('cash_transactions as ct')
            ->leftJoin('cash_bank_accounts as acc', 'acc.id', '=', 'ct.cash_bank_account_id')
            ->leftJoin('branches as b', 'b.id', '=', 'ct.branch_id')
            ->where('ct.merchant_id', $merchantId)
            ->where('ct.status', 'posted')
            ->where('ct.transaction_type', '!=', CashTransactionType::VoidReversal->value)
            ->whereBetween('ct.transacted_at', [$startUtc, $endUtc])
            ->orderBy('ct.transacted_at')
            ->limit(self::EXPORT_MAX_ROWS);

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
            return ['rows' => [], 'total_amount' => 0.0, 'unmapped_category_count' => 0];
        }

        if ($hasCategories) {
            $query->leftJoin('cash_categories as cc', 'cc.id', '=', 'ct.cash_category_id');
        }

        $txs = $query->get([
            'ct.transaction_number',
            'ct.transacted_at',
            'ct.direction',
            'ct.transaction_type',
            'ct.category',
            'ct.amount',
            'ct.reference_number',
            'ct.description',
            'acc.code as cash_account_code',
            'acc.name as cash_account_name',
            'b.name as branch_name',
            $hasCategories ? 'cc.name as master_category_name' : DB::raw('NULL as master_category_name'),
            $hasCategories ? 'cc.classification' : DB::raw('NULL as classification'),
            $hasCategories ? 'cc.external_account_code' : DB::raw('NULL as external_account_code'),
        ]);

        $rows = [];
        $totalAmount = 0.0;
        $unmappedCount = 0;

        foreach ($txs as $tx) {
            $amount = round((float) $tx->amount, 2);
            $totalAmount = round($totalAmount + $amount, 2);

            $extCode = trim((string) ($tx->external_account_code ?? ''));
            if ($extCode === '' && in_array((string) $tx->transaction_type, ['cash_in', 'cash_out'], true)) {
                $unmappedCount++;
            }

            $rows[] = [
                'date' => Carbon::parse((string) $tx->transacted_at, 'UTC')->setTimezone($timezone)->toDateString(),
                'transaction_number' => (string) $tx->transaction_number,
                'branch_name' => (string) ($tx->branch_name ?? 'Pusat / Umum'),
                'cash_account_code' => (string) ($tx->cash_account_code ?? '1101'),
                'cash_account_name' => (string) ($tx->cash_account_name ?? 'Kas/Bank'),
                'direction' => (string) $tx->direction,
                'transaction_type' => (string) $tx->transaction_type,
                'category_name' => (string) ($tx->master_category_name ?: $tx->category ?: '-'),
                'classification' => (string) ($tx->classification ?? '-'),
                'external_account_code' => $extCode,
                'amount' => $amount,
                'reference_number' => (string) ($tx->reference_number ?? ''),
                'description' => (string) ($tx->description ?? ''),
            ];
        }

        return [
            'rows' => $rows,
            'total_amount' => $totalAmount,
            'unmapped_category_count' => $unmappedCount,
        ];
    }

    private function resolvePreset(string $preset): string
    {
        if (! isset($this->formatters[$preset])) {
            throw ValidationException::withMessages([
                'preset' => 'Preset export tidak dikenali. Pilihan valid: generic, accurate, mekari_jurnal.',
            ]);
        }

        return $preset;
    }

    private function resolveDataset(string $dataset): string
    {
        $allowed = ['sales_daily', 'sales_detail', 'purchases', 'expenses_cash'];
        if (! in_array($dataset, $allowed, true)) {
            throw ValidationException::withMessages([
                'dataset' => 'Dataset export tidak dikenali.',
            ]);
        }

        return $dataset;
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
     * @param  array<string, mixed>  $filters
     * @return array{date_from: string, date_to: string, start_utc: Carbon, end_utc: Carbon}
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

        return [
            'date_from' => $fromLocal->toDateString(),
            'date_to' => $toLocal->toDateString(),
            'start_utc' => $fromLocal->copy()->utc(),
            'end_utc' => $toLocal->copy()->utc(),
        ];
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
