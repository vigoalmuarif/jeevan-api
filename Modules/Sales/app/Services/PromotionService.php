<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Sales\Enums\PromotionStackingMode;
use Modules\Sales\Enums\PromotionTriggerMode;
use Modules\Sales\Enums\PromotionType;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Models\Promotion;
use Modules\Sales\Models\PromotionScope;
use Modules\Sales\Models\PromotionTarget;

class PromotionService
{
    public function list(array $params = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $filter = is_array($params['filter'] ?? null) ? $params['filter'] : [];
        $search = trim((string) ($filter['search'] ?? $params['search'] ?? ''));
        $promoType = (string) ($filter['promo_type'] ?? $params['promo_type'] ?? '');
        $triggerMode = (string) ($filter['trigger_mode'] ?? $params['trigger_mode'] ?? '');
        $isActive = $filter['is_active'] ?? $params['is_active'] ?? null;
        $scheduleStatus = (string) ($filter['schedule_status'] ?? $params['schedule_status'] ?? '');

        $query = Promotion::query()
            ->where('merchant_id', $merchantId)
            ->with(['scopes', 'targets']);

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(code) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$like]);
            });
        }

        if ($promoType !== '' && PromotionType::tryFrom($promoType) !== null) {
            $query->where('promo_type', $promoType);
        }

        if ($triggerMode !== '' && PromotionTriggerMode::tryFrom($triggerMode) !== null) {
            $query->where('trigger_mode', $triggerMode);
        } else {
            // Default halaman Promo Otomatis hanya menampilkan promo otomatis (bukan promo internal milik Voucher).
            $query->where('trigger_mode', PromotionTriggerMode::Automatic->value);
        }

        if ($isActive !== null && $isActive !== '') {
            $boolVal = filter_var($isActive, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($boolVal !== null) {
                $query->where('is_active', $boolVal);
            }
        }

        $nowUtc = now()->utc();
        if ($scheduleStatus === 'running') {
            $query->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $nowUtc))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $nowUtc));
        } elseif ($scheduleStatus === 'scheduled') {
            $query->whereNotNull('starts_at')->where('starts_at', '>', $nowUtc);
        } elseif ($scheduleStatus === 'expired') {
            $query->whereNotNull('ends_at')->where('ends_at', '<', $nowUtc);
        }

        $sortParam = (string) ($params['sort'] ?? '-priority');
        $direction = str_starts_with($sortParam, '-') ? 'desc' : 'asc';
        $column = ltrim($sortParam, '-');
        $allowedSorts = ['code', 'name', 'promo_type', 'priority', 'used_count', 'starts_at', 'ends_at', 'is_active', 'created_at'];

        if (in_array($column, $allowedSorts, true)) {
            $query->orderBy($column, $direction)->orderByDesc('id');
        } else {
            $query->orderByDesc('priority')->orderByDesc('id');
        }

        $perPage = min(max((int) ($params['per_page'] ?? 15), 1), 100);
        $paginator = $query->paginate($perPage);
        $this->hydrateTargetNames($merchantId, $paginator->getCollection());

        return $paginator;
    }

    /**
     * Opsi ringan untuk Form Builder Promo (hanya cabang & daftar harga;
     * produk/kategori/brand dimuat secara lazy via searchTargets agar optimal untuk ribuan SKU).
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $branches = Schema::hasTable('branches')
            ? DB::table('branches')
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name])
                ->all()
            : [];

        $priceLists = Schema::hasTable('price_lists')
            ? DB::table('price_lists')
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'code' => $r->code, 'name' => (string) $r->name])
                ->all()
            : [];

        return [
            'branches' => $branches,
            'price_lists' => $priceLists,
        ];
    }

    /**
     * Pencarian lazy server-side untuk target promo (mendukung ribuan produk/kategori/brand tanpa N+1).
     *
     * @return array<int, array{id: int, name: string, subtitle: ?string}>
     */
    public function searchTargets(string $type, string $search = '', int $limit = 20): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $cleanSearch = trim($search);
        $safeLimit = min(max($limit, 1), 50);

        if ($type === 'category') {
            if (! Schema::hasTable('categories')) {
                return [];
            }
            $query = DB::table('categories')
                ->where(function ($q) use ($merchantId) {
                    $q->where('merchant_id', $merchantId)
                        ->orWhereNull('merchant_id');
                });
            if (Schema::hasColumn('categories', 'is_active')) {
                $query->where('is_active', true);
            }
            if (Schema::hasColumn('categories', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $hasCode = Schema::hasColumn('categories', 'code');
            if ($cleanSearch !== '') {
                $like = '%'.mb_strtolower($cleanSearch).'%';
                $query->where(function ($q) use ($like, $hasCode) {
                    $q->whereRaw('LOWER(name) LIKE ?', [$like]);
                    if ($hasCode) {
                        $q->orWhereRaw('LOWER(COALESCE(code, \'\')) LIKE ?', [$like]);
                    }
                });
            }

            $columns = $hasCode ? ['id', 'name', 'code'] : ['id', 'name'];

            return $query
                ->orderBy('name')
                ->limit($safeLimit)
                ->get($columns)
                ->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'name' => (string) $r->name,
                    'subtitle' => ($hasCode && trim((string) ($r->code ?? '')) !== '') ? (string) $r->code : null,
                ])
                ->all();
        }

        if ($type === 'brand') {
            if (! Schema::hasTable('brands')) {
                return [];
            }
            $query = DB::table('brands')
                ->where(function ($q) use ($merchantId) {
                    $q->where('merchant_id', $merchantId)
                        ->orWhereNull('merchant_id');
                });
            if (Schema::hasColumn('brands', 'is_active')) {
                $query->where('is_active', true);
            }
            if (Schema::hasColumn('brands', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            if ($cleanSearch !== '') {
                $like = '%'.mb_strtolower($cleanSearch).'%';
                $query->whereRaw('LOWER(name) LIKE ?', [$like]);
            }

            return $query
                ->orderBy('name')
                ->limit($safeLimit)
                ->get(['id', 'name'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name, 'subtitle' => null])
                ->all();
        }

        if ($type === 'product') {
            if (! Schema::hasTable('products')) {
                return [];
            }
            $query = DB::table('products')
                ->where('products.merchant_id', $merchantId)
                ->where('products.can_be_sold', true)
                ->where('products.is_active', true);

            if (Schema::hasColumn('products', 'deleted_at')) {
                $query->whereNull('products.deleted_at');
            }

            if ($cleanSearch !== '') {
                $like = '%'.mb_strtolower($cleanSearch).'%';
                $hasVariants = Schema::hasTable('product_variants');
                $query->where(function ($q) use ($like, $merchantId, $hasVariants) {
                    $q->whereRaw('LOWER(products.name) LIKE ?', [$like]);
                    if ($hasVariants) {
                        $q->orWhereExists(function ($sub) use ($like, $merchantId) {
                            $sub->select(DB::raw(1))
                                ->from('product_variants')
                                ->whereColumn('product_variants.product_id', 'products.id')
                                ->where('product_variants.merchant_id', $merchantId)
                                ->whereRaw('LOWER(COALESCE(product_variants.sku, \'\')) LIKE ?', [$like]);
                        });
                    }
                });
            }

            $rows = $query
                ->orderBy('products.name')
                ->limit($safeLimit)
                ->get(['products.id', 'products.name']);

            $productIds = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
            $skuByProduct = [];
            if (! empty($productIds) && Schema::hasTable('product_variants')) {
                $variantRows = DB::table('product_variants')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('product_id', $productIds)
                    ->whereNotNull('sku')
                    ->orderBy('id')
                    ->get(['product_id', 'sku']);
                foreach ($variantRows as $vr) {
                    $pid = (int) $vr->product_id;
                    if (! isset($skuByProduct[$pid]) && trim((string) $vr->sku) !== '') {
                        $skuByProduct[$pid] = (string) $vr->sku;
                    }
                }
            }

            return $rows->map(fn ($r) => [
                'id' => (int) $r->id,
                'name' => (string) $r->name,
                'subtitle' => $skuByProduct[(int) $r->id] ?? null,
            ])->all();
        }

        return [];
    }

    public function show(int $id): Promotion
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $promo = Promotion::query()
            ->where('merchant_id', $merchantId)
            ->with(['scopes', 'targets'])
            ->findOrFail($id);

        $this->hydrateTargetNames($merchantId, collect([$promo]));

        return $promo;
    }

    public function create(array $data): Promotion
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $normalized = $this->normalizeAndValidate($merchantId, $data);
        $this->assertUniqueCode($merchantId, $normalized['header']['code']);

        $userId = Auth::guard('merchant')->id() ?? Auth::id();
        $normalized['header']['merchant_id'] = $merchantId;
        $normalized['header']['created_by'] = $userId;
        $normalized['header']['updated_by'] = $userId;

        return DB::transaction(function () use ($merchantId, $normalized) {
            $promo = Promotion::query()->create($normalized['header']);
            $this->syncScopesAndTargets($merchantId, (int) $promo->id, $normalized['scopes'], $normalized['targets']);

            $loaded = $promo->load(['scopes', 'targets']);
            $this->hydrateTargetNames($merchantId, collect([$loaded]));

            return $loaded;
        });
    }

    public function update(int $id, array $data): Promotion
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $promo = Promotion::query()
            ->where('merchant_id', $merchantId)
            ->with(['scopes', 'targets'])
            ->findOrFail($id);

        $merged = array_merge([
            'code' => $promo->code,
            'name' => $promo->name,
            'description' => $promo->description,
            'promo_type' => $promo->promo_type->value,
            'trigger_mode' => $promo->trigger_mode->value,
            'discount_type' => $promo->discount_type?->value,
            'discount_value' => (float) $promo->discount_value,
            'max_discount_amount' => $promo->max_discount_amount !== null ? (float) $promo->max_discount_amount : null,
            'min_order_amount' => $promo->min_order_amount !== null ? (float) $promo->min_order_amount : null,
            'min_order_qty' => $promo->min_order_qty !== null ? (float) $promo->min_order_qty : null,
            'rules' => $promo->rules,
            'priority' => (int) $promo->priority,
            'stacking_mode' => $promo->stacking_mode->value,
            'allow_manual_discount_stacking' => (bool) $promo->allow_manual_discount_stacking,
            'starts_at' => $promo->starts_at?->toIso8601String(),
            'ends_at' => $promo->ends_at?->toIso8601String(),
            'active_days' => $promo->active_days,
            'active_time_start' => $promo->active_time_start,
            'active_time_end' => $promo->active_time_end,
            'max_uses_total' => $promo->max_uses_total,
            'max_uses_per_customer' => $promo->max_uses_per_customer,
            'is_active' => (bool) $promo->is_active,
            'scopes' => $promo->scopes->map(fn (PromotionScope $s) => [
                'scope_type' => $s->scope_type,
                'scope_value' => $s->scope_value,
                'mode' => $s->mode,
            ])->all(),
            'targets' => $promo->targets->map(fn (PromotionTarget $t) => [
                'role' => $t->role,
                'target_type' => $t->target_type,
                'target_id' => $t->target_id,
            ])->all(),
        ], $data);

        $normalized = $this->normalizeAndValidate($merchantId, $merged);
        $this->assertUniqueCode($merchantId, $normalized['header']['code'], (int) $promo->id);

        $normalized['header']['updated_by'] = Auth::guard('merchant')->id() ?? Auth::id();

        return DB::transaction(function () use ($merchantId, $promo, $normalized, $data) {
            $promo->update($normalized['header']);
            if (array_key_exists('scopes', $data) || array_key_exists('targets', $data)) {
                $this->syncScopesAndTargets(
                    $merchantId,
                    (int) $promo->id,
                    array_key_exists('scopes', $data) ? $normalized['scopes'] : null,
                    array_key_exists('targets', $data) ? $normalized['targets'] : null,
                );
            }

            $fresh = $promo->fresh(['scopes', 'targets']);
            if ($fresh) {
                $this->hydrateTargetNames($merchantId, collect([$fresh]));
            }

            return $fresh;
        });
    }

    public function destroy(int $id): void
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $promo = Promotion::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $promo->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{header: array<string, mixed>, scopes: array<int, array<string, mixed>>, targets: array<int, array<string, mixed>>}
     */
    private function normalizeAndValidate(int $merchantId, array $data): array
    {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $promoType = PromotionType::from((string) $data['promo_type']);
        $triggerMode = PromotionTriggerMode::tryFrom((string) ($data['trigger_mode'] ?? 'automatic')) ?? PromotionTriggerMode::Automatic;
        $stackingMode = PromotionStackingMode::tryFrom((string) ($data['stacking_mode'] ?? 'exclusive')) ?? PromotionStackingMode::Exclusive;

        $discountType = null;
        $discountValue = 0.0;
        $rules = is_array($data['rules'] ?? null) ? $data['rules'] : [];

        if ($promoType === PromotionType::ItemDiscount || $promoType === PromotionType::OrderDiscount) {
            $discountType = (string) ($data['discount_type'] ?? SalesDiscountType::Percentage->value);
            if (! in_array($discountType, [SalesDiscountType::Percentage->value, SalesDiscountType::Fixed->value], true)) {
                throw ValidationException::withMessages([
                    'discount_type' => 'Tipe potongan promo wajib persentase atau nominal.',
                ]);
            }
            $discountValue = round(max(0.0, (float) ($data['discount_value'] ?? 0)), 2);
            if ($discountValue <= 0.0) {
                throw ValidationException::withMessages([
                    'discount_value' => 'Nilai potongan promo harus lebih dari nol.',
                ]);
            }
            if ($discountType === SalesDiscountType::Percentage->value && $discountValue > 100.0) {
                throw ValidationException::withMessages([
                    'discount_value' => 'Persentase potongan promo tidak boleh melebihi 100%.',
                ]);
            }
            $rules = null;
        } elseif ($promoType === PromotionType::Bxgy) {
            $buyQty = (int) ($rules['buy_qty'] ?? 0);
            $getQty = (int) ($rules['get_qty'] ?? 0);
            $getPercent = round(max(0.0, min(100.0, (float) ($rules['get_discount_percent'] ?? 100.0))), 2);
            $maxCycles = isset($rules['max_cycles']) && $rules['max_cycles'] !== '' && (int) $rules['max_cycles'] > 0
                ? (int) $rules['max_cycles']
                : null;

            if ($buyQty < 1 || $getQty < 1 || $getPercent <= 0.0) {
                throw ValidationException::withMessages([
                    'rules' => 'Promo Buy X Get Y wajib mengisi minimal Beli (X >= 1), Gratis/Diskon (Y >= 1), dan persentase diskon > 0%.',
                ]);
            }
            $rules = [
                'buy_qty' => $buyQty,
                'get_qty' => $getQty,
                'get_discount_percent' => $getPercent,
                'max_cycles' => $maxCycles,
            ];
        } elseif ($promoType === PromotionType::MixMatch) {
            $bundleQty = (int) ($rules['bundle_qty'] ?? 0);
            $bundlePrice = round((float) ($rules['bundle_price'] ?? -1), 2);
            $maxCycles = isset($rules['max_cycles']) && $rules['max_cycles'] !== '' && (int) $rules['max_cycles'] > 0
                ? (int) $rules['max_cycles']
                : null;

            if ($bundleQty < 2 || $bundlePrice < 0.0) {
                throw ValidationException::withMessages([
                    'rules' => 'Promo Mix & Match wajib mengisi minimal jumlah item (>= 2) dan harga paket (>= 0).',
                ]);
            }
            $rules = [
                'bundle_qty' => $bundleQty,
                'bundle_price' => $bundlePrice,
                'max_cycles' => $maxCycles,
            ];
        }

        $merchantTz = $this->resolveMerchantTimezone($merchantId);
        $startsAt = $this->parseScheduleDateTime($data['starts_at'] ?? null, $merchantTz);
        $endsAt = $this->parseScheduleDateTime($data['ends_at'] ?? null, $merchantTz);
        if ($startsAt !== null && $endsAt !== null && $endsAt->lt($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => 'Tanggal berakhir promo tidak boleh lebih awal dari tanggal mulai.',
            ]);
        }

        $activeDays = null;
        if (! empty($data['active_days']) && is_array($data['active_days'])) {
            $cleanDays = array_values(array_unique(array_filter(
                array_map('intval', $data['active_days']),
                fn (int $d) => $d >= 1 && $d <= 7,
            )));
            sort($cleanDays);
            $activeDays = ! empty($cleanDays) ? $cleanDays : null;
        }

        $timeStart = isset($data['active_time_start']) && trim((string) $data['active_time_start']) !== ''
            ? trim((string) $data['active_time_start'])
            : null;
        $timeEnd = isset($data['active_time_end']) && trim((string) $data['active_time_end']) !== ''
            ? trim((string) $data['active_time_end'])
            : null;
        if (($timeStart !== null) !== ($timeEnd !== null)) {
            throw ValidationException::withMessages([
                'active_time_start' => 'Jam mulai dan jam selesai Happy Hour harus diisi keduanya atau dikosongkan keduanya.',
            ]);
        }

        $scopes = $this->normalizeAndValidateScopes($merchantId, is_array($data['scopes'] ?? null) ? $data['scopes'] : []);
        $targets = $this->normalizeAndValidateTargets($merchantId, is_array($data['targets'] ?? null) ? $data['targets'] : []);

        return [
            'header' => [
                'code' => $code,
                'name' => trim((string) ($data['name'] ?? '')),
                'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : null,
                'promo_type' => $promoType->value,
                'trigger_mode' => $triggerMode->value,
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'max_discount_amount' => isset($data['max_discount_amount']) && $data['max_discount_amount'] !== '' && (float) $data['max_discount_amount'] > 0
                    ? round((float) $data['max_discount_amount'], 2)
                    : null,
                'min_order_amount' => isset($data['min_order_amount']) && $data['min_order_amount'] !== '' && (float) $data['min_order_amount'] > 0
                    ? round((float) $data['min_order_amount'], 2)
                    : null,
                'min_order_qty' => isset($data['min_order_qty']) && $data['min_order_qty'] !== '' && (float) $data['min_order_qty'] > 0
                    ? round((float) $data['min_order_qty'], 4)
                    : null,
                'rules' => $rules,
                'priority' => (int) ($data['priority'] ?? 10),
                'stacking_mode' => $stackingMode->value,
                'allow_manual_discount_stacking' => array_key_exists('allow_manual_discount_stacking', $data)
                    ? (bool) $data['allow_manual_discount_stacking']
                    : true,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'active_days' => $activeDays,
                'active_time_start' => $timeStart,
                'active_time_end' => $timeEnd,
                'max_uses_total' => isset($data['max_uses_total']) && $data['max_uses_total'] !== '' && (int) $data['max_uses_total'] > 0
                    ? (int) $data['max_uses_total']
                    : null,
                'max_uses_per_customer' => isset($data['max_uses_per_customer']) && $data['max_uses_per_customer'] !== '' && (int) $data['max_uses_per_customer'] > 0
                    ? (int) $data['max_uses_per_customer']
                    : null,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            ],
            'scopes' => $scopes,
            'targets' => $targets,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawScopes
     * @return array<int, array{scope_type: string, scope_value: string, mode: string}>
     */
    private function normalizeAndValidateScopes(int $merchantId, array $rawScopes): array
    {
        $branchIds = [];
        $priceListIds = [];
        $clean = [];
        $seen = [];

        foreach ($rawScopes as $row) {
            if (! is_array($row)) {
                continue;
            }
            $type = (string) ($row['scope_type'] ?? '');
            $val = trim((string) ($row['scope_value'] ?? ''));
            $mode = (string) ($row['mode'] ?? 'include');
            if ($type === '' || $val === '' || ! in_array($type, ['branch', 'order_type', 'price_list'], true)) {
                continue;
            }
            $mode = $mode === 'exclude' ? 'exclude' : 'include';
            $dedupKey = "{$type}:{$val}:{$mode}";
            if (isset($seen[$dedupKey])) {
                continue;
            }
            $seen[$dedupKey] = true;

            if ($type === 'branch') {
                $branchIds[] = (int) $val;
            } elseif ($type === 'price_list') {
                $priceListIds[] = (int) $val;
            }

            $clean[] = [
                'scope_type' => $type,
                'scope_value' => $val,
                'mode' => $mode,
            ];
        }

        $branchIds = array_values(array_unique(array_filter($branchIds, fn (int $id) => $id > 0)));
        if (! empty($branchIds) && Schema::hasTable('branches')) {
            $valid = DB::table('branches')
                ->where('merchant_id', $merchantId)
                ->whereNull('deleted_at')
                ->whereIn('id', $branchIds)
                ->count();
            if ($valid !== count($branchIds)) {
                throw ValidationException::withMessages([
                    'scopes' => 'Salah satu cabang pada cakupan promo tidak valid atau bukan milik merchant ini.',
                ]);
            }
        }

        $priceListIds = array_values(array_unique(array_filter($priceListIds, fn (int $id) => $id > 0)));
        if (! empty($priceListIds) && Schema::hasTable('price_lists')) {
            $valid = DB::table('price_lists')
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $priceListIds)
                ->count();
            if ($valid !== count($priceListIds)) {
                throw ValidationException::withMessages([
                    'scopes' => 'Salah satu Daftar Harga pada cakupan promo tidak valid atau bukan milik merchant ini.',
                ]);
            }
        }

        return $clean;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawTargets
     * @return array<int, array{role: string, target_type: string, target_id: ?int}>
     */
    private function normalizeAndValidateTargets(int $merchantId, array $rawTargets): array
    {
        $idsByTable = [
            'products' => [],
            'product_variants' => [],
            'categories' => [],
            'brands' => [],
        ];
        $clean = [];
        $seen = [];

        foreach ($rawTargets as $row) {
            if (! is_array($row)) {
                continue;
            }
            $role = (string) ($row['role'] ?? 'buy_condition') === 'get_reward' ? 'get_reward' : 'buy_condition';
            $type = (string) ($row['target_type'] ?? '');
            if (! in_array($type, ['all', 'product', 'product_variant', 'category', 'brand'], true)) {
                continue;
            }
            $targetId = $type === 'all' ? null : (int) ($row['target_id'] ?? 0);
            if ($type !== 'all' && $targetId <= 0) {
                continue;
            }
            $dedupKey = "{$role}:{$type}:".($targetId ?? 'all');
            if (isset($seen[$dedupKey])) {
                continue;
            }
            $seen[$dedupKey] = true;

            match ($type) {
                'product' => $idsByTable['products'][] = $targetId,
                'product_variant' => $idsByTable['product_variants'][] = $targetId,
                'category' => $idsByTable['categories'][] = $targetId,
                'brand' => $idsByTable['brands'][] = $targetId,
                default => null,
            };

            $clean[] = [
                'role' => $role,
                'target_type' => $type,
                'target_id' => $targetId,
            ];
        }

        foreach ($idsByTable as $table => $ids) {
            $unique = array_values(array_unique(array_filter($ids)));
            if (empty($unique) || ! Schema::hasTable($table)) {
                continue;
            }
            $q = DB::table($table)->whereIn('id', $unique);
            if (in_array($table, ['categories', 'brands'], true)) {
                $q->where(function ($sub) use ($merchantId) {
                    $sub->where('merchant_id', $merchantId)
                        ->orWhereNull('merchant_id');
                });
            } else {
                $q->where('merchant_id', $merchantId);
            }
            if (Schema::hasColumn($table, 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            if ($q->count() !== count($unique)) {
                throw ValidationException::withMessages([
                    'targets' => 'Salah satu target produk/kategori/brand tidak valid atau bukan milik merchant ini.',
                ]);
            }
        }

        return $clean;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $scopes
     * @param  array<int, array<string, mixed>>|null  $targets
     */
    private function syncScopesAndTargets(int $merchantId, int $promotionId, ?array $scopes, ?array $targets): void
    {
        $now = now();

        if ($scopes !== null) {
            PromotionScope::query()
                ->where('merchant_id', $merchantId)
                ->where('promotion_id', $promotionId)
                ->delete();

            if (! empty($scopes)) {
                $rows = array_map(fn (array $s) => [
                    'merchant_id' => $merchantId,
                    'promotion_id' => $promotionId,
                    'scope_type' => $s['scope_type'],
                    'scope_value' => $s['scope_value'],
                    'mode' => $s['mode'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $scopes);
                PromotionScope::query()->insert($rows);
            }
        }

        if ($targets !== null) {
            PromotionTarget::query()
                ->where('merchant_id', $merchantId)
                ->where('promotion_id', $promotionId)
                ->delete();

            if (! empty($targets)) {
                $rows = array_map(fn (array $t) => [
                    'merchant_id' => $merchantId,
                    'promotion_id' => $promotionId,
                    'role' => $t['role'],
                    'target_type' => $t['target_type'],
                    'target_id' => $t['target_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $targets);
                PromotionTarget::query()->insert($rows);
            }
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

    private function parseScheduleDateTime(mixed $raw, string $merchantTimezone): ?Carbon
    {
        if ($raw === null) {
            return null;
        }
        $str = trim((string) $raw);
        if ($str === '') {
            return null;
        }

        // Jika string belum memiliki offset timezone (mis. "2026-12-25T00:00:00" dari DatePicker),
        // tafsirkan dalam timezone merchant agar promo mulai tepat pukul 00:00 waktu lokal merchant.
        $hasExplicitOffset = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $str);

        return $hasExplicitOffset
            ? Carbon::parse($str)->utc()
            : Carbon::parse($str, $merchantTimezone)->utc();
    }

    private function assertUniqueCode(int $merchantId, string $code, ?int $ignoreId = null): void
    {
        $query = Promotion::query()
            ->where('merchant_id', $merchantId)
            ->whereRaw('UPPER(code) = ?', [$code]);

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'code' => "Kode promo '{$code}' sudah digunakan pada merchant ini.",
            ]);
        }
    }

    /**
     * Batch-hydrate nama target (produk, kategori, brand) pada koleksi promo agar edit form
     * langsung menampilkan label terpilih tanpa fetch seluruh katalog (ZERO N+1).
     *
     * @param  Collection<int, Promotion>  $promotions
     */
    private function hydrateTargetNames(int $merchantId, Collection $promotions): void
    {
        $idsByType = [
            'product' => [],
            'category' => [],
            'brand' => [],
        ];

        foreach ($promotions as $promo) {
            if (! $promo->relationLoaded('targets')) {
                continue;
            }
            foreach ($promo->targets as $t) {
                $type = (string) $t->target_type;
                if (isset($idsByType[$type]) && $t->target_id !== null) {
                    $idsByType[$type][] = (int) $t->target_id;
                }
            }
        }

        $nameMaps = ['product' => [], 'category' => [], 'brand' => []];
        $tableMap = ['product' => 'products', 'category' => 'categories', 'brand' => 'brands'];

        foreach ($tableMap as $type => $table) {
            $ids = array_values(array_unique($idsByType[$type]));
            if (empty($ids) || ! Schema::hasTable($table)) {
                continue;
            }
            $q = DB::table($table)->whereIn('id', $ids);
            if (in_array($table, ['categories', 'brands'], true)) {
                $q->where(function ($sub) use ($merchantId) {
                    $sub->where('merchant_id', $merchantId)
                        ->orWhereNull('merchant_id');
                });
            } else {
                $q->where('merchant_id', $merchantId);
            }
            $nameMaps[$type] = $q
                ->pluck('name', 'id')
                ->map(fn ($name) => (string) $name)
                ->all();
        }

        foreach ($promotions as $promo) {
            if (! $promo->relationLoaded('targets')) {
                continue;
            }
            foreach ($promo->targets as $t) {
                $type = (string) $t->target_type;
                $tid = $t->target_id !== null ? (int) $t->target_id : null;
                $t->setAttribute('target_name', ($tid !== null && isset($nameMaps[$type][$tid])) ? $nameMaps[$type][$tid] : null);
            }
        }
    }
}
