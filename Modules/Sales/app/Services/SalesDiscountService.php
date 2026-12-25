<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Enums\ReasonCategory;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\ReasonCode;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Models\SalesDiscount;

class SalesDiscountService
{
    public function list(array $params = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $filter = is_array($params['filter'] ?? null) ? $params['filter'] : [];
        $search = trim((string) ($filter['search'] ?? $params['search'] ?? ''));
        $scope = (string) ($filter['scope'] ?? $params['scope'] ?? '');
        $discountType = (string) ($filter['discount_type'] ?? $params['discount_type'] ?? '');
        $isActive = $filter['is_active'] ?? $params['is_active'] ?? null;

        $query = SalesDiscount::query()
            ->where('merchant_id', $merchantId);

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(code) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$like]);
            });
        }

        if ($scope !== '' && in_array($scope, ['item', 'order', 'both'], true)) {
            $query->where('scope', $scope);
        }

        if ($discountType !== '' && in_array($discountType, ['percentage', 'fixed'], true)) {
            $query->where('discount_type', $discountType);
        }

        if ($isActive !== null && $isActive !== '') {
            $boolVal = filter_var($isActive, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($boolVal !== null) {
                $query->where('is_active', $boolVal);
            }
        }

        $sortParam = (string) ($params['sort'] ?? 'sort_order');
        $direction = str_starts_with($sortParam, '-') ? 'desc' : 'asc';
        $column = ltrim($sortParam, '-');
        $allowedSorts = ['code', 'name', 'scope', 'discount_value', 'is_active', 'sort_order', 'created_at'];

        if (in_array($column, $allowedSorts, true)) {
            $query->orderBy($column, $direction)->orderByDesc('id');
        } else {
            $query->orderBy('sort_order')->orderBy('name')->orderByDesc('id');
        }

        $perPage = min(max((int) ($params['per_page'] ?? 15), 1), 100);

        return $query->paginate($perPage);
    }

    /**
     * Daftar preset diskon aktif untuk POS Kasir (terfilter cabang & tipe order) beserta alasan diskon.
     *
     * @return array{discounts: Collection<int, SalesDiscount>, reasons: array<int, array<string, mixed>>}
     */
    public function activeForPos(?int $branchId = null, ?string $orderType = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $discounts = SalesDiscount::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(fn (SalesDiscount $d) => $d->appliesToBranch($branchId) && $d->appliesToOrderType($orderType))
            ->values();

        $reasons = [];
        if (Schema::hasTable('reason_codes')) {
            $reasons = ReasonCode::query()
                ->where('merchant_id', $merchantId)
                ->where('category', ReasonCategory::DiscountOverride->value)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'requires_note', 'requires_approval'])
                ->map(fn (ReasonCode $r) => [
                    'id' => (int) $r->id,
                    'code' => (string) $r->code,
                    'name' => (string) $r->name,
                    'requires_note' => (bool) $r->requires_note,
                    'requires_approval' => (bool) $r->requires_approval,
                ])
                ->values()
                ->all();
        }

        return [
            'discounts' => $discounts,
            'reasons' => $reasons,
        ];
    }

    public function show(int $id): SalesDiscount
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return SalesDiscount::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);
    }

    public function create(array $data): SalesDiscount
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $payload = $this->normalizePayload($merchantId, $data);
        $this->assertUniqueCode($merchantId, $payload['code']);

        $userId = Auth::guard('merchant')->id() ?? Auth::id();
        $payload['merchant_id'] = $merchantId;
        $payload['created_by'] = $userId;
        $payload['updated_by'] = $userId;

        return SalesDiscount::query()->create($payload);
    }

    public function update(int $id, array $data): SalesDiscount
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $discount = SalesDiscount::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $merged = array_merge([
            'code' => $discount->code,
            'name' => $discount->name,
            'description' => $discount->description,
            'scope' => $discount->scope->value,
            'discount_type' => $discount->discount_type->value,
            'discount_value' => (float) $discount->discount_value,
            'max_discount_amount' => $discount->max_discount_amount !== null ? (float) $discount->max_discount_amount : null,
            'min_order_amount' => $discount->min_order_amount !== null ? (float) $discount->min_order_amount : null,
            'requires_pin' => (bool) $discount->requires_pin,
            'requires_reason' => (bool) $discount->requires_reason,
            'branch_ids' => $discount->branch_ids,
            'order_types' => $discount->order_types,
            'is_active' => (bool) $discount->is_active,
            'sort_order' => (int) $discount->sort_order,
        ], $data);

        $payload = $this->normalizePayload($merchantId, $merged);
        $this->assertUniqueCode($merchantId, $payload['code'], (int) $discount->id);

        $payload['updated_by'] = Auth::guard('merchant')->id() ?? Auth::id();
        $discount->update($payload);

        return $discount->fresh();
    }

    public function destroy(int $id): void
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $discount = SalesDiscount::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $discount->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizePayload(int $merchantId, array $data): array
    {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $discountType = (string) ($data['discount_type'] ?? SalesDiscountType::Percentage->value);
        $discountValue = round(max(0.0, (float) ($data['discount_value'] ?? 0)), 2);

        if ($discountType === SalesDiscountType::Percentage->value && $discountValue > 100.0) {
            throw ValidationException::withMessages([
                'discount_value' => 'Persentase diskon tidak boleh melebihi 100%.',
            ]);
        }

        $branchIds = null;
        if (! empty($data['branch_ids']) && is_array($data['branch_ids'])) {
            $cleanBranchIds = array_values(array_unique(array_filter(array_map('intval', $data['branch_ids']), fn (int $id) => $id > 0)));
            if (! empty($cleanBranchIds)) {
                $validCount = DB::table('branches')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at')
                    ->whereIn('id', $cleanBranchIds)
                    ->count();

                if ($validCount !== count($cleanBranchIds)) {
                    throw ValidationException::withMessages([
                        'branch_ids' => 'Salah satu cabang yang dipilih tidak valid atau bukan milik merchant ini.',
                    ]);
                }
                $branchIds = $cleanBranchIds;
            }
        }

        $orderTypes = null;
        if (! empty($data['order_types']) && is_array($data['order_types'])) {
            $cleanTypes = array_values(array_unique(array_filter(array_map('strval', $data['order_types']), fn (string $t) => $t !== '')));
            $orderTypes = ! empty($cleanTypes) ? $cleanTypes : null;
        }

        $maxCap = isset($data['max_discount_amount']) && $data['max_discount_amount'] !== ''
            ? round(max(0.0, (float) $data['max_discount_amount']), 2)
            : null;
        if ($discountType !== SalesDiscountType::Percentage->value) {
            $maxCap = null;
        }

        $minOrder = isset($data['min_order_amount']) && $data['min_order_amount'] !== ''
            ? round(max(0.0, (float) $data['min_order_amount']), 2)
            : null;

        return [
            'code' => $code,
            'name' => trim((string) ($data['name'] ?? '')),
            'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                ? trim((string) $data['description'])
                : null,
            'scope' => (string) ($data['scope'] ?? 'both'),
            'discount_type' => $discountType,
            'discount_value' => $discountValue,
            'max_discount_amount' => $maxCap,
            'min_order_amount' => $minOrder,
            'requires_pin' => (bool) ($data['requires_pin'] ?? false),
            'requires_reason' => (bool) ($data['requires_reason'] ?? false),
            'branch_ids' => $branchIds,
            'order_types' => $orderTypes,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ];
    }

    private function assertUniqueCode(int $merchantId, string $code, ?int $ignoreId = null): void
    {
        $query = SalesDiscount::query()
            ->where('merchant_id', $merchantId)
            ->whereRaw('UPPER(code) = ?', [$code]);

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'code' => "Kode diskon '{$code}' sudah digunakan pada merchant ini.",
            ]);
        }
    }
}
