<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Core\Enums\CashTransactionType;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\CashBankAccount;
use Modules\Core\Models\CashCategory;
use Modules\Core\Models\CashTransaction;

class CashLedgerService
{
    private const EXPORT_MAX_ROWS = 5000;

    /**
     * Catat mutasi kas/bank secara atomik & terkunci (WAJIB dipanggil di dalam DB::transaction()).
     */
    public function recordMutation(
        int $accountId,
        string $direction,
        CashTransactionType $type,
        float|string $amount,
        ?int $branchId = null,
        ?string $category = null,
        ?string $description = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $referenceNumber = null,
        ?string $transferGroupCode = null,
        ?int $counterpartyAccountId = null,
        ?Carbon $transactedAt = null,
        ?int $createdBy = null,
        ?CashBankAccount $lockedAccount = null,
        ?int $cashCategoryId = null,
    ): CashTransaction {
        if (DB::transactionLevel() <= 0) {
            throw new LogicException('CashLedgerService::recordMutation() must be called inside a database transaction.');
        }

        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        if (! in_array($direction, ['in', 'out'], true)) {
            throw ValidationException::withMessages(['direction' => 'Arah mutasi kas harus in atau out.']);
        }

        $amountStr = number_format(round((float) $amount, 2), 2, '.', '');
        if (bccomp($amountStr, '0.00', 2) <= 0) {
            throw ValidationException::withMessages(['amount' => 'Nominal mutasi kas harus lebih dari 0.']);
        }

        $account = $lockedAccount ?? CashBankAccount::query()
            ->where('merchant_id', $merchantId)
            ->where('id', $accountId)
            ->lockForUpdate()
            ->first();

        if (! $account || (int) $account->merchant_id !== $merchantId) {
            throw ValidationException::withMessages([
                'cash_bank_account_id' => 'Akun kas/bank tidak ditemukan.',
            ]);
        }

        if (! $account->is_active && $type !== CashTransactionType::VoidReversal) {
            throw ValidationException::withMessages([
                'cash_bank_account_id' => "Akun '{$account->name}' sedang tidak aktif.",
            ]);
        }

        $balanceBefore = number_format((float) ($account->current_balance ?? $account->opening_balance ?? 0), 2, '.', '');
        $balanceAfter = $direction === 'in'
            ? bcadd($balanceBefore, $amountStr, 2)
            : bcsub($balanceBefore, $amountStr, 2);

        $account->forceFill(['current_balance' => $balanceAfter])->save();

        $timezone = $this->resolveMerchantTimezone($merchantId);
        $txTime = ($transactedAt ?? now())->copy()->utc();
        $txNumber = $this->generateTransactionNumber($merchantId, $txTime, $timezone);

        $tx = new CashTransaction;
        $tx->merchant_id = $merchantId;
        $txPayload = [
            'branch_id' => $branchId ?? ($account->branch_id ? (int) $account->branch_id : null),
            'cash_bank_account_id' => (int) $account->id,
            'transaction_number' => $txNumber,
            'direction' => $direction,
            'transaction_type' => $type->value,
            'category' => $category !== null && trim($category) !== '' ? trim($category) : null,
            'amount' => $amountStr,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'transacted_at' => $txTime,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reference_number' => $referenceNumber,
            'transfer_group_code' => $transferGroupCode,
            'counterparty_account_id' => $counterpartyAccountId,
            'description' => $description !== null && trim($description) !== '' ? trim($description) : null,
            'status' => 'posted',
            'created_by' => $createdBy ?? Auth::guard('merchant')->id(),
        ];
        if (Schema::hasColumn('cash_transactions', 'cash_category_id')) {
            $txPayload['cash_category_id'] = $cashCategoryId;
        }
        $tx->fill($txPayload);
        $tx->save();

        return $tx;
    }

    /**
     * Catat transaksi kas masuk / kas keluar / setoran shift manual.
     *
     * @param  array<string, mixed>  $data
     */
    public function createManual(array $data): CashTransaction
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $type = CashTransactionType::tryFrom((string) ($data['transaction_type'] ?? ''));
        if (! $type || ! in_array($type, [CashTransactionType::CashIn, CashTransactionType::CashOut, CashTransactionType::SalesSettlement], true)) {
            throw ValidationException::withMessages([
                'transaction_type' => 'Jenis transaksi manual tidak valid.',
            ]);
        }

        $direction = $type === CashTransactionType::CashOut ? 'out' : 'in';
        $timezone = $this->resolveMerchantTimezone($merchantId);
        $transactedAt = ! empty($data['transacted_at'])
            ? $this->parseDateTime((string) $data['transacted_at'], $timezone)
            : now();

        $cashCategoryId = null;
        $categoryName = isset($data['category']) ? (string) $data['category'] : null;

        if (! empty($data['cash_category_id']) && Schema::hasTable('cash_categories')) {
            $cat = CashCategory::query()
                ->where('merchant_id', $merchantId)
                ->where('id', (int) $data['cash_category_id'])
                ->first();

            if (! $cat) {
                throw ValidationException::withMessages([
                    'cash_category_id' => 'Kategori kas/biaya tidak ditemukan.',
                ]);
            }

            if (! $cat->is_active) {
                throw ValidationException::withMessages([
                    'cash_category_id' => "Kategori '{$cat->name}' sedang tidak aktif.",
                ]);
            }

            if ($cat->direction !== $direction) {
                throw ValidationException::withMessages([
                    'cash_category_id' => "Kategori '{$cat->name}' tidak sesuai dengan arah transaksi ({$direction}).",
                ]);
            }

            $cashCategoryId = (int) $cat->id;
            $categoryName = (string) $cat->name;
        }

        return DB::transaction(function () use ($data, $direction, $type, $transactedAt, $cashCategoryId, $categoryName) {
            $tx = $this->recordMutation(
                accountId: (int) $data['cash_bank_account_id'],
                direction: $direction,
                type: $type,
                amount: (float) $data['amount'],
                branchId: ! empty($data['branch_id']) ? (int) $data['branch_id'] : null,
                category: $categoryName,
                description: isset($data['description']) ? (string) $data['description'] : null,
                referenceType: 'manual',
                referenceNumber: isset($data['reference_number']) && trim((string) $data['reference_number']) !== '' ? trim((string) $data['reference_number']) : null,
                transactedAt: $transactedAt,
                cashCategoryId: $cashCategoryId,
            );

            $relations = ['account:id,code,name,account_type', 'branch:id,name', 'creator:id,name'];
            if (Schema::hasTable('cash_categories')) {
                $relations[] = 'cashCategory:id,code,name,classification,external_account_code';
            }

            return $tx->load($relations);
        });
    }

    /**
     * Transfer saldo antar akun kas/bank secara atomik dengan penguncian deterministik (ID ASC anti-deadlock).
     *
     * @param  array<string, mixed>  $data
     * @return array{transfer_group_code: string, out_transaction: CashTransaction, in_transaction: CashTransaction}
     */
    public function transfer(array $data): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $fromId = (int) $data['from_account_id'];
        $toId = (int) $data['to_account_id'];

        if ($fromId === $toId) {
            throw ValidationException::withMessages([
                'to_account_id' => 'Akun tujuan tidak boleh sama dengan akun asal.',
            ]);
        }

        $timezone = $this->resolveMerchantTimezone($merchantId);
        $transactedAt = ! empty($data['transacted_at'])
            ? $this->parseDateTime((string) $data['transacted_at'], $timezone)
            : now();

        return DB::transaction(function () use ($merchantId, $fromId, $toId, $data, $transactedAt, $timezone) {
            // Kunci kedua akun secara deterministik berdasarkan ID ASC (anti-deadlock)
            $lockIds = [$fromId, $toId];
            sort($lockIds);

            $locked = CashBankAccount::query()
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $lockIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var CashBankAccount|null $fromAccount */
            $fromAccount = $locked->get($fromId);
            /** @var CashBankAccount|null $toAccount */
            $toAccount = $locked->get($toId);

            if (! $fromAccount || ! $fromAccount->is_active) {
                throw ValidationException::withMessages(['from_account_id' => 'Akun asal tidak ditemukan atau tidak aktif.']);
            }
            if (! $toAccount || ! $toAccount->is_active) {
                throw ValidationException::withMessages(['to_account_id' => 'Akun tujuan tidak ditemukan atau tidak aktif.']);
            }

            $groupCode = $this->generateTransferGroupCode($merchantId, $transactedAt, $timezone);
            $note = isset($data['description']) && trim((string) $data['description']) !== ''
                ? trim((string) $data['description'])
                : "Transfer {$fromAccount->name} → {$toAccount->name}";

            $outTx = $this->recordMutation(
                accountId: $fromId,
                direction: 'out',
                type: CashTransactionType::TransferOut,
                amount: (float) $data['amount'],
                branchId: ! empty($data['branch_id']) ? (int) $data['branch_id'] : null,
                category: 'Transfer Antar Akun',
                description: $note,
                referenceType: 'transfer',
                referenceNumber: $groupCode,
                transferGroupCode: $groupCode,
                counterpartyAccountId: $toId,
                transactedAt: $transactedAt,
                lockedAccount: $fromAccount,
            );

            $inTx = $this->recordMutation(
                accountId: $toId,
                direction: 'in',
                type: CashTransactionType::TransferIn,
                amount: (float) $data['amount'],
                branchId: ! empty($data['branch_id']) ? (int) $data['branch_id'] : null,
                category: 'Transfer Antar Akun',
                description: $note,
                referenceType: 'transfer',
                referenceNumber: $groupCode,
                transferGroupCode: $groupCode,
                counterpartyAccountId: $fromId,
                transactedAt: $transactedAt,
                lockedAccount: $toAccount,
            );

            return [
                'transfer_group_code' => $groupCode,
                'out_transaction' => $outTx->load(['account:id,code,name,account_type', 'counterpartyAccount:id,code,name', 'branch:id,name', 'creator:id,name']),
                'in_transaction' => $inTx->load(['account:id,code,name,account_type', 'counterpartyAccount:id,code,name', 'branch:id,name', 'creator:id,name']),
            ];
        });
    }

    /**
     * Void transaksi kas manual atau pasangan transfer (otomatis menerbitkan mutasi pembalik).
     */
    public function voidTransaction(int $id, string $reason): CashTransaction
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Alasan pembatalan wajib diisi minimal 3 karakter.']);
        }

        return DB::transaction(function () use ($merchantId, $id, $cleanReason) {
            $tx = CashTransaction::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($tx->status === 'voided') {
                throw ValidationException::withMessages(['status' => 'Transaksi kas ini sudah dibatalkan sebelumnya.']);
            }

            if ($tx->transaction_type->isSystemManaged()) {
                throw ValidationException::withMessages([
                    'transaction_type' => 'Transaksi kas otomatis dari modul Pembelian hanya dapat dibatalkan melalui dokumen sumbernya.',
                ]);
            }

            $targets = collect([$tx]);
            if ($tx->transfer_group_code) {
                $targets = CashTransaction::query()
                    ->where('merchant_id', $merchantId)
                    ->where('transfer_group_code', $tx->transfer_group_code)
                    ->where('status', 'posted')
                    ->lockForUpdate()
                    ->get();
            }

            $this->reverseTransactionsInternal($merchantId, $targets, $cleanReason);

            return $tx->fresh()->load(['account:id,code,name,account_type', 'counterpartyAccount:id,code,name', 'branch:id,name', 'creator:id,name', 'voider:id,name']);
        });
    }

    /**
     * Balikkan seluruh mutasi kas aktif yang berasal dari dokumen referensi tertentu (mis. void PurchaseReturn / PurchasePayment).
     */
    public function reverseByReference(string $referenceType, int $referenceId, string $reason): int
    {
        if (DB::transactionLevel() <= 0) {
            throw new LogicException('CashLedgerService::reverseByReference() must be called inside a database transaction.');
        }

        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $targets = CashTransaction::query()
            ->where('merchant_id', $merchantId)
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->where('status', 'posted')
            ->lockForUpdate()
            ->get();

        if ($targets->isEmpty()) {
            return 0;
        }

        $this->reverseTransactionsInternal($merchantId, $targets, trim($reason));

        return $targets->count();
    }

    /**
     * Cari akun kas/bank default aktif milik merchant (dipakai sebagai fallback refund pembelian bila akun tidak dipilih eksplisit).
     */
    public function resolveDefaultAccountId(int $merchantId, ?string $preferredType = null): ?int
    {
        if (! Schema::hasTable('cash_bank_accounts')) {
            return null;
        }

        $accountType = match ($preferredType) {
            'cash' => 'cash',
            'transfer', 'bank_transfer' => 'bank',
            'qris', 'ewallet' => 'ewallet',
            default => null,
        };

        $query = CashBankAccount::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true);

        if ($accountType !== null) {
            $matched = (clone $query)
                ->where('account_type', $accountType)
                ->orderByDesc('is_default')
                ->orderBy('sort_order')
                ->value('id');
            if ($matched) {
                return (int) $matched;
            }
        }

        $fallback = $query
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->value('id');

        return $fallback ? (int) $fallback : null;
    }

    /**
     * Daftar mutasi kas/bank terpaginasi (format useDataTable).
     *
     * @param  array<string, mixed>  $params
     */
    public function listTransactions(array $params = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $relations = [
            'account:id,code,name,account_type',
            'counterpartyAccount:id,code,name',
            'branch:id,name',
            'creator:id,name',
            'voider:id,name',
        ];
        if (Schema::hasTable('cash_categories') && Schema::hasColumn('cash_transactions', 'cash_category_id')) {
            $relations[] = 'cashCategory:id,code,name,classification,external_account_code';
        }

        $query = CashTransaction::query()
            ->where('merchant_id', $merchantId)
            ->with($relations);

        $this->applyFilters($query, $params, $timezone);

        $sortParam = (string) ($params['sort'] ?? '-transacted_at');
        $direction = str_starts_with($sortParam, '-') ? 'desc' : 'asc';
        $column = ltrim($sortParam, '-');
        $allowedSorts = ['transacted_at', 'amount', 'transaction_number', 'created_at'];

        if (in_array($column, $allowedSorts, true)) {
            $query->orderBy($column, $direction)->orderByDesc('id');
        } else {
            $query->orderByDesc('transacted_at')->orderByDesc('id');
        }

        $perPage = min(max((int) ($params['per_page'] ?? 20), 1), 100);

        return $query->paginate($perPage);
    }

    /**
     * Ringkasan saldo seluruh akun kas/bank & arus kas periode filter.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function summary(array $params = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $accounts = CashBankAccount::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'account_type', 'bank_name', 'account_number', 'opening_balance', 'current_balance', 'is_default', 'branch_id']);

        $totalBalance = 0.0;
        $cashBalance = 0.0;
        $bankBalance = 0.0;

        $accountList = $accounts->map(function (CashBankAccount $acc) use (&$totalBalance, &$cashBalance, &$bankBalance) {
            $bal = round((float) ($acc->current_balance ?? $acc->opening_balance ?? 0), 2);
            $totalBalance += $bal;
            if ($acc->account_type === 'cash') {
                $cashBalance += $bal;
            } else {
                $bankBalance += $bal;
            }

            return [
                'id' => (int) $acc->id,
                'code' => (string) $acc->code,
                'name' => (string) $acc->name,
                'account_type' => (string) $acc->account_type,
                'bank_name' => $acc->bank_name,
                'account_number' => $acc->account_number,
                'opening_balance' => round((float) $acc->opening_balance, 2),
                'current_balance' => $bal,
                'is_default' => (bool) $acc->is_default,
                'branch_id' => $acc->branch_id ? (int) $acc->branch_id : null,
            ];
        })->values()->all();

        $txQuery = CashTransaction::query()
            ->where('merchant_id', $merchantId)
            ->where('status', 'posted')
            ->where('transaction_type', '!=', CashTransactionType::VoidReversal->value);

        $this->applyFilters($txQuery, $params, $timezone, includeStatus: false);

        $agg = $txQuery->selectRaw(
            'COALESCE(SUM(CASE WHEN direction = ? THEN amount ELSE 0 END), 0) as total_in,
            COALESCE(SUM(CASE WHEN direction = ? THEN amount ELSE 0 END), 0) as total_out,
            COUNT(*) as posted_count',
            ['in', 'out']
        )->first();

        $totalIn = round((float) ($agg->total_in ?? 0), 2);
        $totalOut = round((float) ($agg->total_out ?? 0), 2);

        return [
            'accounts' => $accountList,
            'total_balance' => round($totalBalance, 2),
            'cash_balance' => round($cashBalance, 2),
            'bank_balance' => round($bankBalance, 2),
            'period_in' => $totalIn,
            'period_out' => $totalOut,
            'period_net' => round($totalIn - $totalOut, 2),
            'posted_count' => (int) ($agg->posted_count ?? 0),
        ];
    }

    /**
     * Ekspor CSV buku kas/bank dengan perlindungan CSV formula injection.
     *
     * @param  array<string, mixed>  $params
     * @return array{filename: string, content: string}
     */
    public function exportCsv(array $params = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $query = CashTransaction::query()
            ->where('merchant_id', $merchantId)
            ->with(['account:id,code,name', 'branch:id,name', 'creator:id,name']);

        $this->applyFilters($query, $params, $timezone);

        $rows = $query
            ->orderByDesc('transacted_at')
            ->orderByDesc('id')
            ->limit(self::EXPORT_MAX_ROWS)
            ->get();

        $lines = [
            'Waktu,No. Transaksi,Akun Kas/Bank,Cabang,Jenis,Kategori,Arah,Nominal,Saldo Sebelum,Saldo Sesudah,Referensi,Keterangan,Status,Dibuat Oleh',
        ];

        foreach ($rows as $row) {
            $localTime = $row->transacted_at
                ? $row->transacted_at->copy()->setTimezone($timezone)->format('Y-m-d H:i:s')
                : '';

            $cells = [
                $this->csvSafe($localTime),
                $this->csvSafe((string) $row->transaction_number),
                $this->csvSafe((string) ($row->account?->name ?? '-')),
                $this->csvSafe((string) ($row->branch?->name ?? '-')),
                $this->csvSafe($row->transaction_type->label()),
                $this->csvSafe((string) ($row->category ?? '')),
                $this->csvSafe($row->direction === 'in' ? 'Masuk' : 'Keluar'),
                $this->csvSafe(number_format((float) $row->amount, 2, '.', '')),
                $this->csvSafe(number_format((float) $row->balance_before, 2, '.', '')),
                $this->csvSafe(number_format((float) $row->balance_after, 2, '.', '')),
                $this->csvSafe((string) ($row->reference_number ?? '')),
                $this->csvSafe((string) ($row->description ?? '')),
                $this->csvSafe($row->status === 'voided' ? 'Dibatalkan' : 'Posted'),
                $this->csvSafe((string) ($row->creator?->name ?? '-')),
            ];

            $lines[] = implode(',', $cells);
        }

        $stamp = Carbon::now($timezone)->format('Ymd-His');

        return [
            'filename' => "buku-kas-bank-{$stamp}.csv",
            'content' => "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n",
        ];
    }

    /**
     * @param  Collection<int, CashTransaction>  $targets
     */
    private function reverseTransactionsInternal(int $merchantId, $targets, string $reason): void
    {
        $accountIds = $targets->pluck('cash_bank_account_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        $lockedAccounts = CashBankAccount::query()
            ->where('merchant_id', $merchantId)
            ->whereIn('id', $accountIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $now = now();
        $userId = Auth::guard('merchant')->id();

        foreach ($targets as $target) {
            /** @var CashBankAccount $account */
            $account = $lockedAccounts->get((int) $target->cash_bank_account_id);
            $reverseDirection = $target->direction === 'in' ? 'out' : 'in';

            $this->recordMutation(
                accountId: (int) $target->cash_bank_account_id,
                direction: $reverseDirection,
                type: CashTransactionType::VoidReversal,
                amount: (float) $target->amount,
                branchId: $target->branch_id ? (int) $target->branch_id : null,
                category: 'Pembalikan Void',
                description: "Void {$target->transaction_number}: {$reason}",
                referenceType: 'cash_transaction_void',
                referenceId: (int) $target->id,
                referenceNumber: (string) $target->transaction_number,
                transferGroupCode: $target->transfer_group_code,
                counterpartyAccountId: $target->counterparty_account_id ? (int) $target->counterparty_account_id : null,
                transactedAt: $now,
                createdBy: $userId,
                lockedAccount: $account,
            );

            $target->forceFill([
                'status' => 'voided',
                'voided_at' => $now,
                'voided_by' => $userId,
                'void_reason' => $reason,
            ])->save();
        }
    }

    /**
     * @param  Builder<CashTransaction>  $query
     * @param  array<string, mixed>  $params
     */
    private function applyFilters(Builder $query, array $params, string $timezone, bool $includeStatus = true): void
    {
        $filter = is_array($params['filter'] ?? null) ? $params['filter'] : [];

        $accountId = $filter['cash_bank_account_id'] ?? $params['cash_bank_account_id'] ?? null;
        $branchId = $filter['branch_id'] ?? $params['branch_id'] ?? null;
        $cashCategoryId = $filter['cash_category_id'] ?? $params['cash_category_id'] ?? null;
        $direction = trim((string) ($filter['direction'] ?? $params['direction'] ?? ''));
        $type = trim((string) ($filter['transaction_type'] ?? $params['transaction_type'] ?? ''));
        $status = trim((string) ($filter['status'] ?? $params['status'] ?? ''));
        $dateFrom = trim((string) ($filter['date_from'] ?? $params['date_from'] ?? ''));
        $dateTo = trim((string) ($filter['date_to'] ?? $params['date_to'] ?? ''));
        $search = trim((string) ($filter['search'] ?? $params['search'] ?? ''));

        if ($accountId !== null && $accountId !== '') {
            $query->where('cash_bank_account_id', (int) $accountId);
        }

        if ($branchId !== null && $branchId !== '') {
            $query->where('branch_id', (int) $branchId);
        }

        if ($cashCategoryId !== null && $cashCategoryId !== '' && Schema::hasColumn('cash_transactions', 'cash_category_id')) {
            $query->where('cash_category_id', (int) $cashCategoryId);
        }

        if ($direction !== '' && in_array($direction, ['in', 'out'], true)) {
            $query->where('direction', $direction);
        }

        if ($type !== '') {
            $query->where('transaction_type', $type);
        }

        if ($includeStatus && $status !== '') {
            $query->where('status', $status);
        }

        if ($dateFrom !== '') {
            $query->where('transacted_at', '>=', Carbon::parse($dateFrom, $timezone)->startOfDay()->utc());
        }

        if ($dateTo !== '') {
            $query->where('transacted_at', '<=', Carbon::parse($dateTo, $timezone)->endOfDay()->utc());
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $sub) use ($like) {
                $sub->whereRaw('LOWER(transaction_number) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(reference_number, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(category, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$like]);
            });
        }
    }

    private function generateTransactionNumber(int $merchantId, Carbon $utcTime, string $timezone): string
    {
        $localTime = $utcTime->copy()->setTimezone($timezone);
        $custom = app(DocumentNumberSeriesService::class)->resolveRuntimeConfig($merchantId, 'cash_transaction', $localTime);

        $prefix = $custom ? $custom['rendered_prefix'] : "CSH-{$localTime->format('Ymd')}-";
        $padding = $custom ? $custom['padding_length'] : 4;
        $minStart = $custom ? $custom['next_number'] : 1;

        $last = CashTransaction::query()
            ->where('merchant_id', $merchantId)
            ->where('transaction_number', 'like', $prefix.'%')
            ->orderByDesc('transaction_number')
            ->value('transaction_number');

        $seq = $minStart;
        if (is_string($last) && str_starts_with($last, $prefix)) {
            $seq = max($minStart, ((int) substr($last, strlen($prefix))) + 1);
        }

        return $prefix.str_pad((string) $seq, $padding, '0', STR_PAD_LEFT);
    }

    private function generateTransferGroupCode(int $merchantId, Carbon $utcTime, string $timezone): string
    {
        $localTime = $utcTime->copy()->setTimezone($timezone);
        $custom = app(DocumentNumberSeriesService::class)->resolveRuntimeConfig($merchantId, 'cash_transfer', $localTime);

        $prefix = $custom ? $custom['rendered_prefix'] : "TRF-{$localTime->format('Ymd')}-";
        $padding = $custom ? $custom['padding_length'] : 4;
        $minStart = $custom ? $custom['next_number'] : 1;

        $last = CashTransaction::query()
            ->where('merchant_id', $merchantId)
            ->where('transfer_group_code', 'like', $prefix.'%')
            ->orderByDesc('transfer_group_code')
            ->value('transfer_group_code');

        $seq = $minStart;
        if (is_string($last) && str_starts_with($last, $prefix)) {
            $seq = max($minStart, ((int) substr($last, strlen($prefix))) + 1);
        }

        return $prefix.str_pad((string) $seq, $padding, '0', STR_PAD_LEFT);
    }

    private function parseDateTime(string $raw, string $timezone): Carbon
    {
        $trimmed = trim($raw);
        $hasOffset = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $trimmed);

        return $hasOffset ? Carbon::parse($trimmed)->utc() : Carbon::parse($trimmed, $timezone)->utc();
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
