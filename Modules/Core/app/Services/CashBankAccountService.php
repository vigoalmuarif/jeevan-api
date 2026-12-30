<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Abstracts\BaseService;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\CashBankAccount;

class CashBankAccountService extends BaseService
{
    public function list(array $filters = []): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchantId();

        $query = CashBankAccount::query()
            ->where('merchant_id', $merchantId);

        if (Schema::hasTable('branches')) {
            $query->with('branch:id,name,code');
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search): void {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('bank_name', 'like', "%{$search}%")
                    ->orWhere('account_number', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['account_type']) && in_array((string) $filters['account_type'], ['cash', 'bank', 'ewallet'], true)) {
            $query->where('account_type', (string) $filters['account_type']);
        }

        if (array_key_exists('branch_id', $filters) && $filters['branch_id'] !== null && $filters['branch_id'] !== '') {
            $query->where('branch_id', (int) $filters['branch_id']);
        }

        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $isActive = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isActive !== null) {
                $query->where('is_active', $isActive);
            }
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);

        $paginator = $query
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($perPage);

        if ($paginator->count() > 0 && Schema::hasTable('payment_methods')) {
            $accountIds = collect($paginator->items())->pluck('id')->all();
            $counts = DB::table('payment_methods')
                ->selectRaw('cash_bank_account_id, COUNT(*) as cnt')
                ->where('merchant_id', $merchantId)
                ->whereNull('deleted_at')
                ->whereIn('cash_bank_account_id', $accountIds)
                ->groupBy('cash_bank_account_id')
                ->pluck('cnt', 'cash_bank_account_id');

            foreach ($paginator->items() as $account) {
                $account->setAttribute('payment_methods_count', (int) ($counts->get($account->id) ?? 0));
            }
        }

        return $paginator;
    }

    public function options(?int $branchId = null, ?string $accountType = null): EloquentCollection
    {
        $merchantId = $this->requireMerchantId();

        $query = CashBankAccount::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true);

        if (Schema::hasTable('branches')) {
            $query->with('branch:id,name,code');
        }

        if ($branchId !== null && $branchId > 0) {
            $query->where(function ($q) use ($branchId): void {
                $q->whereNull('branch_id')->orWhere('branch_id', $branchId);
            });
        }

        if ($accountType !== null && in_array($accountType, ['cash', 'bank', 'ewallet'], true)) {
            $query->where('account_type', $accountType);
        }

        return $query
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function findOrFail(int $id): CashBankAccount
    {
        $merchantId = $this->requireMerchantId();

        $query = CashBankAccount::query()->where('merchant_id', $merchantId);
        if (Schema::hasTable('branches')) {
            $query->with('branch:id,name,code');
        }

        $account = $query->findOrFail($id);

        if (Schema::hasTable('payment_methods')) {
            $count = DB::table('payment_methods')
                ->where('merchant_id', $merchantId)
                ->where('cash_bank_account_id', $account->id)
                ->whereNull('deleted_at')
                ->count();
            $account->setAttribute('payment_methods_count', (int) $count);
        }

        return $account;
    }

    public function create(array $data): CashBankAccount
    {
        $merchantId = $this->requireMerchantId();

        return DB::transaction(function () use ($merchantId, $data): CashBankAccount {
            $branchId = isset($data['branch_id']) && $data['branch_id'] !== null && $data['branch_id'] !== ''
                ? (int) $data['branch_id']
                : null;
            $this->assertValidBranch($merchantId, $branchId);

            $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
            $isDefault = $isActive && ! empty($data['is_default']);

            $account = new CashBankAccount;
            $account->merchant_id = $merchantId;
            $account->branch_id = $branchId;
            $account->code = strtoupper(trim((string) $data['code']));
            $account->name = trim((string) $data['name']);
            $account->account_type = (string) $data['account_type'];
            $account->bank_name = $this->nullableTrimmed($data['bank_name'] ?? null);
            $account->account_number = $this->nullableTrimmed($data['account_number'] ?? null);
            $account->account_holder = $this->nullableTrimmed($data['account_holder'] ?? null);
            $account->currency = strtoupper(trim((string) ($data['currency'] ?? 'IDR'))) ?: 'IDR';
            $openingBalance = round((float) ($data['opening_balance'] ?? 0), 2);
            $account->opening_balance = $openingBalance;
            if (Schema::hasColumn('cash_bank_accounts', 'current_balance')) {
                $account->current_balance = $openingBalance;
            }
            $account->is_default = $isDefault;
            $account->is_active = $isActive;
            $account->description = $this->nullableTrimmed($data['description'] ?? null);
            $account->sort_order = (int) ($data['sort_order'] ?? 0);
            $account->save();

            if ($account->is_default) {
                $this->clearOtherDefaults($merchantId, (int) $account->id);
            }

            return $this->loadBranch($account->fresh());
        });
    }

    public function update(int $id, array $data): CashBankAccount
    {
        $merchantId = $this->requireMerchantId();

        return DB::transaction(function () use ($merchantId, $id, $data): CashBankAccount {
            $account = CashBankAccount::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (array_key_exists('branch_id', $data)) {
                $branchId = $data['branch_id'] !== null && $data['branch_id'] !== ''
                    ? (int) $data['branch_id']
                    : null;
                $this->assertValidBranch($merchantId, $branchId);
                $account->branch_id = $branchId;
            }
            if (array_key_exists('code', $data)) {
                $account->code = strtoupper(trim((string) $data['code']));
            }
            if (array_key_exists('name', $data)) {
                $account->name = trim((string) $data['name']);
            }
            if (array_key_exists('account_type', $data)) {
                $account->account_type = (string) $data['account_type'];
            }
            if (array_key_exists('bank_name', $data)) {
                $account->bank_name = $this->nullableTrimmed($data['bank_name']);
            }
            if (array_key_exists('account_number', $data)) {
                $account->account_number = $this->nullableTrimmed($data['account_number']);
            }
            if (array_key_exists('account_holder', $data)) {
                $account->account_holder = $this->nullableTrimmed($data['account_holder']);
            }
            if (array_key_exists('currency', $data)) {
                $account->currency = strtoupper(trim((string) $data['currency'])) ?: 'IDR';
            }
            if (array_key_exists('opening_balance', $data)) {
                $account->opening_balance = round((float) $data['opening_balance'], 2);
            }
            if (array_key_exists('is_active', $data)) {
                $account->is_active = (bool) $data['is_active'];
            }
            if (array_key_exists('is_default', $data)) {
                $account->is_default = (bool) $data['is_default'];
            }
            if (array_key_exists('description', $data)) {
                $account->description = $this->nullableTrimmed($data['description']);
            }
            if (array_key_exists('sort_order', $data)) {
                $account->sort_order = (int) $data['sort_order'];
            }

            if (! $account->is_active) {
                $account->is_default = false;
            }

            $account->save();

            if ($account->is_default) {
                $this->clearOtherDefaults($merchantId, (int) $account->id);
            }

            return $this->loadBranch($account->fresh());
        });
    }

    public function setDefault(int $id): CashBankAccount
    {
        $merchantId = $this->requireMerchantId();

        return DB::transaction(function () use ($merchantId, $id): CashBankAccount {
            $account = CashBankAccount::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (! $account->is_active) {
                throw ValidationException::withMessages([
                    'account' => 'Akun kas/bank nonaktif tidak dapat dijadikan default.',
                ]);
            }

            $this->clearOtherDefaults($merchantId, (int) $account->id);
            $account->is_default = true;
            $account->save();

            return $this->loadBranch($account->fresh());
        });
    }

    public function delete(int $id): void
    {
        $merchantId = $this->requireMerchantId();

        DB::transaction(function () use ($merchantId, $id): void {
            $account = CashBankAccount::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (Schema::hasTable('payment_methods')) {
                $inUse = DB::table('payment_methods')
                    ->where('merchant_id', $merchantId)
                    ->where('cash_bank_account_id', $account->id)
                    ->whereNull('deleted_at')
                    ->exists();

                if ($inUse) {
                    throw ValidationException::withMessages([
                        'account' => 'Akun masih terhubung dengan metode pembayaran aktif. Pindahkan metode pembayaran ke akun lain terlebih dahulu.',
                    ]);
                }
            }

            $account->is_default = false;
            $account->is_active = false;
            $account->code = substr((string) $account->code, 0, 20).'__D'.$account->id;
            $account->save();
            $account->delete();
        });
    }

    public function seedDefaultsForMerchant(int $merchantId): EloquentCollection
    {
        return DB::transaction(function () use ($merchantId): EloquentCollection {
            $hasDefault = CashBankAccount::query()
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->where('is_default', true)
                ->exists();

            $presets = [
                [
                    'code' => 'KAS-UTAMA',
                    'name' => 'Kas Utama',
                    'account_type' => 'cash',
                    'is_default' => ! $hasDefault,
                    'sort_order' => 1,
                    'description' => 'Kas tunai operasional toko / laci kasir.',
                ],
                [
                    'code' => 'BANK-UTAMA',
                    'name' => 'Rekening Bank Utama',
                    'account_type' => 'bank',
                    'is_default' => false,
                    'sort_order' => 2,
                    'description' => 'Rekening bank utama untuk penerimaan transfer, QRIS, dan pembayaran supplier.',
                ],
            ];

            $ids = [];
            foreach ($presets as $preset) {
                $account = CashBankAccount::query()
                    ->where('merchant_id', $merchantId)
                    ->where('code', $preset['code'])
                    ->first();

                if (! $account) {
                    $account = new CashBankAccount;
                    $account->merchant_id = $merchantId;
                    $account->code = $preset['code'];
                    $account->name = $preset['name'];
                    $account->account_type = $preset['account_type'];
                    $account->currency = 'IDR';
                    $account->opening_balance = 0;
                    $account->is_default = $preset['is_default'];
                    $account->is_active = true;
                    $account->sort_order = $preset['sort_order'];
                    $account->description = $preset['description'];
                    $account->save();
                }

                $ids[] = $account->id;
            }

            $query = CashBankAccount::query()
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $ids)
                ->orderBy('sort_order')
                ->orderBy('id');

            if (Schema::hasTable('branches')) {
                $query->with('branch:id,name,code');
            }

            return $query->get();
        });
    }

    private function assertValidBranch(int $merchantId, ?int $branchId): void
    {
        if ($branchId === null || ! Schema::hasTable('branches')) {
            return;
        }

        $exists = DB::table('branches')
            ->where('id', $branchId)
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang tidak ditemukan untuk toko ini.',
            ]);
        }
    }

    private function clearOtherDefaults(int $merchantId, int $excludeId): void
    {
        CashBankAccount::query()
            ->where('merchant_id', $merchantId)
            ->where('id', '!=', $excludeId)
            ->where('is_default', true)
            ->update(['is_default' => false]);
    }

    private function loadBranch(CashBankAccount $account): CashBankAccount
    {
        if (Schema::hasTable('branches')) {
            $account->load('branch:id,name,code');
        }

        return $account;
    }

    private function nullableTrimmed(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function requireMerchantId(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }
}
