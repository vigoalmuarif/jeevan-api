<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Sales\Enums\PromotionTriggerMode;
use Modules\Sales\Enums\PromotionType;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\VoucherCodeStatus;
use Modules\Sales\Enums\VoucherCodeType;
use Modules\Sales\Models\Voucher;
use Modules\Sales\Models\VoucherCode;

class VoucherService
{
    private const SAFE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly PromotionService $promotionService,
    ) {}

    public function list(array $params = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $filter = is_array($params['filter'] ?? null) ? $params['filter'] : [];
        $search = trim((string) ($filter['search'] ?? $params['search'] ?? ''));
        $codeType = (string) ($filter['code_type'] ?? $params['code_type'] ?? '');
        $isActive = $filter['is_active'] ?? $params['is_active'] ?? null;
        $scheduleStatus = (string) ($filter['schedule_status'] ?? $params['schedule_status'] ?? '');

        $query = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->with(['promotion.scopes', 'promotion.targets'])
            ->withCount([
                'codes as total_codes_count',
                'codes as available_codes_count' => fn ($q) => $q->where('status', VoucherCodeStatus::Available->value),
                'codes as redeemed_codes_count' => fn ($q) => $q->where('status', VoucherCodeStatus::Redeemed->value),
            ]);

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(public_code, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(code_prefix, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$like]);
            });
        }

        if ($codeType !== '' && VoucherCodeType::tryFrom($codeType) !== null) {
            $query->where('code_type', $codeType);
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

        $sortParam = (string) ($params['sort'] ?? '-created_at');
        $direction = str_starts_with($sortParam, '-') ? 'desc' : 'asc';
        $column = ltrim($sortParam, '-');
        $allowedSorts = ['name', 'code_type', 'public_code', 'used_count', 'starts_at', 'ends_at', 'is_active', 'created_at'];

        if (in_array($column, $allowedSorts, true)) {
            $query->orderBy($column, $direction)->orderByDesc('id');
        } else {
            $query->orderByDesc('id');
        }

        $perPage = min(max((int) ($params['per_page'] ?? 15), 1), 100);
        $paginator = $query->paginate($perPage);
        $this->hydrateVoucherTargetNames($merchantId, $paginator->getCollection());

        return $paginator;
    }

    public function show(int $id): Voucher
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $voucher = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->with(['promotion.scopes', 'promotion.targets'])
            ->withCount([
                'codes as total_codes_count',
                'codes as available_codes_count' => fn ($q) => $q->where('status', VoucherCodeStatus::Available->value),
                'codes as redeemed_codes_count' => fn ($q) => $q->where('status', VoucherCodeStatus::Redeemed->value),
            ])
            ->findOrFail($id);

        $this->hydrateVoucherTargetNames($merchantId, collect([$voucher]));

        return $voucher;
    }

    public function create(array $data): Voucher
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $merchantTz = $this->resolveMerchantTimezone($merchantId);
        $codeType = VoucherCodeType::from((string) ($data['code_type'] ?? VoucherCodeType::PublicSingle->value));
        $publicCode = null;
        $codePrefix = null;
        $generateCount = 0;

        if ($codeType === VoucherCodeType::PublicSingle) {
            $publicCode = strtoupper(trim((string) ($data['public_code'] ?? '')));
            if ($publicCode === '') {
                throw ValidationException::withMessages([
                    'public_code' => 'Kode voucher umum wajib diisi.',
                ]);
            }
            $this->assertCodeAvailable($merchantId, $publicCode);
        } else {
            $codePrefix = strtoupper(trim((string) ($data['code_prefix'] ?? 'VCR')));
            $codePrefix = preg_replace('/[^A-Z0-9_-]/', '', $codePrefix) ?: 'VCR';
            $generateCount = max(1, min(1000, (int) ($data['generate_count'] ?? 10)));
        }

        $startsAt = $this->parseScheduleDateTime($data['starts_at'] ?? null, $merchantTz);
        $endsAt = $this->parseScheduleDateTime($data['ends_at'] ?? null, $merchantTz);
        if ($startsAt !== null && $endsAt !== null && $endsAt->lt($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => 'Tanggal berakhir voucher tidak boleh lebih awal dari tanggal mulai.',
            ]);
        }

        $promoType = (string) ($data['promo_type'] ?? PromotionType::OrderDiscount->value);
        if (! in_array($promoType, [PromotionType::OrderDiscount->value, PromotionType::ItemDiscount->value], true)) {
            throw ValidationException::withMessages([
                'promo_type' => 'Tipe potongan voucher hanya mendukung Diskon Nota atau Diskon Produk.',
            ]);
        }

        $userId = Auth::guard('merchant')->id() ?? Auth::id();

        return DB::transaction(function () use (
            $merchantId,
            $data,
            $codeType,
            $publicCode,
            $codePrefix,
            $generateCount,
            $startsAt,
            $endsAt,
            $promoType,
            $userId
        ) {
            $internalPromoCode = 'VCH-'.strtoupper(Str::random(10));
            $promo = $this->promotionService->create([
                'code' => $internalPromoCode,
                'name' => trim((string) $data['name']),
                'description' => $data['description'] ?? null,
                'promo_type' => $promoType,
                'trigger_mode' => PromotionTriggerMode::VoucherOnly->value,
                'discount_type' => (string) ($data['discount_type'] ?? SalesDiscountType::Percentage->value),
                'discount_value' => (float) ($data['discount_value'] ?? 0),
                'max_discount_amount' => $data['max_discount_amount'] ?? null,
                'min_order_amount' => $data['min_order_amount'] ?? null,
                'min_order_qty' => $data['min_order_qty'] ?? null,
                'priority' => 10,
                'stacking_mode' => 'exclusive',
                'allow_manual_discount_stacking' => true,
                'starts_at' => $startsAt?->toIso8601String(),
                'ends_at' => $endsAt?->toIso8601String(),
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'scopes' => is_array($data['scopes'] ?? null) ? $data['scopes'] : [],
                'targets' => $promoType === PromotionType::ItemDiscount->value && is_array($data['targets'] ?? null)
                    ? $data['targets']
                    : [],
            ]);

            $totalQuota = isset($data['total_quota']) && $data['total_quota'] !== '' && (int) $data['total_quota'] > 0
                ? (int) $data['total_quota']
                : null;
            $perCustomerLimit = isset($data['per_customer_limit']) && $data['per_customer_limit'] !== '' && (int) $data['per_customer_limit'] > 0
                ? (int) $data['per_customer_limit']
                : null;

            $voucher = new Voucher([
                'promotion_id' => $promo->id,
                'name' => trim((string) $data['name']),
                'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : null,
                'code_type' => $codeType->value,
                'public_code' => $publicCode,
                'code_prefix' => $codePrefix,
                'total_quota' => $codeType === VoucherCodeType::UniqueBatch ? null : $totalQuota,
                'used_count' => 0,
                'per_customer_limit' => $perCustomerLimit,
                'allow_promo_stacking' => (bool) ($data['allow_promo_stacking'] ?? false),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            $voucher->merchant_id = $merchantId;
            $voucher->save();

            if ($codeType === VoucherCodeType::UniqueBatch && $generateCount > 0) {
                $this->generateBatchCodesInternal($merchantId, (int) $voucher->id, $codePrefix ?? 'VCR', $generateCount);
            }

            return $this->show((int) $voucher->id);
        });
    }

    public function update(int $id, array $data): Voucher
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $voucher = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->with(['promotion.scopes', 'promotion.targets'])
            ->findOrFail($id);

        $merchantTz = $this->resolveMerchantTimezone($merchantId);
        $publicCode = $voucher->public_code;

        if ($voucher->code_type === VoucherCodeType::PublicSingle && array_key_exists('public_code', $data)) {
            $nextCode = strtoupper(trim((string) ($data['public_code'] ?? '')));
            if ($nextCode === '') {
                throw ValidationException::withMessages([
                    'public_code' => 'Kode voucher umum wajib diisi.',
                ]);
            }
            if ($nextCode !== strtoupper((string) $voucher->public_code)) {
                $this->assertCodeAvailable($merchantId, $nextCode, (int) $voucher->id);
            }
            $publicCode = $nextCode;
        }

        $startsAt = array_key_exists('starts_at', $data)
            ? $this->parseScheduleDateTime($data['starts_at'], $merchantTz)
            : $voucher->starts_at;
        $endsAt = array_key_exists('ends_at', $data)
            ? $this->parseScheduleDateTime($data['ends_at'], $merchantTz)
            : $voucher->ends_at;

        if ($startsAt !== null && $endsAt !== null && $endsAt->lt($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => 'Tanggal berakhir voucher tidak boleh lebih awal dari tanggal mulai.',
            ]);
        }

        $nextName = array_key_exists('name', $data) ? trim((string) $data['name']) : (string) $voucher->name;
        $nextDescription = array_key_exists('description', $data)
            ? (trim((string) ($data['description'] ?? '')) !== '' ? trim((string) $data['description']) : null)
            : $voucher->description;
        $nextIsActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $voucher->is_active;
        $nextPromoType = (string) ($data['promo_type'] ?? $voucher->promotion?->promo_type?->value ?? PromotionType::OrderDiscount->value);

        if (! in_array($nextPromoType, [PromotionType::OrderDiscount->value, PromotionType::ItemDiscount->value], true)) {
            throw ValidationException::withMessages([
                'promo_type' => 'Tipe potongan voucher hanya mendukung Diskon Nota atau Diskon Produk.',
            ]);
        }

        $userId = Auth::guard('merchant')->id() ?? Auth::id();

        return DB::transaction(function () use (
            $voucher,
            $data,
            $publicCode,
            $startsAt,
            $endsAt,
            $nextName,
            $nextDescription,
            $nextIsActive,
            $nextPromoType,
            $userId
        ) {
            if ($voucher->promotion) {
                $promoPatch = [
                    'name' => $nextName,
                    'description' => $nextDescription,
                    'promo_type' => $nextPromoType,
                    'trigger_mode' => PromotionTriggerMode::VoucherOnly->value,
                    'starts_at' => $startsAt?->toIso8601String(),
                    'ends_at' => $endsAt?->toIso8601String(),
                    'is_active' => $nextIsActive,
                ];
                foreach (['discount_type', 'discount_value', 'max_discount_amount', 'min_order_amount', 'min_order_qty', 'scopes', 'targets'] as $k) {
                    if (array_key_exists($k, $data)) {
                        $promoPatch[$k] = $data[$k];
                    }
                }
                if ($nextPromoType === PromotionType::OrderDiscount->value) {
                    $promoPatch['targets'] = [];
                }
                $this->promotionService->update((int) $voucher->promotion_id, $promoPatch);
            }

            $totalQuota = array_key_exists('total_quota', $data)
                ? ($data['total_quota'] !== '' && $data['total_quota'] !== null && (int) $data['total_quota'] > 0 ? (int) $data['total_quota'] : null)
                : $voucher->total_quota;

            $perCustomerLimit = array_key_exists('per_customer_limit', $data)
                ? ($data['per_customer_limit'] !== '' && $data['per_customer_limit'] !== null && (int) $data['per_customer_limit'] > 0 ? (int) $data['per_customer_limit'] : null)
                : $voucher->per_customer_limit;

            $voucher->update([
                'name' => $nextName,
                'description' => $nextDescription,
                'public_code' => $voucher->code_type === VoucherCodeType::PublicSingle ? $publicCode : null,
                'total_quota' => $voucher->code_type === VoucherCodeType::UniqueBatch ? null : $totalQuota,
                'per_customer_limit' => $perCustomerLimit,
                'allow_promo_stacking' => array_key_exists('allow_promo_stacking', $data)
                    ? (bool) $data['allow_promo_stacking']
                    : (bool) $voucher->allow_promo_stacking,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'is_active' => $nextIsActive,
                'updated_by' => $userId,
            ]);

            return $this->show((int) $voucher->id);
        });
    }

    public function destroy(int $id): void
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $voucher = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        DB::transaction(function () use ($voucher) {
            $voucher->delete();
            if ($voucher->promotion_id) {
                $this->promotionService->destroy((int) $voucher->promotion_id);
            }
        });
    }

    public function listCodes(int $voucherId, array $params = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $voucher = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($voucherId);

        $search = trim((string) ($params['search'] ?? ''));
        $status = (string) ($params['status'] ?? '');

        $query = VoucherCode::query()
            ->where('merchant_id', $merchantId)
            ->where('voucher_id', $voucher->id);

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->whereRaw('LOWER(code) LIKE ?', [$like]);
        }

        if ($status !== '' && VoucherCodeStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        $perPage = min(max((int) ($params['per_page'] ?? 25), 1), 100);

        return $query->orderByDesc('id')->paginate($perPage);
    }

    /**
     * @return array{generated_count: int, total_codes_count: int}
     */
    public function generateCodes(int $voucherId, int $count, ?string $prefixOverride = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $voucher = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($voucherId);

        if ($voucher->code_type !== VoucherCodeType::UniqueBatch) {
            throw ValidationException::withMessages([
                'voucher' => 'Generate kode massal hanya tersedia untuk voucher bertipe Kode Unik Massal.',
            ]);
        }

        $safeCount = max(1, min(1000, $count));
        $prefix = $prefixOverride !== null && trim($prefixOverride) !== ''
            ? (preg_replace('/[^A-Z0-9_-]/', '', strtoupper(trim($prefixOverride))) ?: 'VCR')
            : ($voucher->code_prefix ?: 'VCR');

        $generated = DB::transaction(fn () => $this->generateBatchCodesInternal($merchantId, (int) $voucher->id, $prefix, $safeCount));

        $totalCodes = VoucherCode::query()
            ->where('merchant_id', $merchantId)
            ->where('voucher_id', $voucher->id)
            ->count();

        return [
            'generated_count' => $generated,
            'total_codes_count' => $totalCodes,
        ];
    }

    public function voidCode(int $voucherId, int $codeId): VoucherCode
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $voucher = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($voucherId);

        $code = VoucherCode::query()
            ->where('merchant_id', $merchantId)
            ->where('voucher_id', $voucher->id)
            ->findOrFail($codeId);

        if ($code->status === VoucherCodeStatus::Redeemed) {
            throw ValidationException::withMessages([
                'code' => 'Kode voucher yang sudah terpakai tidak dapat dinonaktifkan.',
            ]);
        }

        $code->update(['status' => VoucherCodeStatus::Voided->value]);

        return $code->fresh();
    }

    /**
     * Hasilkan isi CSV kode unik dengan perlindungan terhadap CSV formula injection.
     *
     * @return array{filename: string, content: string}
     */
    public function exportCodesCsv(int $voucherId, ?string $statusFilter = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $voucher = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($voucherId);

        $query = VoucherCode::query()
            ->where('merchant_id', $merchantId)
            ->where('voucher_id', $voucher->id);

        if ($statusFilter !== null && $statusFilter !== '' && VoucherCodeStatus::tryFrom($statusFilter) !== null) {
            $query->where('status', $statusFilter);
        }

        $codes = $query->orderBy('id')->get(['code', 'status', 'redeemed_at', 'created_at']);

        $lines = ['Kode Voucher,Status,Tanggal Terpakai,Tanggal Dibuat'];
        foreach ($codes as $row) {
            $cells = [
                $this->csvSafe((string) $row->code),
                $this->csvSafe($row->status->label()),
                $this->csvSafe($row->redeemed_at ? $row->redeemed_at->toDateTimeString() : ''),
                $this->csvSafe($row->created_at ? $row->created_at->toDateTimeString() : ''),
            ];
            $lines[] = implode(',', $cells);
        }

        $slug = Str::slug($voucher->name ?: 'voucher');

        return [
            'filename' => "voucher-codes-{$slug}-{$voucher->id}.csv",
            'content' => implode("\r\n", $lines)."\r\n",
        ];
    }

    private function generateBatchCodesInternal(int $merchantId, int $voucherId, string $prefix, int $count): int
    {
        $now = now();
        $alphabetLen = strlen(self::SAFE_ALPHABET);
        $created = 0;
        $attempts = 0;
        $maxAttempts = max(20, $count * 5);

        while ($created < $count && $attempts < $maxAttempts) {
            $remaining = $count - $created;
            $batchTarget = min($remaining, 250);
            $candidates = [];

            for ($i = 0; $i < $batchTarget; $i++) {
                $suffix = '';
                for ($j = 0; $j < 6; $j++) {
                    $suffix .= self::SAFE_ALPHABET[random_int(0, $alphabetLen - 1)];
                }
                $candidate = "{$prefix}-{$suffix}";
                $candidates[$candidate] = true;
            }

            $candidateList = array_keys($candidates);
            $attempts += count($candidateList);

            // Hindari bentrok dengan kode unik maupun kode umum di merchant ini.
            $existingUnique = DB::table('voucher_codes')
                ->where('merchant_id', $merchantId)
                ->whereIn('code', $candidateList)
                ->pluck('code')
                ->all();

            $existingPublic = DB::table('vouchers')
                ->where('merchant_id', $merchantId)
                ->whereNull('deleted_at')
                ->whereIn('public_code', $candidateList)
                ->pluck('public_code')
                ->all();

            $taken = array_flip(array_merge($existingUnique, $existingPublic));
            $rowsToInsert = [];

            foreach ($candidateList as $code) {
                if (isset($taken[$code])) {
                    continue;
                }
                $rowsToInsert[] = [
                    'merchant_id' => $merchantId,
                    'voucher_id' => $voucherId,
                    'code' => $code,
                    'status' => VoucherCodeStatus::Available->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($created + count($rowsToInsert) >= $count) {
                    break;
                }
            }

            if (! empty($rowsToInsert)) {
                VoucherCode::query()->insert($rowsToInsert);
                $created += count($rowsToInsert);
            }
        }

        return $created;
    }

    private function assertCodeAvailable(int $merchantId, string $code, ?int $ignoreVoucherId = null): void
    {
        $publicQuery = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->whereRaw('UPPER(COALESCE(public_code, \'\')) = ?', [$code]);

        if ($ignoreVoucherId !== null) {
            $publicQuery->where('id', '!=', $ignoreVoucherId);
        }

        if ($publicQuery->exists()) {
            throw ValidationException::withMessages([
                'public_code' => "Kode voucher '{$code}' sudah digunakan pada voucher lain.",
            ]);
        }

        if (Schema::hasTable('voucher_codes')) {
            $uniqueExists = DB::table('voucher_codes')
                ->where('merchant_id', $merchantId)
                ->whereRaw('UPPER(code) = ?', [$code])
                ->exists();

            if ($uniqueExists) {
                throw ValidationException::withMessages([
                    'public_code' => "Kode voucher '{$code}' sudah terdaftar pada daftar kode unik.",
                ]);
            }
        }
    }

    /**
     * @param  Collection<int, Voucher>  $vouchers
     */
    private function hydrateVoucherTargetNames(int $merchantId, Collection $vouchers): void
    {
        $idsByType = ['product' => [], 'category' => [], 'brand' => []];

        foreach ($vouchers as $voucher) {
            $promo = $voucher->promotion;
            if (! $promo || ! $promo->relationLoaded('targets')) {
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
                    $sub->where('merchant_id', $merchantId)->orWhereNull('merchant_id');
                });
            } else {
                $q->where('merchant_id', $merchantId);
            }
            $nameMaps[$type] = $q->pluck('name', 'id')->map(fn ($name) => (string) $name)->all();
        }

        foreach ($vouchers as $voucher) {
            $promo = $voucher->promotion;
            if (! $promo || ! $promo->relationLoaded('targets')) {
                continue;
            }
            foreach ($promo->targets as $t) {
                $type = (string) $t->target_type;
                $tid = $t->target_id !== null ? (int) $t->target_id : null;
                $t->setAttribute('target_name', ($tid !== null && isset($nameMaps[$type][$tid])) ? $nameMaps[$type][$tid] : null);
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

        $hasExplicitOffset = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $str);

        return $hasExplicitOffset
            ? Carbon::parse($str)->utc()
            : Carbon::parse($str, $merchantTimezone)->utc();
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
