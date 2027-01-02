<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Abstracts\BaseService;
use Modules\Core\Enums\CashCategoryClassification;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\CashCategory;

class CashCategoryService extends BaseService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function defaultPresets(): array
    {
        return [
            // Beban Operasional (OUT)
            ['code' => 'EXP-GAJI', 'name' => 'Gaji & Upah', 'direction' => 'out', 'classification' => 'operating_expense', 'external_account_code' => '6101', 'sort_order' => 10],
            ['code' => 'EXP-SEWA', 'name' => 'Sewa Tempat', 'direction' => 'out', 'classification' => 'operating_expense', 'external_account_code' => '6102', 'sort_order' => 20],
            ['code' => 'EXP-UTIL', 'name' => 'Listrik, Air & Internet', 'direction' => 'out', 'classification' => 'operating_expense', 'external_account_code' => '6103', 'sort_order' => 30],
            ['code' => 'EXP-SUPP', 'name' => 'Perlengkapan & Kemasan', 'direction' => 'out', 'classification' => 'operating_expense', 'external_account_code' => '6104', 'sort_order' => 40],
            ['code' => 'EXP-MKT', 'name' => 'Pemasaran & Iklan', 'direction' => 'out', 'classification' => 'operating_expense', 'external_account_code' => '6105', 'sort_order' => 50],
            ['code' => 'EXP-MNT', 'name' => 'Perawatan & Perbaikan', 'direction' => 'out', 'classification' => 'operating_expense', 'external_account_code' => '6106', 'sort_order' => 60],
            ['code' => 'EXP-TRN', 'name' => 'Transportasi & Pengiriman', 'direction' => 'out', 'classification' => 'operating_expense', 'external_account_code' => '6107', 'sort_order' => 70],
            ['code' => 'EXP-OPS', 'name' => 'Biaya Operasional Lainnya', 'direction' => 'out', 'classification' => 'operating_expense', 'external_account_code' => '6199', 'sort_order' => 80],

            // Pendapatan Lain-lain (IN)
            ['code' => 'INC-OTH', 'name' => 'Pendapatan Lain-lain', 'direction' => 'in', 'classification' => 'other_income', 'external_account_code' => '4201', 'sort_order' => 110],
            ['code' => 'INC-KOM', 'name' => 'Komisi & Cashback', 'direction' => 'in', 'classification' => 'other_income', 'external_account_code' => '4202', 'sort_order' => 120],

            // Non-Operasional / Neraca (TIDAK masuk Laba Rugi)
            ['code' => 'NON-MOD', 'name' => 'Setoran Modal', 'direction' => 'in', 'classification' => 'non_operating', 'external_account_code' => '3101', 'sort_order' => 210],
            ['code' => 'NON-PIN', 'name' => 'Penerimaan Pinjaman', 'direction' => 'in', 'classification' => 'non_operating', 'external_account_code' => '2201', 'sort_order' => 220],
            ['code' => 'NON-PRV', 'name' => 'Prive / Penarikan Pemilik', 'direction' => 'out', 'classification' => 'non_operating', 'external_account_code' => '3102', 'sort_order' => 230],
            ['code' => 'NON-AST', 'name' => 'Pembelian Aset & Peralatan', 'direction' => 'out', 'classification' => 'non_operating', 'external_account_code' => '1501', 'sort_order' => 240],
            ['code' => 'NON-CIC', 'name' => 'Cicilan Pokok Pinjaman', 'direction' => 'out', 'classification' => 'non_operating', 'external_account_code' => '2201', 'sort_order' => 250],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function list(array $filters = []): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchantId();
        $filter = is_array($filters['filter'] ?? null) ? $filters['filter'] : [];

        $search = trim((string) ($filter['search'] ?? $filters['search'] ?? ''));
        $direction = trim((string) ($filter['direction'] ?? $filters['direction'] ?? ''));
        $classification = trim((string) ($filter['classification'] ?? $filters['classification'] ?? ''));
        $rawIsActive = $filter['is_active'] ?? $filters['is_active'] ?? null;

        $query = CashCategory::query()
            ->where('merchant_id', $merchantId);

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(code, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(external_account_code, \'\')) LIKE ?', [$like]);
            });
        }

        if ($direction !== '' && in_array($direction, ['in', 'out'], true)) {
            $query->where('direction', $direction);
        }

        if ($classification !== '' && CashCategoryClassification::tryFrom($classification)) {
            $query->where('classification', $classification);
        }

        if ($rawIsActive !== null && $rawIsActive !== '') {
            $isActive = filter_var($rawIsActive, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isActive !== null) {
                $query->where('is_active', $isActive);
            }
        }

        $sortParam = (string) ($filters['sort'] ?? '');
        if ($sortParam !== '') {
            $sortDir = str_starts_with($sortParam, '-') ? 'desc' : 'asc';
            $column = ltrim($sortParam, '-');
            if (in_array($column, ['name', 'code', 'external_account_code', 'direction', 'classification', 'is_active', 'sort_order'], true)) {
                $query->orderBy($column, $sortDir)->orderBy('id');
            } else {
                $query->orderBy('sort_order')->orderBy('name');
            }
        } else {
            $query->orderBy('sort_order')->orderBy('name');
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);

        return $query->paginate($perPage);
    }

    /**
     * Ringkasan jumlah kategori per klasifikasi untuk kartu KPI.
     *
     * @return array{total: int, operating_expense: int, other_income: int, non_operating: int}
     */
    public function summary(): array
    {
        $merchantId = $this->requireMerchantId();

        $agg = CashCategory::query()
            ->where('merchant_id', $merchantId)
            ->selectRaw(
                "COUNT(*) as total,
                 COALESCE(SUM(CASE WHEN classification = 'operating_expense' THEN 1 ELSE 0 END), 0) as operating_expense,
                 COALESCE(SUM(CASE WHEN classification = 'other_income' THEN 1 ELSE 0 END), 0) as other_income,
                 COALESCE(SUM(CASE WHEN classification = 'non_operating' THEN 1 ELSE 0 END), 0) as non_operating"
            )
            ->first();

        return [
            'total' => (int) ($agg->total ?? 0),
            'operating_expense' => (int) ($agg->operating_expense ?? 0),
            'other_income' => (int) ($agg->other_income ?? 0),
            'non_operating' => (int) ($agg->non_operating ?? 0),
        ];
    }

    public function options(?string $direction = null): EloquentCollection
    {
        $merchantId = $this->requireMerchantId();

        $exists = CashCategory::withTrashed()
            ->where('merchant_id', $merchantId)
            ->exists();

        if (! $exists) {
            $this->seedDefaultsForMerchant($merchantId);
        }

        $query = CashCategory::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true);

        if ($direction !== null && in_array($direction, ['in', 'out'], true)) {
            $query->where('direction', $direction);
        }

        return $query
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): CashCategory
    {
        $merchantId = $this->requireMerchantId();

        $direction = (string) $data['direction'];
        $classification = (string) $data['classification'];
        $this->assertValidDirectionClassification($direction, $classification);

        $code = isset($data['code']) && trim((string) $data['code']) !== ''
            ? strtoupper(trim((string) $data['code']))
            : null;

        if ($code !== null) {
            $this->assertUniqueCode($merchantId, $code);
        }

        $category = new CashCategory;
        $category->merchant_id = $merchantId;
        $category->fill([
            'code' => $code,
            'name' => trim((string) $data['name']),
            'direction' => $direction,
            'classification' => $classification,
            'external_account_code' => isset($data['external_account_code']) && trim((string) $data['external_account_code']) !== ''
                ? trim((string) $data['external_account_code'])
                : null,
            'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                ? trim((string) $data['description'])
                : null,
            'is_system' => false,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'sort_order' => (int) ($data['sort_order'] ?? 100),
        ]);
        $category->save();

        return $category;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data): CashCategory
    {
        $merchantId = $this->requireMerchantId();

        $category = CashCategory::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $direction = array_key_exists('direction', $data) ? (string) $data['direction'] : (string) $category->direction;
        $classification = array_key_exists('classification', $data)
            ? (string) $data['classification']
            : $category->classification->value;

        $this->assertValidDirectionClassification($direction, $classification);

        $code = array_key_exists('code', $data)
            ? (trim((string) ($data['code'] ?? '')) !== '' ? strtoupper(trim((string) $data['code'])) : null)
            : $category->code;

        if ($code !== null && $code !== $category->code) {
            $this->assertUniqueCode($merchantId, $code, (int) $category->id);
        }

        $payload = [
            'code' => $code,
            'direction' => $direction,
            'classification' => $classification,
        ];

        if (array_key_exists('name', $data)) {
            $payload['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('external_account_code', $data)) {
            $payload['external_account_code'] = trim((string) ($data['external_account_code'] ?? '')) !== ''
                ? trim((string) $data['external_account_code'])
                : null;
        }
        if (array_key_exists('description', $data)) {
            $payload['description'] = trim((string) ($data['description'] ?? '')) !== ''
                ? trim((string) $data['description'])
                : null;
        }
        if (array_key_exists('is_active', $data)) {
            $payload['is_active'] = (bool) $data['is_active'];
        }
        if (array_key_exists('sort_order', $data)) {
            $payload['sort_order'] = (int) $data['sort_order'];
        }

        $category->fill($payload)->save();

        return $category->fresh();
    }

    public function delete(int $id): void
    {
        $merchantId = $this->requireMerchantId();

        $category = CashCategory::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $category->delete();
    }

    public function seedDefaultsForMerchant(int $merchantId): EloquentCollection
    {
        DB::transaction(function () use ($merchantId): void {
            $existingCodes = CashCategory::withTrashed()
                ->where('merchant_id', $merchantId)
                ->whereNotNull('code')
                ->pluck('code')
                ->map(fn ($c) => strtoupper((string) $c))
                ->all();

            foreach ($this->defaultPresets() as $preset) {
                $code = strtoupper((string) $preset['code']);
                if (in_array($code, $existingCodes, true)) {
                    continue;
                }

                $category = new CashCategory;
                $category->merchant_id = $merchantId;
                $category->fill([
                    'code' => $code,
                    'name' => $preset['name'],
                    'direction' => $preset['direction'],
                    'classification' => $preset['classification'],
                    'external_account_code' => $preset['external_account_code'],
                    'is_system' => true,
                    'is_active' => true,
                    'sort_order' => $preset['sort_order'],
                ]);
                $category->save();
            }
        });

        return CashCategory::query()
            ->where('merchant_id', $merchantId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    private function assertValidDirectionClassification(string $direction, string $classification): void
    {
        if ($classification === CashCategoryClassification::OperatingExpense->value && $direction !== 'out') {
            throw ValidationException::withMessages([
                'classification' => 'Kategori Beban Operasional hanya berlaku untuk transaksi Kas Keluar (out).',
            ]);
        }

        if ($classification === CashCategoryClassification::OtherIncome->value && $direction !== 'in') {
            throw ValidationException::withMessages([
                'classification' => 'Kategori Pendapatan Lain-lain hanya berlaku untuk transaksi Kas Masuk (in).',
            ]);
        }
    }

    private function assertUniqueCode(int $merchantId, string $code, ?int $ignoreId = null): void
    {
        $query = CashCategory::query()
            ->where('merchant_id', $merchantId)
            ->whereRaw('UPPER(code) = ?', [$code]);

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'code' => "Kode kategori '{$code}' sudah digunakan.",
            ]);
        }
    }

    private function requireMerchantId(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId !== null, 403, 'Merchant context is required.');

        return $merchantId;
    }
}
