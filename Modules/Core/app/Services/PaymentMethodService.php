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
use Modules\Core\Models\PaymentMethod;

class PaymentMethodService extends BaseService
{
    public function __construct(
        private readonly CashBankAccountService $accountService,
    ) {}

    public function list(array $filters = []): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchantId();

        $query = PaymentMethod::query()
            ->where('merchant_id', $merchantId);

        if (Schema::hasTable('cash_bank_accounts')) {
            $query->with('cashBankAccount:id,code,name,account_type');
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search): void {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['category'])) {
            $query->where('category', (string) $filters['category']);
        }

        if (! empty($filters['scope']) && in_array((string) $filters['scope'], ['sales', 'purchase', 'both'], true)) {
            $query->where('scope', (string) $filters['scope']);
        }

        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $isActive = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isActive !== null) {
                $query->where('is_active', $isActive);
            }
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);

        return $query
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function options(?string $scope = null): EloquentCollection
    {
        $merchantId = $this->requireMerchantId();

        $query = PaymentMethod::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true);

        if (Schema::hasTable('cash_bank_accounts')) {
            $query->with('cashBankAccount:id,code,name,account_type');
        }

        if ($scope === 'sales') {
            $query->whereIn('scope', ['sales', 'both'])
                ->orderByDesc('is_default_sales');
        } elseif ($scope === 'purchase') {
            $query->whereIn('scope', ['purchase', 'both'])
                ->orderByDesc('is_default_purchase');
        }

        return $query
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function findOrFail(int $id): PaymentMethod
    {
        $merchantId = $this->requireMerchantId();

        $query = PaymentMethod::query()->where('merchant_id', $merchantId);
        if (Schema::hasTable('cash_bank_accounts')) {
            $query->with('cashBankAccount:id,code,name,account_type');
        }

        return $query->findOrFail($id);
    }

    public function create(array $data): PaymentMethod
    {
        $merchantId = $this->requireMerchantId();

        return DB::transaction(function () use ($merchantId, $data): PaymentMethod {
            $accountId = isset($data['cash_bank_account_id']) && $data['cash_bank_account_id'] !== null && $data['cash_bank_account_id'] !== ''
                ? (int) $data['cash_bank_account_id']
                : null;
            $this->assertValidAccount($merchantId, $accountId);

            $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
            $scope = (string) $data['scope'];
            $defaultSales = $isActive && in_array($scope, ['sales', 'both'], true) && ! empty($data['is_default_sales']);
            $defaultPurchase = $isActive && in_array($scope, ['purchase', 'both'], true) && ! empty($data['is_default_purchase']);

            $method = new PaymentMethod;
            $method->merchant_id = $merchantId;
            $method->cash_bank_account_id = $accountId;
            $method->code = strtoupper(trim((string) $data['code']));
            $method->name = trim((string) $data['name']);
            $method->category = (string) $data['category'];
            $method->scope = $scope;
            $method->mdr_rate = round((float) ($data['mdr_rate'] ?? 0), 2);
            $method->fixed_fee = round((float) ($data['fixed_fee'] ?? 0), 2);
            $method->requires_reference = (bool) ($data['requires_reference'] ?? false);
            $method->is_default_sales = $defaultSales;
            $method->is_default_purchase = $defaultPurchase;
            $method->is_active = $isActive;
            $method->description = isset($data['description']) && trim((string) $data['description']) !== ''
                ? trim((string) $data['description'])
                : null;
            $method->sort_order = (int) ($data['sort_order'] ?? 0);
            $method->save();

            $this->enforceUniqueDefaults($merchantId, $method);

            return $this->loadAccount($method->fresh());
        });
    }

    public function update(int $id, array $data): PaymentMethod
    {
        $merchantId = $this->requireMerchantId();

        return DB::transaction(function () use ($merchantId, $id, $data): PaymentMethod {
            $method = PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (array_key_exists('cash_bank_account_id', $data)) {
                $accountId = $data['cash_bank_account_id'] !== null && $data['cash_bank_account_id'] !== ''
                    ? (int) $data['cash_bank_account_id']
                    : null;
                $this->assertValidAccount($merchantId, $accountId);
                $method->cash_bank_account_id = $accountId;
            }
            if (array_key_exists('code', $data)) {
                $method->code = strtoupper(trim((string) $data['code']));
            }
            if (array_key_exists('name', $data)) {
                $method->name = trim((string) $data['name']);
            }
            if (array_key_exists('category', $data)) {
                $method->category = (string) $data['category'];
            }
            if (array_key_exists('scope', $data)) {
                $method->scope = (string) $data['scope'];
            }
            if (array_key_exists('mdr_rate', $data)) {
                $method->mdr_rate = round((float) $data['mdr_rate'], 2);
            }
            if (array_key_exists('fixed_fee', $data)) {
                $method->fixed_fee = round((float) $data['fixed_fee'], 2);
            }
            if (array_key_exists('requires_reference', $data)) {
                $method->requires_reference = (bool) $data['requires_reference'];
            }
            if (array_key_exists('is_active', $data)) {
                $method->is_active = (bool) $data['is_active'];
            }
            if (array_key_exists('is_default_sales', $data)) {
                $method->is_default_sales = (bool) $data['is_default_sales'];
            }
            if (array_key_exists('is_default_purchase', $data)) {
                $method->is_default_purchase = (bool) $data['is_default_purchase'];
            }
            if (array_key_exists('description', $data)) {
                $method->description = $data['description'] !== null && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : null;
            }
            if (array_key_exists('sort_order', $data)) {
                $method->sort_order = (int) $data['sort_order'];
            }

            if (! $method->is_active) {
                $method->is_default_sales = false;
                $method->is_default_purchase = false;
            }
            if ((string) $method->scope === 'purchase') {
                $method->is_default_sales = false;
            }
            if ((string) $method->scope === 'sales') {
                $method->is_default_purchase = false;
            }

            $method->save();

            $this->enforceUniqueDefaults($merchantId, $method);

            return $this->loadAccount($method->fresh());
        });
    }

    public function setDefault(int $id, string $target): PaymentMethod
    {
        if (! in_array($target, ['sales', 'purchase'], true)) {
            throw ValidationException::withMessages([
                'target' => 'Target default harus sales atau purchase.',
            ]);
        }

        $merchantId = $this->requireMerchantId();

        return DB::transaction(function () use ($merchantId, $id, $target): PaymentMethod {
            $method = PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (! $method->is_active) {
                throw ValidationException::withMessages([
                    'payment_method' => 'Metode pembayaran nonaktif tidak dapat dijadikan default.',
                ]);
            }

            if ($target === 'sales' && ! $method->supportsSales()) {
                throw ValidationException::withMessages([
                    'target' => 'Metode pembayaran ini tidak berlaku untuk penjualan.',
                ]);
            }

            if ($target === 'purchase' && ! $method->supportsPurchase()) {
                throw ValidationException::withMessages([
                    'target' => 'Metode pembayaran ini tidak berlaku untuk pembelian.',
                ]);
            }

            $column = $target === 'sales' ? 'is_default_sales' : 'is_default_purchase';

            PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->where('id', '!=', $method->id)
                ->where($column, true)
                ->update([$column => false]);

            $method->{$column} = true;
            $method->save();

            return $this->loadAccount($method->fresh());
        });
    }

    public function delete(int $id): void
    {
        $merchantId = $this->requireMerchantId();

        DB::transaction(function () use ($merchantId, $id): void {
            $method = PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            $method->is_default_sales = false;
            $method->is_default_purchase = false;
            $method->is_active = false;
            $method->code = substr((string) $method->code, 0, 20).'__D'.$method->id;
            $method->save();
            $method->delete();
        });
    }

    public function seedDefaultsForMerchant(int $merchantId): EloquentCollection
    {
        return DB::transaction(function () use ($merchantId): EloquentCollection {
            $accounts = $this->accountService->seedDefaultsForMerchant($merchantId);
            $cashAccount = $accounts->firstWhere('code', 'KAS-UTAMA')
                ?? CashBankAccount::query()->where('merchant_id', $merchantId)->where('account_type', 'cash')->first();
            $bankAccount = $accounts->firstWhere('code', 'BANK-UTAMA')
                ?? CashBankAccount::query()->where('merchant_id', $merchantId)->where('account_type', 'bank')->first();

            $hasDefaultSales = PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->where('is_default_sales', true)
                ->exists();

            $hasDefaultPurchase = PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->where('is_default_purchase', true)
                ->exists();

            $presets = [
                [
                    'code' => 'CASH',
                    'name' => 'Tunai',
                    'category' => 'cash',
                    'scope' => 'both',
                    'cash_bank_account_id' => $cashAccount?->id,
                    'mdr_rate' => 0,
                    'fixed_fee' => 0,
                    'requires_reference' => false,
                    'is_default_sales' => ! $hasDefaultSales,
                    'is_default_purchase' => false,
                    'sort_order' => 1,
                    'description' => 'Pembayaran tunai langsung.',
                ],
                [
                    'code' => 'QRIS',
                    'name' => 'QRIS',
                    'category' => 'qris',
                    'scope' => 'sales',
                    'cash_bank_account_id' => $bankAccount?->id,
                    'mdr_rate' => 0.70,
                    'fixed_fee' => 0,
                    'requires_reference' => true,
                    'is_default_sales' => false,
                    'is_default_purchase' => false,
                    'sort_order' => 2,
                    'description' => 'Pembayaran QRIS statis/dinamis.',
                ],
                [
                    'code' => 'TRANSFER',
                    'name' => 'Transfer Bank',
                    'category' => 'bank_transfer',
                    'scope' => 'both',
                    'cash_bank_account_id' => $bankAccount?->id,
                    'mdr_rate' => 0,
                    'fixed_fee' => 0,
                    'requires_reference' => true,
                    'is_default_sales' => false,
                    'is_default_purchase' => ! $hasDefaultPurchase,
                    'sort_order' => 3,
                    'description' => 'Transfer antar rekening bank.',
                ],
                [
                    'code' => 'DEBIT',
                    'name' => 'Kartu Debit / EDC',
                    'category' => 'debit_card',
                    'scope' => 'sales',
                    'cash_bank_account_id' => $bankAccount?->id,
                    'mdr_rate' => 0.15,
                    'fixed_fee' => 0,
                    'requires_reference' => true,
                    'is_default_sales' => false,
                    'is_default_purchase' => false,
                    'sort_order' => 4,
                    'description' => 'Pembayaran via mesin EDC kartu debit.',
                ],
                [
                    'code' => 'EWALLET',
                    'name' => 'E-Wallet',
                    'category' => 'ewallet',
                    'scope' => 'sales',
                    'cash_bank_account_id' => $bankAccount?->id,
                    'mdr_rate' => 1.50,
                    'fixed_fee' => 0,
                    'requires_reference' => true,
                    'is_default_sales' => false,
                    'is_default_purchase' => false,
                    'sort_order' => 5,
                    'description' => 'Dompet digital (OVO, GoPay, Dana, ShopeePay).',
                ],
            ];

            $ids = [];
            foreach ($presets as $preset) {
                $method = PaymentMethod::query()
                    ->where('merchant_id', $merchantId)
                    ->where('code', $preset['code'])
                    ->first();

                if (! $method) {
                    $method = new PaymentMethod;
                    $method->merchant_id = $merchantId;
                    $method->cash_bank_account_id = $preset['cash_bank_account_id'];
                    $method->code = $preset['code'];
                    $method->name = $preset['name'];
                    $method->category = $preset['category'];
                    $method->scope = $preset['scope'];
                    $method->mdr_rate = $preset['mdr_rate'];
                    $method->fixed_fee = $preset['fixed_fee'];
                    $method->requires_reference = $preset['requires_reference'];
                    $method->is_default_sales = $preset['is_default_sales'];
                    $method->is_default_purchase = $preset['is_default_purchase'];
                    $method->is_active = true;
                    $method->sort_order = $preset['sort_order'];
                    $method->description = $preset['description'];
                    $method->save();
                }

                $ids[] = $method->id;
            }

            $query = PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $ids)
                ->orderBy('sort_order')
                ->orderBy('id');

            if (Schema::hasTable('cash_bank_accounts')) {
                $query->with('cashBankAccount:id,code,name,account_type');
            }

            return $query->get();
        });
    }

    private function assertValidAccount(int $merchantId, ?int $accountId): void
    {
        if ($accountId === null || ! Schema::hasTable('cash_bank_accounts')) {
            return;
        }

        $exists = CashBankAccount::query()
            ->where('merchant_id', $merchantId)
            ->where('id', $accountId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'cash_bank_account_id' => 'Akun kas/bank tidak ditemukan atau tidak aktif.',
            ]);
        }
    }

    private function enforceUniqueDefaults(int $merchantId, PaymentMethod $method): void
    {
        if ($method->is_default_sales) {
            PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->where('id', '!=', $method->id)
                ->where('is_default_sales', true)
                ->update(['is_default_sales' => false]);
        }

        if ($method->is_default_purchase) {
            PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->where('id', '!=', $method->id)
                ->where('is_default_purchase', true)
                ->update(['is_default_purchase' => false]);
        }
    }

    private function loadAccount(PaymentMethod $method): PaymentMethod
    {
        if (Schema::hasTable('cash_bank_accounts')) {
            $method->load('cashBankAccount:id,code,name,account_type');
        }

        return $method;
    }

    private function requireMerchantId(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }
}
