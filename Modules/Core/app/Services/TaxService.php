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
use Modules\Core\Models\Tax;
use Modules\Merchant\Models\Merchant;

class TaxService extends BaseService
{
    public function list(array $filters = []): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchantId();

        $query = Tax::query()
            ->where('merchant_id', $merchantId);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search): void {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['scope']) && in_array((string) $filters['scope'], ['sales', 'purchase', 'both'], true)) {
            $query->where('scope', (string) $filters['scope']);
        }

        if (! empty($filters['type']) && in_array((string) $filters['type'], ['exclusive', 'inclusive'], true)) {
            $query->where('type', (string) $filters['type']);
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

        if (
            $paginator->count() > 0
            && Schema::hasTable('products')
            && Schema::hasColumn('products', 'tax_id')
        ) {
            $taxIds = collect($paginator->items())->pluck('id')->all();
            $counts = DB::table('products')
                ->selectRaw('tax_id, COUNT(*) as cnt')
                ->where('merchant_id', $merchantId)
                ->whereNull('deleted_at')
                ->whereIn('tax_id', $taxIds)
                ->groupBy('tax_id')
                ->pluck('cnt', 'tax_id');

            foreach ($paginator->items() as $tax) {
                $tax->setAttribute('products_count', (int) ($counts->get($tax->id) ?? 0));
            }
        }

        return $paginator;
    }

    public function options(?string $scope = null): EloquentCollection
    {
        $merchantId = $this->requireMerchantId();

        $query = Tax::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true);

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

    public function findOrFail(int $id): Tax
    {
        $merchantId = $this->requireMerchantId();

        $tax = Tax::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'tax_id')) {
            $count = DB::table('products')
                ->where('merchant_id', $merchantId)
                ->where('tax_id', $tax->id)
                ->whereNull('deleted_at')
                ->count();
            $tax->setAttribute('products_count', (int) $count);
        }

        return $tax;
    }

    public function create(array $data): Tax
    {
        $merchantId = $this->requireMerchantId();

        return DB::transaction(function () use ($merchantId, $data): Tax {
            $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
            $scope = (string) $data['scope'];
            $defaultSales = $isActive && in_array($scope, ['sales', 'both'], true) && ! empty($data['is_default_sales']);
            $defaultPurchase = $isActive && in_array($scope, ['purchase', 'both'], true) && ! empty($data['is_default_purchase']);

            $tax = new Tax;
            $tax->merchant_id = $merchantId;
            $tax->code = strtoupper(trim((string) $data['code']));
            $tax->name = trim((string) $data['name']);
            $tax->rate = round((float) $data['rate'], 2);
            $tax->type = (string) $data['type'];
            $tax->scope = $scope;
            $tax->is_default_sales = $defaultSales;
            $tax->is_default_purchase = $defaultPurchase;
            $tax->is_active = $isActive;
            $tax->description = isset($data['description']) && trim((string) $data['description']) !== ''
                ? trim((string) $data['description'])
                : null;
            $tax->sort_order = (int) ($data['sort_order'] ?? 0);
            $tax->save();

            $this->enforceUniqueDefaults($merchantId, $tax);

            if ($tax->is_default_purchase) {
                $this->syncMerchantPurchaseDefault($merchantId, $tax);
            }

            return $tax->fresh();
        });
    }

    public function update(int $id, array $data): Tax
    {
        $merchantId = $this->requireMerchantId();

        return DB::transaction(function () use ($merchantId, $id, $data): Tax {
            $tax = Tax::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            $previousRate = (float) $tax->rate;

            if (array_key_exists('code', $data)) {
                $tax->code = strtoupper(trim((string) $data['code']));
            }
            if (array_key_exists('name', $data)) {
                $tax->name = trim((string) $data['name']);
            }
            if (array_key_exists('rate', $data)) {
                $tax->rate = round((float) $data['rate'], 2);
            }
            if (array_key_exists('type', $data)) {
                $tax->type = (string) $data['type'];
            }
            if (array_key_exists('scope', $data)) {
                $tax->scope = (string) $data['scope'];
            }
            if (array_key_exists('is_active', $data)) {
                $tax->is_active = (bool) $data['is_active'];
            }
            if (array_key_exists('is_default_sales', $data)) {
                $tax->is_default_sales = (bool) $data['is_default_sales'];
            }
            if (array_key_exists('is_default_purchase', $data)) {
                $tax->is_default_purchase = (bool) $data['is_default_purchase'];
            }
            if (array_key_exists('description', $data)) {
                $tax->description = $data['description'] !== null && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : null;
            }
            if (array_key_exists('sort_order', $data)) {
                $tax->sort_order = (int) $data['sort_order'];
            }

            if (! $tax->is_active) {
                $tax->is_default_sales = false;
                $tax->is_default_purchase = false;
            }
            if ((string) $tax->scope === 'purchase') {
                $tax->is_default_sales = false;
            }
            if ((string) $tax->scope === 'sales') {
                $tax->is_default_purchase = false;
            }

            $tax->save();

            $this->enforceUniqueDefaults($merchantId, $tax);

            $newRate = (float) $tax->rate;
            if (abs($newRate - $previousRate) >= 0.0001 && Schema::hasTable('products') && Schema::hasColumn('products', 'tax_id')) {
                DB::table('products')
                    ->where('merchant_id', $merchantId)
                    ->where('tax_id', $tax->id)
                    ->whereNull('deleted_at')
                    ->update([
                        'tax_rate' => $newRate,
                        'is_taxable' => $newRate > 0,
                        'updated_at' => now(),
                    ]);
            }

            $this->syncMerchantPurchaseDefaultOnTaxChange($merchantId, $tax);

            return $tax->fresh();
        });
    }

    public function setDefault(int $id, string $target): Tax
    {
        if (! in_array($target, ['sales', 'purchase'], true)) {
            throw ValidationException::withMessages([
                'target' => 'Target default harus sales atau purchase.',
            ]);
        }

        $merchantId = $this->requireMerchantId();

        return DB::transaction(function () use ($merchantId, $id, $target): Tax {
            $tax = Tax::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (! $tax->is_active) {
                throw ValidationException::withMessages([
                    'tax' => 'Pajak nonaktif tidak dapat dijadikan default.',
                ]);
            }

            if ($target === 'sales' && ! $tax->supportsSales()) {
                throw ValidationException::withMessages([
                    'target' => 'Pajak ini tidak berlaku untuk penjualan.',
                ]);
            }

            if ($target === 'purchase' && ! $tax->supportsPurchase()) {
                throw ValidationException::withMessages([
                    'target' => 'Pajak ini tidak berlaku untuk pembelian.',
                ]);
            }

            $column = $target === 'sales' ? 'is_default_sales' : 'is_default_purchase';

            Tax::query()
                ->where('merchant_id', $merchantId)
                ->where('id', '!=', $tax->id)
                ->where($column, true)
                ->update([$column => false]);

            $tax->{$column} = true;
            $tax->save();

            if ($target === 'purchase') {
                $this->syncMerchantPurchaseDefault($merchantId, $tax);
            }

            return $tax->fresh();
        });
    }

    public function delete(int $id): void
    {
        $merchantId = $this->requireMerchantId();

        DB::transaction(function () use ($merchantId, $id): void {
            $tax = Tax::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (Schema::hasTable('products') && Schema::hasColumn('products', 'tax_id')) {
                $inUse = DB::table('products')
                    ->where('merchant_id', $merchantId)
                    ->where('tax_id', $tax->id)
                    ->whereNull('deleted_at')
                    ->exists();

                if ($inUse) {
                    throw ValidationException::withMessages([
                        'tax' => 'Pajak masih digunakan oleh produk aktif. Nonaktifkan pajak atau ubah pajak pada produk terkait terlebih dahulu.',
                    ]);
                }
            }

            $tax->is_default_sales = false;
            $tax->is_default_purchase = false;
            $tax->is_active = false;
            $tax->code = substr((string) $tax->code, 0, 20).'__D'.$tax->id;
            $tax->save();
            $tax->delete();

            $this->clearMerchantPurchaseDefaultIfMatched($merchantId, (int) $tax->id);
        });
    }

    public function seedDefaultsForMerchant(int $merchantId, ?string $industryPackageCode = null): EloquentCollection
    {
        return DB::transaction(function () use ($merchantId, $industryPackageCode): EloquentCollection {
            $hasDefaultSales = Tax::query()
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->where('is_default_sales', true)
                ->exists();

            $hasDefaultPurchase = Tax::query()
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->where('is_default_purchase', true)
                ->exists();

            $isFnb = in_array($industryPackageCode, ['cafe', 'cafe_restaurant'], true);

            $presets = [
                [
                    'code' => 'PPN-11',
                    'name' => 'PPN 11%',
                    'rate' => 11.00,
                    'type' => 'exclusive',
                    'scope' => 'both',
                    'is_default_sales' => ! $hasDefaultSales && ! $isFnb,
                    'is_default_purchase' => ! $hasDefaultPurchase,
                    'sort_order' => 1,
                    'description' => 'Pajak Pertambahan Nilai (PPN) standar.',
                ],
                [
                    'code' => 'PB1-10',
                    'name' => 'PB1 Restoran 10%',
                    'rate' => 10.00,
                    'type' => 'exclusive',
                    'scope' => 'sales',
                    'is_default_sales' => ! $hasDefaultSales && $isFnb,
                    'is_default_purchase' => false,
                    'sort_order' => 2,
                    'description' => 'Pajak Barang dan Jasa Tertentu (PB1) untuk makanan & minuman.',
                ],
                [
                    'code' => 'NON-TAX',
                    'name' => 'Bebas Pajak (0%)',
                    'rate' => 0.00,
                    'type' => 'exclusive',
                    'scope' => 'both',
                    'is_default_sales' => false,
                    'is_default_purchase' => false,
                    'sort_order' => 3,
                    'description' => 'Item atau transaksi tidak kena pajak.',
                ],
            ];

            $createdIds = [];
            foreach ($presets as $preset) {
                $tax = Tax::query()
                    ->where('merchant_id', $merchantId)
                    ->where('code', $preset['code'])
                    ->first();

                if (! $tax) {
                    $tax = new Tax;
                    $tax->merchant_id = $merchantId;
                    $tax->code = $preset['code'];
                    $tax->name = $preset['name'];
                    $tax->rate = $preset['rate'];
                    $tax->type = $preset['type'];
                    $tax->scope = $preset['scope'];
                    $tax->is_default_sales = $preset['is_default_sales'];
                    $tax->is_default_purchase = $preset['is_default_purchase'];
                    $tax->is_active = true;
                    $tax->sort_order = $preset['sort_order'];
                    $tax->description = $preset['description'];
                    $tax->save();

                    if ($tax->is_default_purchase) {
                        $this->syncMerchantPurchaseDefault($merchantId, $tax);
                    }
                }

                $createdIds[] = $tax->id;
            }

            return Tax::query()
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $createdIds)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
        });
    }

    private function enforceUniqueDefaults(int $merchantId, Tax $tax): void
    {
        if ($tax->is_default_sales) {
            Tax::query()
                ->where('merchant_id', $merchantId)
                ->where('id', '!=', $tax->id)
                ->where('is_default_sales', true)
                ->update(['is_default_sales' => false]);
        }

        if ($tax->is_default_purchase) {
            Tax::query()
                ->where('merchant_id', $merchantId)
                ->where('id', '!=', $tax->id)
                ->where('is_default_purchase', true)
                ->update(['is_default_purchase' => false]);
        }
    }

    private function syncMerchantPurchaseDefault(int $merchantId, Tax $tax): void
    {
        if (! Schema::hasTable('merchants') || ! Schema::hasColumn('merchants', 'metadata')) {
            return;
        }

        $merchant = Merchant::query()->find($merchantId);
        if (! $merchant) {
            return;
        }

        $metadata = is_array($merchant->metadata) ? $merchant->metadata : [];
        $purchaseMeta = is_array($metadata['purchase'] ?? null) ? $metadata['purchase'] : [];
        $purchaseMeta['default_tax_id'] = (int) $tax->id;
        $purchaseMeta['default_tax_rate'] = (string) ((float) $tax->rate);
        $metadata['purchase'] = $purchaseMeta;

        $merchant->metadata = $metadata;
        $merchant->save();

        if (MerchantContext::id() === $merchantId) {
            MerchantContext::set($merchant->fresh());
        }
    }

    private function syncMerchantPurchaseDefaultOnTaxChange(int $merchantId, Tax $tax): void
    {
        if (! Schema::hasTable('merchants') || ! Schema::hasColumn('merchants', 'metadata')) {
            return;
        }

        $merchant = Merchant::query()->find($merchantId);
        if (! $merchant) {
            return;
        }

        $metadata = is_array($merchant->metadata) ? $merchant->metadata : [];
        $purchaseMeta = is_array($metadata['purchase'] ?? null) ? $metadata['purchase'] : [];
        $linkedId = isset($purchaseMeta['default_tax_id']) ? (int) $purchaseMeta['default_tax_id'] : null;

        if ($tax->is_default_purchase) {
            $purchaseMeta['default_tax_id'] = (int) $tax->id;
            $purchaseMeta['default_tax_rate'] = (string) ((float) $tax->rate);
        } elseif ($linkedId === (int) $tax->id) {
            if (! $tax->is_active || ! $tax->supportsPurchase()) {
                $purchaseMeta['default_tax_id'] = null;
            } else {
                $purchaseMeta['default_tax_rate'] = (string) ((float) $tax->rate);
            }
        } else {
            return;
        }

        $metadata['purchase'] = $purchaseMeta;
        $merchant->metadata = $metadata;
        $merchant->save();

        if (MerchantContext::id() === $merchantId) {
            MerchantContext::set($merchant->fresh());
        }
    }

    private function clearMerchantPurchaseDefaultIfMatched(int $merchantId, int $taxId): void
    {
        if (! Schema::hasTable('merchants') || ! Schema::hasColumn('merchants', 'metadata')) {
            return;
        }

        $merchant = Merchant::query()->find($merchantId);
        if (! $merchant) {
            return;
        }

        $metadata = is_array($merchant->metadata) ? $merchant->metadata : [];
        $purchaseMeta = is_array($metadata['purchase'] ?? null) ? $metadata['purchase'] : [];

        if ((int) ($purchaseMeta['default_tax_id'] ?? 0) !== $taxId) {
            return;
        }

        $purchaseMeta['default_tax_id'] = null;
        $metadata['purchase'] = $purchaseMeta;
        $merchant->metadata = $metadata;
        $merchant->save();

        if (MerchantContext::id() === $merchantId) {
            MerchantContext::set($merchant->fresh());
        }
    }

    private function requireMerchantId(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }
}
