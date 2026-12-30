<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Services\ModuleEntitlementService;
use Modules\Product\Models\ProductVariantUnit;
use Modules\Product\Services\PriceResolverService;
use Modules\Sales\Enums\QrOrderRequestStatus;
use Modules\Sales\Models\BranchPosSetting;
use Modules\Sales\Models\DiningTable;
use Modules\Sales\Models\KitchenTicket;
use Modules\Sales\Models\QrOrderRequest;
use Modules\Sales\Models\SalesTransaction;
use Modules\Sales\Models\SalesTransactionItem;

class QrOrderingService
{
    public function __construct(
        private readonly PosCatalogService $catalogService,
        private readonly PriceResolverService $priceResolver,
        private readonly TableManagementService $tableService,
        private readonly ModuleEntitlementService $entitlementService,
    ) {}

    /**
     * Ambil (atau auto-generate) token QR untuk sebuah meja.
     *
     * @return array{dining_table_id: int, code: string, name: string, qr_token: string, qr_enabled: bool, qr_path: string}
     */
    public function getTableQr(int $tableId): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $table = DiningTable::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($tableId);

        if (! $table->qr_token) {
            $table->update([
                'qr_token' => $this->generateUniqueToken(),
                'qr_enabled' => $table->qr_enabled ?? true,
            ]);
            $table->refresh();
        }

        return [
            'dining_table_id' => (int) $table->id,
            'code' => (string) $table->code,
            'name' => (string) $table->name,
            'qr_token' => (string) $table->qr_token,
            'qr_enabled' => (bool) $table->qr_enabled,
            'qr_path' => '/qr/'.$table->qr_token,
        ];
    }

    /**
     * Rotasi / regenerate token QR meja (langsung membatalkan QR lama).
     *
     * @return array{dining_table_id: int, code: string, name: string, qr_token: string, qr_enabled: bool, qr_path: string}
     */
    public function regenerateTableQr(int $tableId): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $table = DiningTable::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($tableId);

        $table->update([
            'qr_token' => $this->generateUniqueToken(),
        ]);

        return [
            'dining_table_id' => (int) $table->id,
            'code' => (string) $table->code,
            'name' => (string) $table->name,
            'qr_token' => (string) $table->qr_token,
            'qr_enabled' => (bool) $table->qr_enabled,
            'qr_path' => '/qr/'.$table->qr_token,
        ];
    }

    /**
     * Aktifkan / nonaktifkan pemesanan QR untuk meja tertentu.
     *
     * @return array{dining_table_id: int, code: string, name: string, qr_token: string, qr_enabled: bool, qr_path: string}
     */
    public function toggleTableQr(int $tableId, bool $enabled): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $table = DiningTable::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($tableId);

        $updates = ['qr_enabled' => $enabled];
        if (! $table->qr_token) {
            $updates['qr_token'] = $this->generateUniqueToken();
        }
        $table->update($updates);
        $table->refresh();

        return [
            'dining_table_id' => (int) $table->id,
            'code' => (string) $table->code,
            'name' => (string) $table->name,
            'qr_token' => (string) $table->qr_token,
            'qr_enabled' => (bool) $table->qr_enabled,
            'qr_path' => '/qr/'.$table->qr_token,
        ];
    }

    /**
     * Daftar pesanan QR untuk staf kasir / backoffice.
     *
     * @param  array<string, mixed>  $params
     */
    public function listOrders(array $params = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $query = QrOrderRequest::query()
            ->where('merchant_id', $merchantId)
            ->with([
                'branch:id,name',
                'diningTable:id,code,name,status',
                'transaction:id,transaction_number,status',
                'approver:id,name',
                'rejecter:id,name',
            ]);

        $this->applyOrderFilters($query, $params, $timezone);

        $perPage = min(max((int) ($params['per_page'] ?? 30), 1), 100);

        return $query
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * Ringkasan KPI pesanan QR harian.
     *
     * @param  array<string, mixed>  $params
     * @return array{total: int, pending_count: int, approved_count: int, rejected_count: int, pending_amount: float}
     */
    public function summaryOrders(array $params = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $query = QrOrderRequest::query()->where('merchant_id', $merchantId);
        $this->applyOrderFilters($query, $params, $timezone, includeStatus: false);

        $row = $query->selectRaw(
            'COUNT(*) as total,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as approved_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as rejected_count,
            COALESCE(SUM(CASE WHEN status = ? THEN estimated_total ELSE 0 END), 0) as pending_amount',
            [
                QrOrderRequestStatus::Pending->value,
                QrOrderRequestStatus::Approved->value,
                QrOrderRequestStatus::Rejected->value,
                QrOrderRequestStatus::Pending->value,
            ]
        )->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'pending_count' => (int) ($row->pending_count ?? 0),
            'approved_count' => (int) ($row->approved_count ?? 0),
            'rejected_count' => (int) ($row->rejected_count ?? 0),
            'pending_amount' => round((float) ($row->pending_amount ?? 0), 2),
        ];
    }

    /**
     * Terima pesanan QR: gabungkan item ke Open Bill meja & kirim Incremental KOT ke KDS.
     */
    public function approveOrder(int $qrOrderId): QrOrderRequest
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return DB::transaction(function () use ($merchantId, $qrOrderId) {
            $qrOrder = QrOrderRequest::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($qrOrderId);

            if ($qrOrder->status !== QrOrderRequestStatus::Pending) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya pesanan QR berstatus Menunggu Konfirmasi yang dapat diterima.',
                ]);
            }

            return $this->approveOrderInternal($qrOrder, Auth::guard('merchant')->id());
        });
    }

    /**
     * Tolak pesanan QR dengan alasan.
     */
    public function rejectOrder(int $qrOrderId, string $reason): QrOrderRequest
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return DB::transaction(function () use ($merchantId, $qrOrderId, $reason) {
            $qrOrder = QrOrderRequest::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($qrOrderId);

            if ($qrOrder->status !== QrOrderRequestStatus::Pending) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya pesanan QR berstatus Menunggu Konfirmasi yang dapat ditolak.',
                ]);
            }

            $qrOrder->update([
                'status' => QrOrderRequestStatus::Rejected->value,
                'rejected_by' => Auth::guard('merchant')->id(),
                'rejected_at' => now(),
                'rejection_reason' => trim($reason),
            ]);

            return $qrOrder->fresh()->load([
                'branch:id,name',
                'diningTable:id,code,name,status',
                'transaction:id,transaction_number,status',
                'approver:id,name',
                'rejecter:id,name',
            ]);
        });
    }

    /**
     * Menu digital publik untuk tamu berdasarkan token QR meja (ZERO internal cost exposure).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function publicMenu(string $token, array $filters = []): array
    {
        $ctx = $this->resolvePublicContext($token);
        $merchant = $ctx['merchant'];
        $branch = $ctx['branch'];
        $table = $ctx['table'];

        $previousMerchant = MerchantContext::get();

        try {
            MerchantContext::set($merchant);

            $catalog = $this->catalogService->catalog([
                'branch_id' => (int) $branch->id,
                'order_type' => 'dine_in',
                'search' => isset($filters['search']) ? trim((string) $filters['search']) : null,
                'category_id' => ! empty($filters['category_id']) ? (int) $filters['category_id'] : null,
                'per_page' => 100,
                'page' => max(1, (int) ($filters['page'] ?? 1)),
            ]);

            $categories = DB::table('categories')
                ->where(function ($q) use ($merchant) {
                    $q->where('merchant_id', $merchant->id)->orWhereNull('merchant_id');
                })
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name])
                ->values()
                ->all();

            // Sanitasi katalog: hanya field aman untuk tamu (tanpa cost, avg_cost, warehouse_id)
            $safeItems = collect($catalog['data'] ?? [])->map(function (array $item) {
                $defaultUnit = $item['units'][0] ?? null;
                $primaryCategory = $item['categories'][0] ?? null;

                return [
                    'product_id' => (int) ($item['product_id'] ?? 0),
                    'product_variant_id' => (int) ($item['product_variant_id'] ?? 0),
                    'product_variant_unit_id' => (int) ($defaultUnit['product_variant_unit_id'] ?? 0),
                    'name' => (string) ($item['product_name'] ?? ''),
                    'variant_name' => $item['variant_name'] ?? null,
                    'category_id' => isset($primaryCategory['id']) ? (int) $primaryCategory['id'] : null,
                    'category_name' => $primaryCategory['name'] ?? null,
                    'price' => round((float) ($defaultUnit['resolved_price'] ?? $defaultUnit['default_price'] ?? 0), 2),
                    'unit_name' => $defaultUnit['unit_name'] ?? null,
                    'image_url' => $item['image_url'] ?? null,
                    'is_sold_out' => (bool) ($item['is_sold_out'] ?? false),
                    'modifier_groups' => $item['modifier_groups'] ?? [],
                ];
            })->filter(fn (array $i) => $i['product_variant_unit_id'] > 0)->values()->all();

            return [
                'merchant' => [
                    'name' => (string) $merchant->name,
                ],
                'branch' => [
                    'name' => (string) $branch->name,
                ],
                'table' => [
                    'code' => (string) $table->code,
                    'name' => (string) $table->name,
                    'capacity' => (int) $table->capacity,
                ],
                'ordering_mode' => $ctx['mode'],
                'categories' => $categories,
                'items' => $safeItems,
            ];
        } finally {
            if ($previousMerchant) {
                MerchantContext::set($previousMerchant);
            } else {
                MerchantContext::clear();
            }
        }
    }

    /**
     * Kirim pesanan dari tamu melalui QR meja (server-authoritative pricing & Quick 86 check).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function submitPublicOrder(string $token, array $data): array
    {
        $ctx = $this->resolvePublicContext($token);
        $merchant = $ctx['merchant'];
        $branch = $ctx['branch'];
        $table = $ctx['table'];
        $mode = $ctx['mode'];

        $previousMerchant = MerchantContext::get();

        try {
            MerchantContext::set($merchant);
            $merchantId = (int) $merchant->id;
            $branchId = (int) $branch->id;
            $timezone = $this->resolveMerchantTimezone($merchantId);

            $rawItems = $data['items'] ?? [];
            if (! is_array($rawItems) || empty($rawItems)) {
                throw ValidationException::withMessages([
                    'items' => 'Minimal pilih 1 menu untuk memesan.',
                ]);
            }

            $unitIds = collect($rawItems)->pluck('product_variant_unit_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $units = ProductVariantUnit::query()
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $unitIds)
                ->with(['variant.product'])
                ->get()
                ->keyBy('id');

            // Cek Quick 86 (Menu Habis Hari Ini) di cabang
            $soldOutProductIds = [];
            if (Schema::hasTable('pos_sold_out_items')) {
                $soldOutProductIds = DB::table('pos_sold_out_items')
                    ->where('merchant_id', $merchantId)
                    ->where('branch_id', $branchId)
                    ->pluck('product_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }
            $soldOutSet = array_flip($soldOutProductIds);

            // Batch-load modifier options jika ada
            $allModOptionIds = collect($rawItems)
                ->flatMap(fn ($item) => is_array($item['modifiers'] ?? null) ? $item['modifiers'] : [])
                ->pluck('modifier_option_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $modOptionsById = collect();
            if (! empty($allModOptionIds) && Schema::hasTable('modifier_options')) {
                $modOptionsById = DB::table('modifier_options')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('id', $allModOptionIds)
                    ->get(['id', 'name', 'price_adjustment'])
                    ->keyBy('id');
            }

            $priceLines = [];
            foreach ($rawItems as $idx => $item) {
                $unitId = (int) $item['product_variant_unit_id'];
                /** @var ProductVariantUnit|null $unit */
                $unit = $units->get($unitId);
                if (! $unit || ! $unit->variant || ! $unit->variant->product) {
                    throw ValidationException::withMessages([
                        "items.{$idx}" => 'Salah satu menu tidak ditemukan atau sudah tidak tersedia.',
                    ]);
                }

                $priceLines[$idx] = [
                    'unit' => $unit,
                    'quantity' => max(1, (float) ($item['quantity'] ?? 1)),
                ];
            }
            $resolvedPrices = $this->priceResolver->resolveManyForLines(
                lines: $priceLines,
                priceListId: null,
                branchId: $branchId,
            );

            $snapshotItems = [];
            $estimatedTotal = 0.0;

            foreach ($rawItems as $idx => $item) {
                $unitId = (int) $item['product_variant_unit_id'];
                $qty = max(1, (float) ($item['quantity'] ?? 1));
                /** @var ProductVariantUnit $unit */
                $unit = $units->get($unitId);
                $product = $unit->variant->product;

                if (isset($soldOutSet[(int) $product->id])) {
                    throw ValidationException::withMessages([
                        "items.{$idx}" => "Maaf, menu '{$product->name}' sedang habis (86) hari ini.",
                    ]);
                }

                $baseUnitPrice = round((float) ($resolvedPrices[$idx]['price'] ?? $unit->default_price ?? 0), 2);
                $modifierSnapshot = [];
                $modifierExtraPerUnit = 0.0;

                foreach (($item['modifiers'] ?? []) as $mod) {
                    $optId = (int) ($mod['modifier_option_id'] ?? 0);
                    $modQty = max(1, (int) ($mod['quantity'] ?? 1));
                    $opt = $modOptionsById->get($optId);
                    if (! $opt) {
                        continue;
                    }
                    $adj = round((float) $opt->price_adjustment, 2);
                    $modifierExtraPerUnit += $adj * $modQty;
                    $modifierSnapshot[] = [
                        'modifier_option_id' => $optId,
                        'name' => (string) $opt->name,
                        'quantity' => $modQty,
                        'price_adjustment' => $adj,
                    ];
                }

                $effectiveUnitPrice = round($baseUnitPrice + $modifierExtraPerUnit, 2);
                $lineTotal = round($effectiveUnitPrice * $qty, 2);
                $estimatedTotal = round($estimatedTotal + $lineTotal, 2);

                $snapshotItems[] = [
                    'product_id' => (int) $product->id,
                    'product_variant_unit_id' => $unitId,
                    'item_name' => (string) $product->name,
                    'variant_name' => $unit->variant->name ?: null,
                    'quantity' => $qty,
                    'unit_price' => $effectiveUnitPrice,
                    'line_total' => $lineTotal,
                    'notes' => isset($item['notes']) && trim((string) $item['notes']) !== '' ? trim((string) $item['notes']) : null,
                    'modifiers' => $modifierSnapshot,
                ];
            }

            $qrOrder = DB::transaction(function () use (
                $merchantId,
                $branchId,
                $table,
                $data,
                $snapshotItems,
                $estimatedTotal,
                $timezone,
                $mode,
            ) {
                $orderCode = $this->generateOrderCode($merchantId, $timezone);

                $record = QrOrderRequest::query()->create([
                    'merchant_id' => $merchantId,
                    'branch_id' => $branchId,
                    'dining_table_id' => (int) $table->id,
                    'order_code' => $orderCode,
                    'guest_name' => isset($data['guest_name']) && trim((string) $data['guest_name']) !== '' ? trim((string) $data['guest_name']) : null,
                    'guest_phone' => isset($data['guest_phone']) && trim((string) $data['guest_phone']) !== '' ? trim((string) $data['guest_phone']) : null,
                    'guest_count' => max(1, (int) ($data['guest_count'] ?? 1)),
                    'status' => QrOrderRequestStatus::Pending->value,
                    'items_payload' => $snapshotItems,
                    'estimated_total' => $estimatedTotal,
                    'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                ]);

                if ($mode === 'direct_to_kitchen') {
                    return $this->approveOrderInternal($record, null);
                }

                return $record;
            });

            return $this->formatPublicOrderStatus($qrOrder);
        } finally {
            if ($previousMerchant) {
                MerchantContext::set($previousMerchant);
            } else {
                MerchantContext::clear();
            }
        }
    }

    /**
     * Lacak status pesanan tamu berdasarkan token QR meja + kode pesanan.
     *
     * @return array<string, mixed>
     */
    public function publicOrderStatus(string $token, string $orderCode): array
    {
        $ctx = $this->resolvePublicContext($token);
        $table = $ctx['table'];

        $qrOrder = QrOrderRequest::withoutGlobalScopes()
            ->where('merchant_id', $table->merchant_id)
            ->where('dining_table_id', $table->id)
            ->where('order_code', strtoupper(trim($orderCode)))
            ->firstOrFail();

        return $this->formatPublicOrderStatus($qrOrder);
    }

    private function approveOrderInternal(QrOrderRequest $qrOrder, ?int $approverUserId): QrOrderRequest
    {
        $table = DiningTable::query()
            ->where('merchant_id', $qrOrder->merchant_id)
            ->where('id', $qrOrder->dining_table_id)
            ->lockForUpdate()
            ->firstOrFail();

        // Kumpulkan item eksisting Open Bill meja (jika sudah ada) agar tidak tertimpa
        $mergedItems = [];
        if ($table->active_transaction_id) {
            $openTx = SalesTransaction::query()
                ->where('merchant_id', $qrOrder->merchant_id)
                ->with(['items.modifiers', 'items.components'])
                ->find($table->active_transaction_id);

            if ($openTx) {
                foreach ($openTx->items as $existingItem) {
                    /** @var SalesTransactionItem $existingItem */
                    $mergedItems[] = [
                        'product_variant_unit_id' => (int) $existingItem->product_variant_unit_id,
                        'quantity' => (float) $existingItem->quantity,
                        'unit_price' => (float) $existingItem->unit_price,
                        'notes' => $existingItem->notes,
                        'course_number' => (int) ($existingItem->course_number ?? 1),
                        'is_held_for_kitchen' => (bool) ($existingItem->is_held_for_kitchen ?? false),
                        'modifiers' => $existingItem->relationLoaded('modifiers')
                            ? $existingItem->modifiers->map(fn ($m) => [
                                'modifier_option_id' => (int) $m->modifier_option_id,
                                'quantity' => (int) $m->quantity,
                            ])->values()->all()
                            : [],
                    ];
                }
            }
        }

        // Tambahkan item baru dari QR order
        foreach (($qrOrder->items_payload ?? []) as $newItem) {
            $mergedItems[] = [
                'product_variant_unit_id' => (int) $newItem['product_variant_unit_id'],
                'quantity' => (float) $newItem['quantity'],
                'notes' => $newItem['notes'] ?? null,
                'course_number' => 1,
                'is_held_for_kitchen' => false,
                'modifiers' => collect($newItem['modifiers'] ?? [])->map(fn ($m) => [
                    'modifier_option_id' => (int) $m['modifier_option_id'],
                    'quantity' => (int) ($m['quantity'] ?? 1),
                ])->values()->all(),
            ];
        }

        $result = $this->tableService->saveOrder((int) $table->id, [
            'guest_count' => max((int) ($table->guest_count ?? 0), (int) $qrOrder->guest_count, 1),
            'notes' => $qrOrder->notes,
            'items' => $mergedItems,
        ]);

        /** @var SalesTransaction $tx */
        $tx = $result['transaction'];

        $qrOrder->update([
            'status' => QrOrderRequestStatus::Approved->value,
            'sales_transaction_id' => (int) $tx->id,
            'approved_by' => $approverUserId,
            'approved_at' => now(),
        ]);

        return $qrOrder->fresh()->load([
            'branch:id,name',
            'diningTable:id,code,name,status',
            'transaction:id,transaction_number,status',
            'approver:id,name',
            'rejecter:id,name',
        ]);
    }

    /**
     * @return array{merchant: Merchant, branch: object, table: DiningTable, mode: string}
     */
    private function resolvePublicContext(string $token): array
    {
        $cleanToken = trim($token);
        abort_if($cleanToken === '', 404, 'QR Meja tidak valid.');

        $table = DiningTable::withoutGlobalScopes()
            ->where('qr_token', $cleanToken)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first();

        abort_unless($table && $table->qr_enabled, 404, 'QR Meja tidak ditemukan atau sedang dinonaktifkan.');

        $branch = DB::table('branches')
            ->where('id', $table->branch_id)
            ->where('merchant_id', $table->merchant_id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first(['id', 'name']);

        abort_unless($branch, 404, 'Cabang tidak aktif.');

        $merchant = Merchant::query()
            ->where('id', $table->merchant_id)
            ->first();

        abort_unless(
            $merchant && ! in_array($merchant->status, ['inactive', 'suspended'], true),
            403,
            'Outlet sedang tidak aktif.',
        );

        $hasSales = $this->entitlementService->isEntitled($merchant, 'sales');
        $hasTables = $this->entitlementService->isEntitled($merchant, 'table_management');
        abort_unless($hasSales && $hasTables, 403, 'Layanan pemesanan QR belum aktif untuk outlet ini.');

        $mode = 'pending_approval';
        if (Schema::hasTable('branch_pos_settings')) {
            $setting = BranchPosSetting::withoutGlobalScopes()
                ->where('merchant_id', $merchant->id)
                ->where('branch_id', $branch->id)
                ->first();
            $configured = $setting?->extra_config['qr_ordering_mode'] ?? null;
            if (in_array($configured, ['pending_approval', 'direct_to_kitchen', 'disabled'], true)) {
                $mode = $configured;
            }
        }

        abort_if($mode === 'disabled', 403, 'Pemesanan mandiri via QR sedang dinonaktifkan pada cabang ini.');

        return [
            'merchant' => $merchant,
            'branch' => $branch,
            'table' => $table,
            'mode' => $mode,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPublicOrderStatus(QrOrderRequest $qrOrder): array
    {
        $kitchenStatus = match ($qrOrder->status) {
            QrOrderRequestStatus::Pending => 'waiting_approval',
            QrOrderRequestStatus::Rejected, QrOrderRequestStatus::Cancelled => 'rejected',
            QrOrderRequestStatus::Approved => 'confirmed',
        };

        if ($qrOrder->status === QrOrderRequestStatus::Approved && $qrOrder->sales_transaction_id && Schema::hasTable('kitchen_tickets')) {
            $statuses = KitchenTicket::withoutGlobalScopes()
                ->where('merchant_id', $qrOrder->merchant_id)
                ->where('sales_transaction_id', $qrOrder->sales_transaction_id)
                ->pluck('status')
                ->all();

            if (! empty($statuses)) {
                if (in_array('preparing', $statuses, true)) {
                    $kitchenStatus = 'preparing';
                } elseif (in_array('pending', $statuses, true)) {
                    $kitchenStatus = 'pending';
                } elseif (in_array('ready', $statuses, true)) {
                    $kitchenStatus = 'ready';
                } elseif (in_array('served', $statuses, true)) {
                    $kitchenStatus = 'served';
                }
            }
        }

        return [
            'order_code' => (string) $qrOrder->order_code,
            'status' => $qrOrder->status->value,
            'status_label' => $qrOrder->status->label(),
            'kitchen_status' => $kitchenStatus,
            'guest_name' => $qrOrder->guest_name,
            'guest_count' => (int) $qrOrder->guest_count,
            'estimated_total' => (float) $qrOrder->estimated_total,
            'notes' => $qrOrder->notes,
            'rejection_reason' => $qrOrder->rejection_reason,
            'items' => $qrOrder->items_payload ?? [],
            'created_at' => $qrOrder->created_at?->toIso8601String(),
            'approved_at' => $qrOrder->approved_at?->toIso8601String(),
        ];
    }

    /**
     * @param  Builder<QrOrderRequest>  $query
     * @param  array<string, mixed>  $params
     */
    private function applyOrderFilters(Builder $query, array $params, string $timezone, bool $includeStatus = true): void
    {
        $branchId = $params['branch_id'] ?? null;
        $status = trim((string) ($params['status'] ?? ''));
        $date = trim((string) ($params['date'] ?? ''));
        $search = trim((string) ($params['search'] ?? ''));

        if ($branchId !== null && $branchId !== '') {
            $query->where('branch_id', (int) $branchId);
        }

        if ($includeStatus && $status !== '') {
            $query->where('status', $status);
        }

        if ($date !== '') {
            $startUtc = Carbon::parse($date, $timezone)->startOfDay()->utc();
            $endUtc = Carbon::parse($date, $timezone)->endOfDay()->utc();
            $query->whereBetween('created_at', [$startUtc, $endUtc]);
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $sub) use ($like) {
                $sub->whereRaw('LOWER(order_code) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(guest_name, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(guest_phone, \'\')) LIKE ?', [$like]);
            });
        }
    }

    private function generateUniqueToken(): string
    {
        do {
            $token = bin2hex(random_bytes(16));
            $exists = DiningTable::withoutGlobalScopes()->where('qr_token', $token)->exists();
        } while ($exists);

        return $token;
    }

    private function generateOrderCode(int $merchantId, string $timezone): string
    {
        $datePart = Carbon::now($timezone)->format('Ymd');
        $prefix = "QR-{$datePart}-";

        $lastCode = QrOrderRequest::withoutGlobalScopes()
            ->where('merchant_id', $merchantId)
            ->where('order_code', 'like', $prefix.'%')
            ->orderByDesc('order_code')
            ->value('order_code');

        $seq = 1;
        if (is_string($lastCode) && str_starts_with($lastCode, $prefix)) {
            $seq = ((int) substr($lastCode, strlen($prefix))) + 1;
        }

        return $prefix.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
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
}
