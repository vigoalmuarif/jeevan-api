<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Helpers\SchemaCache;
use Modules\Core\Models\PaymentMethod;
use Modules\Inventory\Enums\MutationType;
use Modules\Inventory\Services\StockService;
use Modules\Product\Services\PriceResolverService;
use Modules\Sales\Enums\CashierShiftStatus;
use Modules\Sales\Enums\SalesDiscountType;
use Modules\Sales\Enums\SalesOrderType;
use Modules\Sales\Enums\SalesPaymentMethod;
use Modules\Sales\Enums\SalesTransactionStatus;
use Modules\Sales\Enums\TransactionDiscountSource;
use Modules\Sales\Enums\VoucherCodeStatus;
use Modules\Sales\Enums\VoucherRedemptionStatus;
use Modules\Sales\Models\CashierShift;
use Modules\Sales\Models\Promotion;
use Modules\Sales\Models\SalesPayment;
use Modules\Sales\Models\SalesTransaction;
use Modules\Sales\Models\SalesTransactionDiscount;
use Modules\Sales\Models\SalesTransactionItem;
use Modules\Sales\Models\SalesTransactionItemComponent;
use Modules\Sales\Models\SalesTransactionItemModifier;
use Modules\Sales\Models\Voucher;
use Modules\Sales\Models\VoucherCode;
use Modules\Sales\Models\VoucherRedemption;
use Modules\Sales\Services\Pricing\PricingPipelineService;
use Modules\Sales\Support\PosDeviceContext;
use Modules\User\Models\User;

class SalesTransactionService
{
    public function __construct(
        private readonly SalesDocumentNumberService $numberService,
        private readonly PosCatalogService $catalogService,
        private readonly PriceResolverService $priceResolver,
        private readonly StockService $stockService,
        private readonly PosConfigResolver $configResolver,
        private readonly ?PricingPipelineService $pricingPipeline = null,
    ) {}

    public function list(array $filters = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $relations = [
            'branch:id,name',
            'warehouse:id,name',
            'customer:id,code,name,phone',
            'creator:id,name',
            'cashierShift:id,shift_number',
            'payments',
        ];
        if (SchemaCache::hasTable('pos_devices') && SchemaCache::hasColumn('sales_transactions', 'pos_device_id')) {
            $relations[] = 'posDevice:id,code,name';
        }

        $query = SalesTransaction::query()
            ->where('merchant_id', $merchantId)
            ->with($relations)
            ->withCount('items');

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        } else {
            // Default riwayat penjualan menampilkan transaksi completed & voided (bukan held).
            $query->whereIn('status', [
                SalesTransactionStatus::Completed->value,
                SalesTransactionStatus::Voided->value,
            ]);
        }

        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }

        if (! empty($filters['cashier_shift_id'])) {
            $query->where('cashier_shift_id', (int) $filters['cashier_shift_id']);
        }

        if (! empty($filters['order_type']) && SchemaCache::hasColumn('sales_transactions', 'order_type')) {
            $query->where('order_type', (string) $filters['order_type']);
        }

        if (! empty($filters['sales_channel']) && SchemaCache::hasColumn('sales_transactions', 'sales_channel')) {
            $query->where('sales_channel', trim((string) $filters['sales_channel']));
        }

        if (! empty($filters['payment_method'])) {
            $method = (string) $filters['payment_method'];
            $query->whereHas('payments', fn ($p) => $p->where('payment_method', $method));
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $hasQueueCol = SchemaCache::hasColumn('sales_transactions', 'queue_number');
            $hasChannelCol = SchemaCache::hasColumn('sales_transactions', 'sales_channel');
            $hasRefCol = SchemaCache::hasColumn('sales_transactions', 'channel_order_ref');
            $query->where(function ($q) use ($search, $hasQueueCol, $hasChannelCol, $hasRefCol) {
                $q->where('transaction_number', 'like', "%{$search}%")
                    ->orWhere('hold_label', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%"));
                if ($hasQueueCol) {
                    $q->orWhere('queue_number', 'like', "%{$search}%");
                }
                if ($hasChannelCol) {
                    $q->orWhere('sales_channel', 'like', "%{$search}%");
                }
                if ($hasRefCol) {
                    $q->orWhere('channel_order_ref', 'like', "%{$search}%");
                }
            });
        }

        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', Carbon::parse((string) $filters['date_from'])->startOfDay());
        }

        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<=', Carbon::parse((string) $filters['date_to'])->endOfDay());
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);

        $sort = isset($filters['sort']) ? (string) $filters['sort'] : '';
        if ($sort !== '') {
            $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
            $column = ltrim($sort, '-');
            $allowedSortColumns = ['transaction_number', 'grand_total', 'sold_at', 'created_at'];
            if (in_array($column, $allowedSortColumns, true)) {
                $query->orderBy($column, $direction)->orderByDesc('id');

                return $query->paginate($perPage);
            }
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);
    }

    /**
     * Ringkasan KPI transaksi penjualan (omzet, jumlah selesai/void, rata-rata, total diskon) sesuai filter aktif.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     total_transactions: int,
     *     completed_count: int,
     *     voided_count: int,
     *     total_sales: float,
     *     average_transaction: float,
     *     total_discount: float,
     *     voided_amount: float
     * }
     */
    public function summary(array $filters = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $query = SalesTransaction::query()
            ->where('merchant_id', $merchantId)
            ->whereIn('status', [
                SalesTransactionStatus::Completed->value,
                SalesTransactionStatus::Voided->value,
            ]);

        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['cashier_shift_id'])) {
            $query->where('cashier_shift_id', (int) $filters['cashier_shift_id']);
        }
        if (! empty($filters['order_type']) && SchemaCache::hasColumn('sales_transactions', 'order_type')) {
            $query->where('order_type', (string) $filters['order_type']);
        }
        if (! empty($filters['sales_channel']) && SchemaCache::hasColumn('sales_transactions', 'sales_channel')) {
            $query->where('sales_channel', trim((string) $filters['sales_channel']));
        }
        if (! empty($filters['payment_method'])) {
            $method = (string) $filters['payment_method'];
            $query->whereHas('payments', fn ($p) => $p->where('payment_method', $method));
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $hasQueueCol = SchemaCache::hasColumn('sales_transactions', 'queue_number');
            $hasChannelCol = SchemaCache::hasColumn('sales_transactions', 'sales_channel');
            $hasRefCol = SchemaCache::hasColumn('sales_transactions', 'channel_order_ref');
            $query->where(function ($q) use ($search, $hasQueueCol, $hasChannelCol, $hasRefCol) {
                $q->where('transaction_number', 'like', "%{$search}%")
                    ->orWhere('hold_label', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%"));
                if ($hasQueueCol) {
                    $q->orWhere('queue_number', 'like', "%{$search}%");
                }
                if ($hasChannelCol) {
                    $q->orWhere('sales_channel', 'like', "%{$search}%");
                }
                if ($hasRefCol) {
                    $q->orWhere('channel_order_ref', 'like', "%{$search}%");
                }
            });
        }
        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', Carbon::parse((string) $filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<=', Carbon::parse((string) $filters['date_to'])->endOfDay());
        }

        $completedStatus = SalesTransactionStatus::Completed->value;
        $voidedStatus = SalesTransactionStatus::Voided->value;

        $row = $query->selectRaw(
            'COUNT(*) as total_transactions,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as voided_count,
            COALESCE(SUM(CASE WHEN status = ? THEN grand_total ELSE 0 END), 0) as total_sales,
            COALESCE(SUM(CASE WHEN status = ? THEN discount_amount ELSE 0 END), 0) as total_discount,
            COALESCE(SUM(CASE WHEN status = ? THEN grand_total ELSE 0 END), 0) as voided_amount',
            [$completedStatus, $voidedStatus, $completedStatus, $completedStatus, $voidedStatus]
        )->first();

        $completedCount = (int) ($row->completed_count ?? 0);
        $totalSales = round((float) ($row->total_sales ?? 0), 2);

        return [
            'total_transactions' => (int) ($row->total_transactions ?? 0),
            'completed_count' => $completedCount,
            'voided_count' => (int) ($row->voided_count ?? 0),
            'total_sales' => $totalSales,
            'average_transaction' => $completedCount > 0 ? round($totalSales / $completedCount, 2) : 0.0,
            'total_discount' => round((float) ($row->total_discount ?? 0), 2),
            'voided_amount' => round((float) ($row->voided_amount ?? 0), 2),
        ];
    }

    /**
     * Ringkasan omzet & jumlah transaksi selesai per channel (order_type + sales_channel).
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array{order_type: string, sales_channel: ?string, label: string, count: int, total: float}>
     */
    public function channelSummary(array $filters = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        if (! SchemaCache::hasColumn('sales_transactions', 'order_type')) {
            return [];
        }

        $hasSalesChannel = SchemaCache::hasColumn('sales_transactions', 'sales_channel');
        $query = DB::table('sales_transactions')
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->where('status', SalesTransactionStatus::Completed->value);

        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['cashier_shift_id'])) {
            $query->where('cashier_shift_id', (int) $filters['cashier_shift_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', Carbon::parse((string) $filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<=', Carbon::parse((string) $filters['date_to'])->endOfDay());
        }

        $selectCols = $hasSalesChannel
            ? ['order_type', 'sales_channel', DB::raw('COUNT(*) as tx_count'), DB::raw('COALESCE(SUM(grand_total), 0) as total_amount')]
            : ['order_type', DB::raw('COUNT(*) as tx_count'), DB::raw('COALESCE(SUM(grand_total), 0) as total_amount')];

        $groupCols = $hasSalesChannel ? ['order_type', 'sales_channel'] : ['order_type'];

        return $query
            ->select($selectCols)
            ->groupBy($groupCols)
            ->orderByDesc('total_amount')
            ->get()
            ->map(function ($row) use ($hasSalesChannel) {
                $typeVal = (string) ($row->order_type ?? 'retail');
                $typeLabel = SalesOrderType::tryFrom($typeVal)?->label() ?? $typeVal;
                $channel = $hasSalesChannel && ! empty($row->sales_channel) ? (string) $row->sales_channel : null;

                return [
                    'order_type' => $typeVal,
                    'sales_channel' => $channel,
                    'label' => $channel ? "{$typeLabel} · {$channel}" : $typeLabel,
                    'count' => (int) $row->tx_count,
                    'total' => round((float) $row->total_amount, 2),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, SalesTransaction>
     */
    public function listHeld(?int $branchId = null): Collection
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $relations = [
            'branch:id,name',
            'customer:id,code,name,phone',
            'creator:id,name',
            'items',
        ];
        if (SchemaCache::hasTable('sales_transaction_item_modifiers')) {
            $relations[] = 'items.modifiers';
        }
        if (SchemaCache::hasTable('sales_transaction_item_components')) {
            $relations[] = 'items.components';
        }
        if (SchemaCache::hasTable('dining_tables')) {
            $relations[] = 'diningTable:id,code,name';
        }

        $query = SalesTransaction::query()
            ->where('merchant_id', $merchantId)
            ->where('status', SalesTransactionStatus::Held->value)
            ->with($relations);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get();
    }

    public function show(int $id): SalesTransaction
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $relations = [
            'branch:id,name',
            'warehouse:id,name',
            'cashierShift:id,shift_number,status',
            'customer:id,code,name,phone',
            'creator:id,name',
            'voider:id,name',
            'items',
            'payments',
        ];
        if (SchemaCache::hasTable('sales_transaction_item_modifiers')) {
            $relations[] = 'items.modifiers';
        }
        if (SchemaCache::hasTable('sales_transaction_item_components')) {
            $relations[] = 'items.components';
        }
        if (SchemaCache::hasTable('dining_tables')) {
            $relations[] = 'diningTable:id,code,name';
        }
        if (SchemaCache::hasTable('sales_transaction_discounts')) {
            $relations[] = SchemaCache::hasTable('reason_codes')
                ? 'appliedDiscounts.reasonCode:id,code,name'
                : 'appliedDiscounts';
            $relations[] = 'appliedDiscounts.authorizer:id,name';
        }

        $tx = SalesTransaction::query()
            ->where('merchant_id', $merchantId)
            ->with($relations)
            ->findOrFail($id);

        if ($tx->status === SalesTransactionStatus::Held) {
            app(KitchenDisplayService::class)->attachSentKitchenQuantities($tx);
        }

        return $tx;
    }

    /**
     * Buat transaksi POS baru (status 'completed' untuk checkout atau 'held' untuk park bill).
     * Mendukung Idempotency-Key untuk mencegah duplikasi transaksi & potong stok ganda.
     */
    public function create(array $data, ?string $idempotencyKey = null): SalesTransaction
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $normalizedKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? substr(trim($idempotencyKey), 0, 100)
            : null;

        $targetStatus = ($data['status'] ?? SalesTransactionStatus::Completed->value) === SalesTransactionStatus::Held->value
            ? SalesTransactionStatus::Held
            : SalesTransactionStatus::Completed;

        $userId = Auth::guard('merchant')->id() ?? Auth::id();

        try {
            return DB::transaction(function () use ($merchantId, $data, $normalizedKey, $targetStatus, $userId) {
                // 1. Cek Idempotency-Key terlebih dahulu di dalam transaksi.
                if ($normalizedKey !== null) {
                    $existing = SalesTransaction::query()
                        ->where('merchant_id', $merchantId)
                        ->where('idempotency_key', $normalizedKey)
                        ->first();

                    if ($existing) {
                        return $this->loadFullRelations($existing);
                    }
                }

                // 2. Validasi cabang, gudang utama, dan customer (jika diisi).
                $branchInfo = $this->catalogService->resolveBranchWarehouse((int) $data['branch_id']);
                $branchId = $branchInfo['branch_id'];
                $warehouseId = $branchInfo['warehouse_id'];

                $customerId = $this->validateCustomer($merchantId, $data['customer_id'] ?? null);

                // 3. Jika checkout (completed), wajib memiliki shift kasir yang sedang terbuka (shared lock cegah race dengan close shift).
                $shift = null;
                if ($targetStatus === SalesTransactionStatus::Completed) {
                    $shift = $this->resolveOpenShift($merchantId, $branchId, $userId, $data['cashier_shift_id'] ?? null, lockShare: true);
                } elseif (! empty($data['cashier_shift_id'])) {
                    $shift = $this->resolveOpenShift($merchantId, $branchId, $userId, (int) $data['cashier_shift_id']);
                }

                // 4. Resolusi konfigurasi cabang (Order Type, Service Charge, Queue Number, Dining Table) & kalkulasi item.
                $branchPosConfig = $this->configResolver->resolveForBranch($branchId);
                $defaultOrderTypeValue = ! empty($branchPosConfig['capabilities']['order_type'])
                    ? (string) (($branchPosConfig['enabled_order_types'][0] ?? null) ?: SalesOrderType::DineIn->value)
                    : SalesOrderType::Retail->value;

                $orderType = SalesOrderType::tryFrom((string) ($data['order_type'] ?? ''))
                    ?? SalesOrderType::tryFrom($defaultOrderTypeValue)
                    ?? SalesOrderType::Retail;

                $diningTableId = null;
                $guestCount = ! empty($data['guest_count']) ? max(1, (int) $data['guest_count']) : null;
                if (
                    $orderType === SalesOrderType::DineIn
                    && ! empty($data['dining_table_id'])
                    && SchemaCache::hasTable('dining_tables')
                ) {
                    $candidateTableId = (int) $data['dining_table_id'];
                    $validTable = DB::table('dining_tables')
                        ->where('id', $candidateTableId)
                        ->where('merchant_id', $merchantId)
                        ->where('branch_id', $branchId)
                        ->where('is_active', true)
                        ->whereNull('deleted_at')
                        ->exists();

                    if (! $validTable) {
                        throw ValidationException::withMessages([
                            'dining_table_id' => 'Meja tidak ditemukan atau tidak aktif pada cabang ini.',
                        ]);
                    }
                    $diningTableId = $candidateTableId;
                }

                $serviceChargeRate = (! empty($branchPosConfig['capabilities']['service_charge']) && $orderType->appliesServiceCharge())
                    ? round(max(0.0, (float) ($branchPosConfig['service_charge_rate'] ?? 0)), 2)
                    : 0.0;

                $priceListId = ! empty($data['price_list_id']) ? (int) $data['price_list_id'] : null;
                if ($priceListId !== null && SchemaCache::hasTable('price_lists')) {
                    $plValid = DB::table('price_lists')
                        ->where('id', $priceListId)
                        ->where('merchant_id', $merchantId)
                        ->where('is_active', true)
                        ->exists();
                    if (! $plValid) {
                        throw ValidationException::withMessages([
                            'price_list_id' => 'Daftar harga tidak valid atau tidak aktif.',
                        ]);
                    }
                }

                $salesChannel = isset($data['sales_channel']) && trim((string) $data['sales_channel']) !== ''
                    ? trim((string) $data['sales_channel'])
                    : null;
                $channelOrderRef = isset($data['channel_order_ref']) && trim((string) $data['channel_order_ref']) !== ''
                    ? trim((string) $data['channel_order_ref'])
                    : null;

                $actingUser = Auth::guard('merchant')->user() ?? Auth::user();

                $computed = $this->computeLinesAndTotals(
                    merchantId: $merchantId,
                    branchId: $branchId,
                    rawItems: $data['items'] ?? [],
                    orderDiscountType: (string) ($data['discount_type'] ?? SalesDiscountType::None->value),
                    orderDiscountValue: (float) ($data['discount_value'] ?? 0),
                    priceListId: $priceListId,
                    serviceChargeRate: $serviceChargeRate,
                    checkSoldOut: true,
                    orderType: $orderType,
                    orderDiscountId: ! empty($data['order_discount_id']) ? (int) $data['order_discount_id'] : null,
                    discountPolicy: $branchPosConfig['discount_policy'] ?? [],
                    discountReasonCodeId: ! empty($data['discount_reason_code_id']) ? (int) $data['discount_reason_code_id'] : null,
                    discountReasonNote: $data['discount_reason_note'] ?? null,
                    supervisorPin: $data['supervisor_pin'] ?? null,
                    actingUser: $actingUser instanceof User ? $actingUser : null,
                    enforceGuardrails: $targetStatus === SalesTransactionStatus::Completed,
                    customerId: $customerId,
                    voucherCode: isset($data['voucher_code']) ? (string) $data['voucher_code'] : null,
                    enforceVoucher: $targetStatus === SalesTransactionStatus::Completed,
                );

                // 5. Validasi pembayaran jika completed.
                $paymentSummary = [
                    'paid_amount' => 0.0,
                    'change_amount' => 0.0,
                    'payments' => [],
                ];

                if ($targetStatus === SalesTransactionStatus::Completed) {
                    $paymentSummary = $this->validateAndComputePayments(
                        payments: $data['payments'] ?? [],
                        grandTotal: $computed['grand_total'],
                    );
                }

                // 6. Buat header transaksi.
                $transactionNumber = $this->numberService->nextTransactionNumber();
                $now = now();

                $hasFnbColumns = SchemaCache::hasColumn('sales_transactions', 'order_type');
                $queueNumber = null;
                if ($hasFnbColumns && ($orderType->isFnb() || ! empty($branchPosConfig['capabilities']['order_type']))) {
                    $queueNumber = $this->numberService->nextQueueNumber($branchId);
                }

                $txPayload = [
                    'merchant_id' => $merchantId,
                    'branch_id' => $branchId,
                    'warehouse_id' => $warehouseId,
                    'cashier_shift_id' => $shift?->id,
                    'customer_id' => $customerId,
                    'transaction_number' => $transactionNumber,
                    'idempotency_key' => $normalizedKey,
                    'status' => $targetStatus->value,
                    'subtotal' => $computed['subtotal'],
                    'discount_type' => $computed['order_discount_type'],
                    'discount_value' => $computed['order_discount_value'],
                    'discount_amount' => $computed['total_discount_amount'],
                    'tax_amount' => $computed['tax_amount'],
                    'grand_total' => $computed['grand_total'],
                    'paid_amount' => $paymentSummary['paid_amount'],
                    'change_amount' => $paymentSummary['change_amount'],
                    'total_cogs' => 0,
                    'hold_label' => $data['hold_label'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'sold_at' => $targetStatus === SalesTransactionStatus::Completed ? $now : null,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ];

                if ($hasFnbColumns) {
                    $txPayload['order_type'] = $orderType->value;
                    $txPayload['queue_number'] = $queueNumber;
                    $txPayload['service_charge_rate'] = $computed['service_charge_rate'];
                    $txPayload['service_charge_amount'] = $computed['service_charge_amount'];
                    if (SchemaCache::hasColumn('sales_transactions', 'dining_table_id')) {
                        $txPayload['dining_table_id'] = $diningTableId;
                        $txPayload['guest_count'] = $guestCount;
                    }
                    if (SchemaCache::hasColumn('sales_transactions', 'price_list_id')) {
                        $txPayload['price_list_id'] = $priceListId;
                        $txPayload['sales_channel'] = $salesChannel;
                        if (SchemaCache::hasColumn('sales_transactions', 'channel_order_ref')) {
                            $txPayload['channel_order_ref'] = $channelOrderRef;
                        }
                    }
                }

                if (SchemaCache::hasColumn('sales_transactions', 'pos_device_id')) {
                    $txPayload['pos_device_id'] = PosDeviceContext::id()
                        ?? ($shift && isset($shift->pos_device_id) ? (int) $shift->pos_device_id : null);
                }

                $transaction = SalesTransaction::query()->create($txPayload);

                // 7. Simpan item & lakukan mutasi stok (DEC-07: urutkan deterministik per product_variant_id ASC).
                $itemIdByLineIndex = [];
                $totalCogs = $this->persistItemsAndDeductStock(
                    merchantId: $merchantId,
                    transaction: $transaction,
                    lines: $computed['lines'],
                    deductStock: $targetStatus === SalesTransactionStatus::Completed,
                    soldAt: $now,
                    appliedDiscounts: $computed['applied_discounts'] ?? [],
                    itemIdByLineIndex: $itemIdByLineIndex,
                );

                $this->persistAppliedDiscounts(
                    merchantId: $merchantId,
                    transaction: $transaction,
                    appliedDiscounts: $computed['applied_discounts'] ?? [],
                    itemIdByLineIndex: $itemIdByLineIndex,
                    now: $now,
                );

                if ($targetStatus === SalesTransactionStatus::Completed) {
                    $this->reservePromotionQuotas($merchantId, $computed['applied_promotion_ids'] ?? []);
                    $this->reserveVoucherRedemption(
                        merchantId: $merchantId,
                        transactionId: (int) $transaction->id,
                        customerId: $customerId,
                        appliedVoucher: $computed['applied_voucher'] ?? null,
                        now: $now,
                    );
                    $transaction->update(['total_cogs' => $totalCogs]);

                    if (! empty($paymentSummary['payments'])) {
                        SalesPayment::query()->insert(
                            $this->buildSalesPaymentRows($merchantId, (int) $transaction->id, $paymentSummary['payments'], $now)
                        );
                    }

                    // Pay-First Dine-in dengan Meja: tandai meja 'occupied' (Terisi - Lunas, active_transaction_id tetap null)
                    // agar tamu bisa Pindah Meja (sinkron KDS) atau Pesan Tambahan di meja yang sama.
                    if ($diningTableId !== null && SchemaCache::hasTable('dining_tables')) {
                        DB::table('dining_tables')
                            ->where('id', $diningTableId)
                            ->where('merchant_id', $merchantId)
                            ->whereNull('active_transaction_id')
                            ->update([
                                'status' => 'occupied',
                                'guest_count' => $guestCount ?? 1,
                                'updated_at' => $now,
                            ]);
                    }
                }

                if ($shift !== null) {
                    $transaction->setRelation('cashierShift', $shift);
                }
                if ($actingUser instanceof User) {
                    $transaction->setRelation('creator', $actingUser);
                }
                if ($customerId === null) {
                    $transaction->setRelation('customer', null);
                }
                if ($diningTableId === null) {
                    $transaction->setRelation('diningTable', null);
                }
                $transaction->setRelation('voider', null);

                $hasAppliedDiscounts = ! empty($computed['applied_discounts']);
                if (! $hasAppliedDiscounts) {
                    $transaction->setRelation('appliedDiscounts', collect());
                }

                $hasLineModifiers = false;
                $hasLineComponents = false;
                foreach ($computed['lines'] as $cl) {
                    if (! empty($cl['modifiers'])) {
                        $hasLineModifiers = true;
                    }
                    if (! empty($cl['bundle_components'])) {
                        $hasLineComponents = true;
                    }
                }

                $loaded = $this->loadFullRelations(
                    transaction: $transaction,
                    loadModifiers: $hasLineModifiers,
                    loadComponents: $hasLineComponents,
                    loadAppliedDiscounts: $hasAppliedDiscounts,
                );
                if (! $hasLineModifiers || ! $hasLineComponents) {
                    foreach ($loaded->items as $loadedItem) {
                        if (! $hasLineModifiers) {
                            $loadedItem->setRelation('modifiers', collect());
                        }
                        if (! $hasLineComponents) {
                            $loadedItem->setRelation('components', collect());
                        }
                    }
                }
                if (
                    $targetStatus === SalesTransactionStatus::Completed
                    && $orderType->isFnb()
                    && ! empty($branchPosConfig['capabilities']['kitchen_display'])
                ) {
                    app(KitchenDisplayService::class)->dispatchForTransaction(
                        transaction: $loaded,
                        incremental: false,
                        bypassEntitlementCheck: true,
                        returnFormatted: false,
                    );
                }

                return $loaded;
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($normalizedKey !== null) {
                $existing = SalesTransaction::query()
                    ->where('merchant_id', $merchantId)
                    ->where('idempotency_key', $normalizedKey)
                    ->first();

                if ($existing) {
                    return $this->loadFullRelations($existing);
                }
            }

            throw $e;
        }
    }

    /**
     * Perbarui item & total pada transaksi berstatus 'held' (misal Open Bill meja yang ditambah item).
     */
    public function updateHeld(int $id, array $data): SalesTransaction
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $userId = Auth::guard('merchant')->id() ?? Auth::id();

        return DB::transaction(function () use ($merchantId, $id, $data, $userId) {
            $transaction = SalesTransaction::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($transaction->status !== SalesTransactionStatus::Held) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya transaksi berstatus held / open bill yang dapat diperbarui.',
                ]);
            }

            $branchId = (int) $transaction->branch_id;
            $customerId = array_key_exists('customer_id', $data)
                ? $this->validateCustomer($merchantId, $data['customer_id'])
                : $transaction->customer_id;

            $branchPosConfig = $this->configResolver->resolveForBranch($branchId);
            $orderType = SalesOrderType::tryFrom((string) ($data['order_type'] ?? ''))
                ?? ($transaction->order_type instanceof SalesOrderType ? $transaction->order_type : SalesOrderType::Retail);
            $serviceChargeRate = (! empty($branchPosConfig['capabilities']['service_charge']) && $orderType->appliesServiceCharge())
                ? round(max(0.0, (float) ($branchPosConfig['service_charge_rate'] ?? 0)), 2)
                : 0.0;

            $priceListId = array_key_exists('price_list_id', $data)
                ? (! empty($data['price_list_id']) ? (int) $data['price_list_id'] : null)
                : ($transaction->price_list_id ? (int) $transaction->price_list_id : null);
            $this->assertValidPriceList($merchantId, $priceListId);

            $actingUser = Auth::guard('merchant')->user() ?? Auth::user();

            $computed = $this->computeLinesAndTotals(
                merchantId: $merchantId,
                branchId: $branchId,
                rawItems: $data['items'] ?? [],
                orderDiscountType: (string) ($data['discount_type'] ?? $transaction->discount_type->value),
                orderDiscountValue: (float) ($data['discount_value'] ?? $transaction->discount_value),
                priceListId: $priceListId,
                serviceChargeRate: $serviceChargeRate,
                orderType: $orderType,
                orderDiscountId: ! empty($data['order_discount_id']) ? (int) $data['order_discount_id'] : null,
                discountPolicy: $branchPosConfig['discount_policy'] ?? [],
                discountReasonCodeId: ! empty($data['discount_reason_code_id']) ? (int) $data['discount_reason_code_id'] : null,
                discountReasonNote: $data['discount_reason_note'] ?? null,
                supervisorPin: $data['supervisor_pin'] ?? null,
                actingUser: $actingUser instanceof User ? $actingUser : null,
                enforceGuardrails: false,
                customerId: $customerId,
            );

            if (SchemaCache::hasTable('sales_transaction_discounts')) {
                SalesTransactionDiscount::query()
                    ->where('merchant_id', $merchantId)
                    ->where('sales_transaction_id', $transaction->id)
                    ->delete();
            }

            SalesTransactionItem::query()
                ->where('merchant_id', $merchantId)
                ->where('sales_transaction_id', $transaction->id)
                ->delete();

            $now = now();
            $itemIdByLineIndex = [];
            $this->persistItemsAndDeductStock(
                merchantId: $merchantId,
                transaction: $transaction,
                lines: $computed['lines'],
                deductStock: false,
                soldAt: $now,
                appliedDiscounts: $computed['applied_discounts'] ?? [],
                itemIdByLineIndex: $itemIdByLineIndex,
            );

            $this->persistAppliedDiscounts(
                merchantId: $merchantId,
                transaction: $transaction,
                appliedDiscounts: $computed['applied_discounts'] ?? [],
                itemIdByLineIndex: $itemIdByLineIndex,
                now: $now,
            );

            $updatePayload = [
                'customer_id' => $customerId,
                'subtotal' => $computed['subtotal'],
                'discount_type' => $computed['order_discount_type'],
                'discount_value' => $computed['order_discount_value'],
                'discount_amount' => $computed['total_discount_amount'],
                'tax_amount' => $computed['tax_amount'],
                'grand_total' => $computed['grand_total'],
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $transaction->notes,
                'updated_by' => $userId,
            ];

            if (SchemaCache::hasColumn('sales_transactions', 'order_type')) {
                $updatePayload['order_type'] = $orderType->value;
                $updatePayload['service_charge_rate'] = $computed['service_charge_rate'];
                $updatePayload['service_charge_amount'] = $computed['service_charge_amount'];
                if (SchemaCache::hasColumn('sales_transactions', 'price_list_id')) {
                    $updatePayload['price_list_id'] = $priceListId;
                }
                if (SchemaCache::hasColumn('sales_transactions', 'dining_table_id')) {
                    if (array_key_exists('dining_table_id', $data)) {
                        $updatePayload['dining_table_id'] = ! empty($data['dining_table_id']) ? (int) $data['dining_table_id'] : null;
                    }
                    if (array_key_exists('guest_count', $data)) {
                        $updatePayload['guest_count'] = ! empty($data['guest_count']) ? (int) $data['guest_count'] : null;
                    }
                }
            }

            $transaction->update($updatePayload);

            return $this->loadFullRelations($transaction);
        });
    }

    /**
     * Selesaikan (checkout) transaksi yang sebelumnya berstatus 'held'.
     */
    public function completeHeld(int $id, array $data, ?string $idempotencyKey = null): SalesTransaction
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $normalizedKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? substr(trim($idempotencyKey), 0, 100)
            : null;

        $userId = Auth::guard('merchant')->id() ?? Auth::id();

        try {
            return DB::transaction(function () use ($merchantId, $id, $data, $normalizedKey, $userId) {
                if ($normalizedKey !== null) {
                    $existing = SalesTransaction::query()
                        ->where('merchant_id', $merchantId)
                        ->where('idempotency_key', $normalizedKey)
                        ->first();

                    if ($existing) {
                        return $this->loadFullRelations($existing);
                    }
                }

                $itemRelations = ['items'];
                if (SchemaCache::hasTable('sales_transaction_item_modifiers')) {
                    $itemRelations[] = 'items.modifiers';
                }
                if (SchemaCache::hasTable('sales_transaction_item_components')) {
                    $itemRelations[] = 'items.components';
                }

                $transaction = SalesTransaction::query()
                    ->where('merchant_id', $merchantId)
                    ->with($itemRelations)
                    ->lockForUpdate()
                    ->findOrFail($id);

                if ($transaction->status !== SalesTransactionStatus::Held) {
                    throw ValidationException::withMessages([
                        'status' => 'Hanya transaksi berstatus ditahan (held) yang dapat dilanjutkan ke pembayaran.',
                    ]);
                }

                $branchId = (int) $transaction->branch_id;
                $shift = $this->resolveOpenShift($merchantId, $branchId, $userId, $data['cashier_shift_id'] ?? $transaction->cashier_shift_id, lockShare: true);

                $customerId = array_key_exists('customer_id', $data)
                    ? $this->validateCustomer($merchantId, $data['customer_id'])
                    : $transaction->customer_id;

                // Jika item dikirim ulang pada payload, hitung ulang; jika tidak, pakai item yang sudah tersimpan.
                $rawItems = ! empty($data['items'])
                    ? $data['items']
                    : $transaction->items->map(fn (SalesTransactionItem $item) => [
                        'product_variant_unit_id' => (int) $item->product_variant_unit_id,
                        'quantity' => (float) $item->quantity,
                        'unit_price' => (float) $item->unit_price,
                        'discount_type' => $item->discount_type->value,
                        'discount_value' => (float) $item->discount_value,
                        'notes' => $item->notes,
                        'send_to_kitchen' => (bool) ($item->send_to_kitchen ?? true),
                        'modifiers' => $item->relationLoaded('modifiers')
                            ? $item->modifiers
                                ->filter(fn ($m) => $m->modifier_option_id !== null)
                                ->map(fn ($m) => [
                                    'modifier_option_id' => (int) $m->modifier_option_id,
                                    'quantity' => (int) $m->quantity,
                                ])->values()->all()
                            : [],
                        'bundle_selections' => $item->relationLoaded('components')
                            ? $item->components
                                ->filter(fn ($c) => $c->product_bundle_group_id !== null && $c->product_bundle_item_id !== null)
                                ->map(fn ($c) => [
                                    'product_bundle_group_id' => (int) $c->product_bundle_group_id,
                                    'product_bundle_item_id' => (int) $c->product_bundle_item_id,
                                ])->values()->all()
                            : [],
                    ])->all();

                $branchPosConfig = $this->configResolver->resolveForBranch($branchId);
                $orderType = SalesOrderType::tryFrom((string) ($data['order_type'] ?? ''))
                    ?? ($transaction->order_type instanceof SalesOrderType ? $transaction->order_type : SalesOrderType::Retail);
                $serviceChargeRate = (! empty($branchPosConfig['capabilities']['service_charge']) && $orderType->appliesServiceCharge())
                    ? round(max(0.0, (float) ($branchPosConfig['service_charge_rate'] ?? 0)), 2)
                    : 0.0;

                $priceListId = array_key_exists('price_list_id', $data)
                    ? (! empty($data['price_list_id']) ? (int) $data['price_list_id'] : null)
                    : ($transaction->price_list_id ? (int) $transaction->price_list_id : null);
                $this->assertValidPriceList($merchantId, $priceListId);

                $actingUser = Auth::guard('merchant')->user() ?? Auth::user();

                $computed = $this->computeLinesAndTotals(
                    merchantId: $merchantId,
                    branchId: $branchId,
                    rawItems: $rawItems,
                    orderDiscountType: (string) ($data['discount_type'] ?? $transaction->discount_type->value),
                    orderDiscountValue: (float) ($data['discount_value'] ?? $transaction->discount_value),
                    priceListId: $priceListId,
                    serviceChargeRate: $serviceChargeRate,
                    orderType: $orderType,
                    orderDiscountId: ! empty($data['order_discount_id']) ? (int) $data['order_discount_id'] : null,
                    discountPolicy: $branchPosConfig['discount_policy'] ?? [],
                    discountReasonCodeId: ! empty($data['discount_reason_code_id']) ? (int) $data['discount_reason_code_id'] : null,
                    discountReasonNote: $data['discount_reason_note'] ?? null,
                    supervisorPin: $data['supervisor_pin'] ?? null,
                    actingUser: $actingUser instanceof User ? $actingUser : null,
                    enforceGuardrails: true,
                    customerId: $customerId,
                    voucherCode: isset($data['voucher_code']) ? (string) $data['voucher_code'] : null,
                    enforceVoucher: true,
                );

                $paymentSummary = $this->validateAndComputePayments(
                    payments: $data['payments'] ?? [],
                    grandTotal: $computed['grand_total'],
                );

                $now = now();

                if (SchemaCache::hasTable('sales_transaction_discounts')) {
                    SalesTransactionDiscount::query()
                        ->where('merchant_id', $merchantId)
                        ->where('sales_transaction_id', $transaction->id)
                        ->delete();
                }

                // Hapus item lama sebelum menyimpan item final dan memotong stok.
                SalesTransactionItem::query()
                    ->where('merchant_id', $merchantId)
                    ->where('sales_transaction_id', $transaction->id)
                    ->delete();

                $itemIdByLineIndex = [];
                $totalCogs = $this->persistItemsAndDeductStock(
                    merchantId: $merchantId,
                    transaction: $transaction,
                    lines: $computed['lines'],
                    deductStock: true,
                    soldAt: $now,
                    appliedDiscounts: $computed['applied_discounts'] ?? [],
                    itemIdByLineIndex: $itemIdByLineIndex,
                );

                $this->persistAppliedDiscounts(
                    merchantId: $merchantId,
                    transaction: $transaction,
                    appliedDiscounts: $computed['applied_discounts'] ?? [],
                    itemIdByLineIndex: $itemIdByLineIndex,
                    now: $now,
                );

                $this->reservePromotionQuotas($merchantId, $computed['applied_promotion_ids'] ?? []);
                $this->reserveVoucherRedemption(
                    merchantId: $merchantId,
                    transactionId: (int) $transaction->id,
                    customerId: $customerId,
                    appliedVoucher: $computed['applied_voucher'] ?? null,
                    now: $now,
                );

                $updatePayload = [
                    'cashier_shift_id' => $shift->id,
                    'customer_id' => $customerId,
                    'idempotency_key' => $normalizedKey ?? $transaction->idempotency_key,
                    'status' => SalesTransactionStatus::Completed->value,
                    'subtotal' => $computed['subtotal'],
                    'discount_type' => $computed['order_discount_type'],
                    'discount_value' => $computed['order_discount_value'],
                    'discount_amount' => $computed['total_discount_amount'],
                    'tax_amount' => $computed['tax_amount'],
                    'grand_total' => $computed['grand_total'],
                    'paid_amount' => $paymentSummary['paid_amount'],
                    'change_amount' => $paymentSummary['change_amount'],
                    'total_cogs' => $totalCogs,
                    'notes' => array_key_exists('notes', $data) ? $data['notes'] : $transaction->notes,
                    'sold_at' => $now,
                    'updated_by' => $userId,
                ];

                if (SchemaCache::hasColumn('sales_transactions', 'pos_device_id')) {
                    $resolvedDeviceId = PosDeviceContext::id()
                        ?? ($shift->pos_device_id ?? $transaction->pos_device_id);
                    if ($resolvedDeviceId !== null) {
                        $updatePayload['pos_device_id'] = (int) $resolvedDeviceId;
                    }
                }

                if (SchemaCache::hasColumn('sales_transactions', 'order_type')) {
                    $updatePayload['order_type'] = $orderType->value;
                    $updatePayload['service_charge_rate'] = $computed['service_charge_rate'];
                    $updatePayload['service_charge_amount'] = $computed['service_charge_amount'];
                    if (SchemaCache::hasColumn('sales_transactions', 'price_list_id')) {
                        $updatePayload['price_list_id'] = $priceListId;
                    }
                    if ($transaction->queue_number === null && ($orderType->isFnb() || ! empty($branchPosConfig['capabilities']['order_type']))) {
                        $updatePayload['queue_number'] = $this->numberService->nextQueueNumber($branchId);
                    }
                }

                $transaction->update($updatePayload);

                if (! empty($paymentSummary['payments'])) {
                    SalesPayment::query()->insert(
                        $this->buildSalesPaymentRows($merchantId, (int) $transaction->id, $paymentSummary['payments'], $now)
                    );
                }

                // Bebaskan meja secara otomatis jika transaksi ini adalah Open Bill milik suatu meja.
                if (SchemaCache::hasTable('dining_tables')) {
                    $nextTableStatus = ! empty($branchPosConfig['auto_cleaning_after_payment']) ? 'cleaning' : 'available';
                    DB::table('dining_tables')
                        ->where('merchant_id', $merchantId)
                        ->where('active_transaction_id', $transaction->id)
                        ->update([
                            'status' => $nextTableStatus,
                            'active_transaction_id' => null,
                            'guest_count' => null,
                            'updated_at' => $now,
                        ]);
                }

                $loaded = $this->loadFullRelations($transaction);
                if ($orderType->isFnb() && ! empty($branchPosConfig['capabilities']['kitchen_display'])) {
                    app(KitchenDisplayService::class)->dispatchForTransaction($loaded, incremental: true);
                }

                return $loaded;
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($normalizedKey !== null) {
                $existing = SalesTransaction::query()
                    ->where('merchant_id', $merchantId)
                    ->where('idempotency_key', $normalizedKey)
                    ->first();

                if ($existing) {
                    return $this->loadFullRelations($existing);
                }
            }

            throw $e;
        }
    }

    /**
     * Hapus transaksi berstatus 'held' (belum pernah memotong stok).
     */
    public function deleteHeld(int $id): void
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        DB::transaction(function () use ($merchantId, $id) {
            $transaction = SalesTransaction::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($transaction->status !== SalesTransactionStatus::Held) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya bill tertahan (held) yang dapat dihapus. Gunakan Void untuk transaksi selesai.',
                ]);
            }

            if (SchemaCache::hasTable('dining_tables')) {
                DB::table('dining_tables')
                    ->where('merchant_id', $merchantId)
                    ->where('active_transaction_id', $transaction->id)
                    ->update([
                        'status' => 'available',
                        'active_transaction_id' => null,
                        'guest_count' => null,
                        'updated_at' => now(),
                    ]);
            }

            $transaction->delete();
        });
    }

    /**
     * Batalkan (Void) transaksi 'completed' dan kembalikan stok dengan HPP aslinya.
     */
    public function void(int $id, string $reason): SalesTransaction
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $userId = Auth::guard('merchant')->id() ?? Auth::id();

        return DB::transaction(function () use ($merchantId, $id, $reason, $userId) {
            $transaction = SalesTransaction::query()
                ->where('merchant_id', $merchantId)
                ->with(['items.product' => fn ($q) => $q->withTrashed()->select('id', 'track_stock')])
                ->lockForUpdate()
                ->findOrFail($id);

            if ($transaction->status !== SalesTransactionStatus::Completed) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya transaksi berstatus selesai (completed) yang dapat dibatalkan (void).',
                ]);
            }

            if (SchemaCache::hasTable('sales_returns')) {
                $hasActiveReturns = DB::table('sales_returns')
                    ->where('merchant_id', $merchantId)
                    ->where('sales_transaction_id', $transaction->id)
                    ->where('status', 'completed')
                    ->whereNull('deleted_at')
                    ->exists();

                if ($hasActiveReturns) {
                    throw ValidationException::withMessages([
                        'status' => 'Transaksi ini sudah memiliki retur penjualan aktif. Batalkan dokumen retur terlebih dahulu sebelum melakukan void transaksi.',
                    ]);
                }
            }

            $now = now();

            // DEC-07 & DEC-08: Pulihkan seluruh mutasi SalesOut aktual transaksi (mencakup produk reguler & komponen paket/combo)
            // secara deterministik berdasarkan product_variant_id ASC, id ASC dengan HPP aslinya.
            $salesOutMutations = DB::table('stock_mutations')
                ->where('merchant_id', $merchantId)
                ->where('reference_type', 'sales_transaction')
                ->where('reference_id', (int) $transaction->id)
                ->where('mutation_type', MutationType::SalesOut->value)
                ->orderBy('product_variant_id')
                ->orderBy('id')
                ->get(['warehouse_id', 'product_variant_id', 'quantity', 'unit_cost']);

            foreach ($salesOutMutations as $sm) {
                $restoreQty = round(abs((float) $sm->quantity), 4);
                if ($restoreQty <= 0) {
                    continue;
                }

                $this->stockService->recordMutation(
                    warehouseId: (int) $sm->warehouse_id,
                    productVariantId: (int) $sm->product_variant_id,
                    baseQuantity: $restoreQty,
                    mutationType: MutationType::SalesVoid->value,
                    incomingUnitCost: (float) $sm->unit_cost,
                    referenceType: 'sales_transaction',
                    referenceId: (int) $transaction->id,
                    referenceNumber: $transaction->transaction_number,
                    notes: 'Void penjualan: '.trim($reason),
                    mutatedAt: $now,
                );
            }

            // Reversal otomatis pemakaian bahan baku (RecipeOut) berdasarkan mutasi aktual saat transaksi terjadi (DEC-07 & DEC-08).
            $recipeOutMutations = DB::table('stock_mutations')
                ->where('merchant_id', $merchantId)
                ->where('reference_type', 'sales_transaction')
                ->where('reference_id', (int) $transaction->id)
                ->where('mutation_type', MutationType::RecipeOut->value)
                ->orderBy('product_variant_id')
                ->orderBy('id')
                ->get(['warehouse_id', 'product_variant_id', 'quantity', 'unit_cost']);

            foreach ($recipeOutMutations as $rm) {
                $restoreQty = round(abs((float) $rm->quantity), 4);
                if ($restoreQty <= 0) {
                    continue;
                }
                $this->stockService->recordMutation(
                    warehouseId: (int) $rm->warehouse_id,
                    productVariantId: (int) $rm->product_variant_id,
                    baseQuantity: $restoreQty,
                    mutationType: MutationType::RecipeVoid->value,
                    incomingUnitCost: (float) $rm->unit_cost,
                    referenceType: 'sales_transaction',
                    referenceId: (int) $transaction->id,
                    referenceNumber: $transaction->transaction_number,
                    notes: 'Void bahan resep: '.trim($reason),
                    mutatedAt: $now,
                );
            }

            $transaction->update([
                'status' => SalesTransactionStatus::Voided->value,
                'voided_at' => $now,
                'voided_by' => $userId,
                'void_reason' => trim($reason),
                'updated_by' => $userId,
            ]);

            $this->restorePromotionQuotas($merchantId, (int) $transaction->id);
            $this->restoreVoucherRedemptions($merchantId, (int) $transaction->id);

            app(KitchenDisplayService::class)->voidTicketsForTransaction($transaction->id);

            return $this->loadFullRelations($transaction);
        });
    }

    private function validateCustomer(int $merchantId, mixed $customerId): ?int
    {
        if ($customerId === null || $customerId === '') {
            return null;
        }

        $id = (int) $customerId;
        $exists = DB::table('customers')
            ->where('id', $id)
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'customer_id' => 'Pelanggan tidak ditemukan.',
            ]);
        }

        return $id;
    }

    private function resolveOpenShift(int $merchantId, int $branchId, ?int $userId, mixed $shiftId = null, bool $lockShare = false): CashierShift
    {
        $query = CashierShift::query()
            ->where('merchant_id', $merchantId)
            ->where('branch_id', $branchId)
            ->where('status', CashierShiftStatus::Open->value);

        if ($shiftId !== null && $shiftId !== '') {
            $query->where('id', (int) $shiftId);
        } elseif ($userId) {
            $query->where('user_id', $userId);
        }

        if ($lockShare) {
            $query->sharedLock();
        }

        $shift = $query->orderByDesc('opened_at')->first();

        if (! $shift) {
            throw ValidationException::withMessages([
                'cashier_shift_id' => 'Belum ada shift kasir yang aktif pada cabang ini. Silakan buka shift terlebih dahulu.',
            ]);
        }

        $authUser = Auth::guard('merchant')->user();
        if ($authUser && (int) $shift->user_id !== (int) $authUser->getAuthIdentifier()) {
            $canManageAny = (method_exists($authUser, 'hasRole') && $authUser->hasRole('owner'))
                || (method_exists($authUser, 'can') && $authUser->can('sales.shift.manage'));

            abort_unless($canManageAny, 403, 'Anda tidak memiliki izin untuk memposting transaksi ke shift kasir milik pengguna lain.');
        }

        return $shift;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawItems
     * @return array<string, mixed>
     */
    private function computeLinesAndTotals(
        int $merchantId,
        int $branchId,
        array $rawItems,
        string $orderDiscountType,
        float $orderDiscountValue,
        ?int $priceListId,
        float $serviceChargeRate = 0.0,
        bool $checkSoldOut = false,
        ?SalesOrderType $orderType = null,
        ?int $orderDiscountId = null,
        array $discountPolicy = [],
        ?int $discountReasonCodeId = null,
        ?string $discountReasonNote = null,
        ?string $supervisorPin = null,
        ?User $actingUser = null,
        bool $enforceGuardrails = false,
        ?int $customerId = null,
        ?string $voucherCode = null,
        bool $enforceVoucher = false,
    ): array {
        $pipeline = $this->pricingPipeline ?? app(PricingPipelineService::class);

        return $pipeline->evaluate([
            'merchant_id' => $merchantId,
            'branch_id' => $branchId,
            'customer_id' => $customerId,
            'raw_items' => $rawItems,
            'order_discount_id' => $orderDiscountId,
            'voucher_code' => $voucherCode,
            'enforce_voucher' => $enforceVoucher,
            'order_discount_type' => $orderDiscountType,
            'order_discount_value' => $orderDiscountValue,
            'price_list_id' => $priceListId,
            'order_type' => $orderType ?? SalesOrderType::Retail,
            'service_charge_rate' => $serviceChargeRate,
            'check_sold_out' => $checkSoldOut,
            'discount_policy' => $discountPolicy,
            'discount_reason_code_id' => $discountReasonCodeId,
            'discount_reason_note' => $discountReasonNote,
            'supervisor_pin' => $supervisorPin,
            'acting_user' => $actingUser,
            'enforce_guardrails' => $enforceGuardrails,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $payments
     * @return array{paid_amount:float,change_amount:float,payments:array<int, array<string, mixed>>}
     */
    private function validateAndComputePayments(array $payments, float $grandTotal): array
    {
        if ($grandTotal <= 0.0 && empty($payments)) {
            return [
                'paid_amount' => 0.0,
                'change_amount' => 0.0,
                'payments' => [],
            ];
        }

        if (empty($payments)) {
            throw ValidationException::withMessages([
                'payments' => 'Minimal satu metode pembayaran wajib diisi untuk menyelesaikan transaksi.',
            ]);
        }

        $normalized = [];
        $cashPaid = 0.0;
        $nonCashPaid = 0.0;

        $merchantId = MerchantContext::id();
        $masterMethods = collect();
        $requestedMasterIds = collect($payments)
            ->pluck('payment_method_id')
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($requestedMasterIds !== [] && $merchantId !== null && SchemaCache::hasTable('payment_methods')) {
            $masterMethods = PaymentMethod::query()
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereIn('scope', ['sales', 'both'])
                ->whereIn('id', $requestedMasterIds)
                ->get()
                ->keyBy('id');
        }

        foreach ($payments as $index => $row) {
            $masterMethod = null;
            $rawMasterId = $row['payment_method_id'] ?? null;

            if ($rawMasterId !== null && $rawMasterId !== '') {
                $masterId = (int) $rawMasterId;
                $masterMethod = $masterMethods->get($masterId);
                if (! $masterMethod) {
                    throw ValidationException::withMessages([
                        "payments.{$index}.payment_method_id" => 'Metode pembayaran tidak ditemukan atau tidak aktif untuk penjualan.',
                    ]);
                }
                $method = SalesPaymentMethod::tryFrom($masterMethod->toSalesPaymentMethod())
                    ?? SalesPaymentMethod::BankTransfer;
            } else {
                $method = SalesPaymentMethod::tryFrom((string) ($row['payment_method'] ?? ''));
                if (! $method) {
                    throw ValidationException::withMessages([
                        "payments.{$index}.payment_method" => 'Metode pembayaran tidak valid.',
                    ]);
                }
            }

            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    "payments.{$index}.amount" => 'Nominal pembayaran harus lebih dari nol.',
                ]);
            }

            if ($masterMethod ? $masterMethod->isCash() : $method->isCash()) {
                $cashPaid += $amount;
            } else {
                $nonCashPaid += $amount;
            }

            $mdrRate = $masterMethod ? round((float) $masterMethod->mdr_rate, 2) : 0.0;
            $fixedFee = $masterMethod ? round((float) $masterMethod->fixed_fee, 2) : 0.0;
            $feeAmount = $masterMethod ? round(($amount * ($mdrRate / 100)) + $fixedFee, 2) : 0.0;

            $referenceNumber = isset($row['reference_number']) && trim((string) $row['reference_number']) !== ''
                ? trim((string) $row['reference_number'])
                : null;

            if ($masterMethod?->requires_reference && $referenceNumber === null) {
                throw ValidationException::withMessages([
                    "payments.{$index}.reference_number" => "Nomor referensi wajib diisi untuk metode pembayaran {$masterMethod->name}.",
                ]);
            }

            $normalized[] = [
                'payment_method_id' => $masterMethod ? (int) $masterMethod->id : null,
                'cash_bank_account_id' => $masterMethod?->cash_bank_account_id !== null ? (int) $masterMethod->cash_bank_account_id : null,
                'payment_method' => $method->value,
                'payment_method_name' => $masterMethod ? (string) $masterMethod->name : $method->label(),
                'amount' => $amount,
                'mdr_rate' => $mdrRate,
                'fee_amount' => $feeAmount,
                'reference_number' => $referenceNumber,
            ];
        }

        $paidAmount = round($cashPaid + $nonCashPaid, 2);

        if ($paidAmount < $grandTotal) {
            throw ValidationException::withMessages([
                'payments' => 'Total pembayaran kurang dari total tagihan.',
            ]);
        }

        if ($nonCashPaid > $grandTotal) {
            throw ValidationException::withMessages([
                'payments' => 'Total pembayaran non-tunai tidak boleh melebihi total tagihan.',
            ]);
        }

        $changeAmount = round(max(0.0, $paidAmount - $grandTotal), 2);

        return [
            'paid_amount' => $paidAmount,
            'change_amount' => $changeAmount,
            'payments' => $normalized,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $payments
     * @return array<int, array<string, mixed>>
     */
    private function buildSalesPaymentRows(int $merchantId, int $transactionId, array $payments, Carbon $now): array
    {
        $hasMasterCols = SchemaCache::hasColumn('sales_payments', 'payment_method_id');

        return array_map(function (array $payment) use ($merchantId, $transactionId, $now, $hasMasterCols): array {
            $row = [
                'merchant_id' => $merchantId,
                'sales_transaction_id' => $transactionId,
                'payment_method' => $payment['payment_method'],
                'amount' => $payment['amount'],
                'reference_number' => $payment['reference_number'],
                'paid_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($hasMasterCols) {
                $row['payment_method_id'] = $payment['payment_method_id'] ?? null;
                $row['cash_bank_account_id'] = $payment['cash_bank_account_id'] ?? null;
                $row['payment_method_name'] = $payment['payment_method_name'] ?? null;
                $row['mdr_rate'] = $payment['mdr_rate'] ?? 0;
                $row['fee_amount'] = $payment['fee_amount'] ?? 0;
            }

            return $row;
        }, $payments);
    }

    /**
     * Simpan sales_transaction_items dan (jika deductStock = true) potong stok secara deterministik (DEC-07).
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function persistItemsAndDeductStock(
        int $merchantId,
        SalesTransaction $transaction,
        array $lines,
        bool $deductStock,
        mixed $soldAt,
        array $appliedDiscounts = [],
        array &$itemIdByLineIndex = [],
    ): float {
        // DEC-07: Urutkan deterministik berdasarkan product_variant_id ASC sebelum memutasi stok.
        usort($lines, fn (array $a, array $b) => [$a['product_variant_id'], $a['product_variant_unit_id']] <=> [$b['product_variant_id'], $b['product_variant_unit_id']]);

        $totalCogs = 0.0;
        $itemRows = [];
        $lineOriginalIndices = [];
        $lineModifiersList = [];
        $lineComponentsList = [];
        $hasAnyModifiers = false;
        $hasAnyComponents = false;
        $hasModifiersTotalColumn = SchemaCache::hasColumn('sales_transaction_items', 'modifiers_total');
        $hasOrderDiscountAllocatedColumn = SchemaCache::hasColumn('sales_transaction_items', 'order_discount_allocated');
        $hasCourseColumns = SchemaCache::hasColumn('sales_transaction_items', 'course_number');
        $hasSendToKitchenColumn = SchemaCache::hasColumn('sales_transaction_items', 'send_to_kitchen');
        $hasModifiersTable = SchemaCache::hasTable('sales_transaction_item_modifiers');
        $hasComponentsTable = SchemaCache::hasTable('sales_transaction_item_components');
        $hasItemLevelDiscountAudit = collect($appliedDiscounts)->contains(fn (array $d) => ($d['line_index'] ?? null) !== null);
        $now = now();

        // Batch-load resep aktif untuk seluruh varian (reguler + komponen paket) & modifier pada transaksi ini (ZERO N+1).
        $activeRecipesByVariant = [];
        $modifierRecipesByOption = [];
        if ($deductStock && SchemaCache::hasTable('product_recipes') && SchemaCache::hasTable('product_recipe_items')) {
            $lineVariantIds = [];
            foreach ($lines as $l) {
                $lineVariantIds[] = (int) $l['product_variant_id'];
                foreach (($l['bundle_components'] ?? []) as $comp) {
                    $lineVariantIds[] = (int) $comp['product_variant_id'];
                }
            }
            $lineVariantIds = array_values(array_unique(array_filter($lineVariantIds, fn (int $id) => $id > 0)));
            if (! empty($lineVariantIds)) {
                $recipes = DB::table('product_recipes')
                    ->where('merchant_id', $merchantId)
                    ->whereIn('product_variant_id', $lineVariantIds)
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->get(['id', 'product_variant_id', 'yield_qty']);

                if ($recipes->isNotEmpty()) {
                    $recipeIds = $recipes->pluck('id')->all();
                    $recipeItemsByRecipe = DB::table('product_recipe_items')
                        ->join('product_variant_units', 'product_variant_units.id', '=', 'product_recipe_items.ingredient_variant_unit_id')
                        ->where('product_recipe_items.merchant_id', $merchantId)
                        ->whereIn('product_recipe_items.product_recipe_id', $recipeIds)
                        ->get([
                            'product_recipe_items.product_recipe_id',
                            'product_recipe_items.quantity',
                            'product_recipe_items.waste_percent',
                            'product_variant_units.product_variant_id as ingredient_variant_id',
                            'product_variant_units.conversion_value',
                        ])
                        ->groupBy('product_recipe_id');

                    foreach ($recipes as $rec) {
                        $recItems = $recipeItemsByRecipe->get($rec->id, collect())->all();
                        if (! empty($recItems)) {
                            $activeRecipesByVariant[(int) $rec->product_variant_id] = [
                                'yield_qty' => max(0.0001, (float) $rec->yield_qty),
                                'items' => $recItems,
                            ];
                        }
                    }
                }
            }

            if (SchemaCache::hasTable('modifier_option_recipes')) {
                $modOptionIds = [];
                foreach ($lines as $l) {
                    foreach (($l['modifiers'] ?? []) as $m) {
                        if (! empty($m['modifier_option_id'])) {
                            $modOptionIds[] = (int) $m['modifier_option_id'];
                        }
                    }
                }
                $modOptionIds = array_values(array_unique($modOptionIds));
                if (! empty($modOptionIds)) {
                    $modRecipes = DB::table('modifier_option_recipes')
                        ->join('product_variant_units', 'product_variant_units.id', '=', 'modifier_option_recipes.ingredient_variant_unit_id')
                        ->where('modifier_option_recipes.merchant_id', $merchantId)
                        ->whereIn('modifier_option_recipes.modifier_option_id', $modOptionIds)
                        ->get([
                            'modifier_option_recipes.modifier_option_id',
                            'modifier_option_recipes.quantity',
                            'product_variant_units.product_variant_id as ingredient_variant_id',
                            'product_variant_units.conversion_value',
                        ])
                        ->groupBy('modifier_option_id');

                    foreach ($modRecipes as $optId => $rows) {
                        $modifierRecipesByOption[(int) $optId] = $rows->all();
                    }
                }
            }
        }

        // Kumpulkan kebutuhan bahan baku per line & per komponen paket, agregasi per ingredient_variant_id (DEC-07: lock deterministik ASC).
        $lineIngredientUsage = [];
        $componentIngredientUsage = [];
        $aggregatedIngredients = [];

        if ($deductStock && (! empty($activeRecipesByVariant) || ! empty($modifierRecipesByOption))) {
            foreach ($lines as $idx => $line) {
                $bundleComponents = $line['bundle_components'] ?? [];
                if (! empty($bundleComponents)) {
                    foreach ($bundleComponents as $cIdx => $comp) {
                        $compVarId = (int) $comp['product_variant_id'];
                        if (! isset($activeRecipesByVariant[$compVarId])) {
                            continue;
                        }
                        $rec = $activeRecipesByVariant[$compVarId];
                        $yieldQty = (float) $rec['yield_qty'];
                        foreach ($rec['items'] as $ri) {
                            $effectiveQty = ((float) $ri->quantity * (1 + ((float) $ri->waste_percent / 100))) / $yieldQty;
                            $conv = max(0.0001, (float) $ri->conversion_value);
                            $neededBase = round($effectiveQty * $conv * (float) $comp['base_quantity'], 4);
                            if ($neededBase <= 0) {
                                continue;
                            }
                            $ingVarId = (int) $ri->ingredient_variant_id;
                            $componentIngredientUsage[$idx][$cIdx][] = ['ingredient_variant_id' => $ingVarId, 'base_qty' => $neededBase];
                            $aggregatedIngredients[$ingVarId] = round(($aggregatedIngredients[$ingVarId] ?? 0.0) + $neededBase, 4);
                        }
                    }
                } else {
                    $vId = (int) $line['product_variant_id'];
                    if (isset($activeRecipesByVariant[$vId])) {
                        $rec = $activeRecipesByVariant[$vId];
                        $yieldQty = (float) $rec['yield_qty'];
                        foreach ($rec['items'] as $ri) {
                            $effectiveQty = ((float) $ri->quantity * (1 + ((float) $ri->waste_percent / 100))) / $yieldQty;
                            $conv = max(0.0001, (float) $ri->conversion_value);
                            $neededBase = round($effectiveQty * $conv * (float) $line['base_quantity'], 4);
                            if ($neededBase <= 0) {
                                continue;
                            }
                            $ingVarId = (int) $ri->ingredient_variant_id;
                            $lineIngredientUsage[$idx][] = ['ingredient_variant_id' => $ingVarId, 'base_qty' => $neededBase];
                            $aggregatedIngredients[$ingVarId] = round(($aggregatedIngredients[$ingVarId] ?? 0.0) + $neededBase, 4);
                        }
                    }
                }

                foreach (($line['modifiers'] ?? []) as $mod) {
                    $optId = (int) ($mod['modifier_option_id'] ?? 0);
                    if ($optId <= 0 || ! isset($modifierRecipesByOption[$optId])) {
                        continue;
                    }
                    $modQty = max(1, (int) ($mod['quantity'] ?? 1));
                    foreach ($modifierRecipesByOption[$optId] as $mr) {
                        $conv = max(0.0001, (float) $mr->conversion_value);
                        $neededBase = round((float) $mr->quantity * $conv * $modQty * (float) $line['quantity'], 4);
                        if ($neededBase <= 0) {
                            continue;
                        }
                        $ingVarId = (int) $mr->ingredient_variant_id;
                        $lineIngredientUsage[$idx][] = ['ingredient_variant_id' => $ingVarId, 'base_qty' => $neededBase];
                        $aggregatedIngredients[$ingVarId] = round(($aggregatedIngredients[$ingVarId] ?? 0.0) + $neededBase, 4);
                    }
                }
            }
        }

        // Potong stok bahan baku secara deterministik (ingredient_variant_id ASC) dengan izin minus F&B + fallback HPP DEC-09.
        $ingredientUnitCostByVariant = [];
        if ($deductStock && ! empty($aggregatedIngredients)) {
            ksort($aggregatedIngredients);
            foreach ($aggregatedIngredients as $ingVarId => $totalBaseQty) {
                if ($totalBaseQty <= 0) {
                    continue;
                }
                $mutation = $this->stockService->recordMutation(
                    warehouseId: (int) $transaction->warehouse_id,
                    productVariantId: (int) $ingVarId,
                    baseQuantity: -1 * $totalBaseQty,
                    mutationType: MutationType::RecipeOut->value,
                    incomingUnitCost: null,
                    referenceType: 'sales_transaction',
                    referenceId: (int) $transaction->id,
                    referenceNumber: $transaction->transaction_number,
                    notes: 'Pemakaian bahan resep '.$transaction->transaction_number,
                    mutatedAt: $soldAt,
                    allowNegativeOverride: true,
                );
                $ingredientUnitCostByVariant[(int) $ingVarId] = round((float) ($mutation->unit_cost ?? 0), 4);
            }
        }

        // DEC-07: Kumpulkan seluruh mutasi barang jadi SalesOut (reguler + komponen paket) dan urutkan deterministik product_variant_id ASC.
        $salesOutOps = [];
        if ($deductStock) {
            foreach ($lines as $idx => $line) {
                $bundleComponents = $line['bundle_components'] ?? [];
                if (! empty($bundleComponents)) {
                    foreach ($bundleComponents as $cIdx => $comp) {
                        $compVarId = (int) $comp['product_variant_id'];
                        $compTrackStock = (bool) ($comp['track_stock'] ?? true);
                        if ($compTrackStock && ! isset($activeRecipesByVariant[$compVarId]) && (float) $comp['base_quantity'] > 0) {
                            $salesOutOps[] = [
                                'variant_id' => $compVarId,
                                'line_idx' => $idx,
                                'comp_idx' => $cIdx,
                                'base_quantity' => (float) $comp['base_quantity'],
                                'note' => 'Penjualan paket '.$line['product_name'].' ('.$transaction->transaction_number.')',
                            ];
                        }
                    }
                } else {
                    $vId = (int) $line['product_variant_id'];
                    if (! isset($activeRecipesByVariant[$vId]) && $line['track_stock'] && (float) $line['base_quantity'] > 0) {
                        $salesOutOps[] = [
                            'variant_id' => $vId,
                            'line_idx' => $idx,
                            'comp_idx' => null,
                            'base_quantity' => (float) $line['base_quantity'],
                            'note' => 'Penjualan POS '.$transaction->transaction_number,
                        ];
                    }
                }
            }

            usort($salesOutOps, fn (array $a, array $b) => [$a['variant_id'], $a['line_idx'], $a['comp_idx'] ?? -1] <=> [$b['variant_id'], $b['line_idx'], $b['comp_idx'] ?? -1]);
        }

        $lineSalesOutCost = [];
        $compSalesOutCost = [];

        foreach ($salesOutOps as $op) {
            $mutation = $this->stockService->recordMutation(
                warehouseId: (int) $transaction->warehouse_id,
                productVariantId: (int) $op['variant_id'],
                baseQuantity: -1 * (float) $op['base_quantity'],
                mutationType: MutationType::SalesOut->value,
                incomingUnitCost: null,
                referenceType: 'sales_transaction',
                referenceId: (int) $transaction->id,
                referenceNumber: $transaction->transaction_number,
                notes: $op['note'],
                mutatedAt: $soldAt,
            );
            $uCost = round((float) ($mutation->unit_cost ?? 0), 4);
            $cTotal = round((float) $op['base_quantity'] * $uCost, 2);

            if ($op['comp_idx'] === null) {
                $lineSalesOutCost[$op['line_idx']] = ['unit_cost' => $uCost, 'total_cogs' => $cTotal];
            } else {
                $compSalesOutCost[$op['line_idx']][$op['comp_idx']] = ['unit_cost' => $uCost, 'total_cogs' => $cTotal];
            }
        }

        foreach ($lines as $idx => $line) {
            $unitCost = 0.0;
            $lineCogs = 0.0;
            $bundleComponents = $line['bundle_components'] ?? [];
            $preparedComponents = [];

            if (! empty($bundleComponents)) {
                foreach ($bundleComponents as $cIdx => $comp) {
                    $compUnitCost = 0.0;
                    $compTotalCogs = 0.0;

                    if (isset($compSalesOutCost[$idx][$cIdx])) {
                        $compUnitCost = (float) $compSalesOutCost[$idx][$cIdx]['unit_cost'];
                        $compTotalCogs = (float) $compSalesOutCost[$idx][$cIdx]['total_cogs'];
                    } elseif ($deductStock && ! empty($componentIngredientUsage[$idx][$cIdx])) {
                        $compRecipeCost = 0.0;
                        foreach ($componentIngredientUsage[$idx][$cIdx] as $usage) {
                            $ingCost = $ingredientUnitCostByVariant[$usage['ingredient_variant_id']] ?? 0.0;
                            $compRecipeCost += $usage['base_qty'] * $ingCost;
                        }
                        $compTotalCogs = round($compRecipeCost, 2);
                        $compBaseQty = max(0.0001, (float) $comp['base_quantity']);
                        $compUnitCost = round($compTotalCogs / $compBaseQty, 4);
                    }

                    $lineCogs = round($lineCogs + $compTotalCogs, 2);
                    $preparedComponents[] = array_merge($comp, [
                        'unit_cost' => $compUnitCost,
                        'total_cogs' => $compTotalCogs,
                    ]);
                }

                if ($deductStock && $lineCogs > 0) {
                    $baseQty = max(0.0001, (float) $line['base_quantity']);
                    $unitCost = round($lineCogs / $baseQty, 4);
                }
            } elseif (isset($lineSalesOutCost[$idx])) {
                $unitCost = (float) $lineSalesOutCost[$idx]['unit_cost'];
                $lineCogs = (float) $lineSalesOutCost[$idx]['total_cogs'];
            }

            // Tambahkan HPP bahan baku (dari resep varian reguler dan/atau resep modifier).
            if ($deductStock && ! empty($lineIngredientUsage[$idx])) {
                $recipeLineCost = 0.0;
                foreach ($lineIngredientUsage[$idx] as $usage) {
                    $ingCost = $ingredientUnitCostByVariant[$usage['ingredient_variant_id']] ?? 0.0;
                    $recipeLineCost += $usage['base_qty'] * $ingCost;
                }
                $lineCogs = round($lineCogs + $recipeLineCost, 2);
                $baseQty = max(0.0001, (float) $line['base_quantity']);
                $unitCost = round($lineCogs / $baseQty, 4);
            }

            $totalCogs += $lineCogs;

            $itemRow = [
                'merchant_id' => $merchantId,
                'sales_transaction_id' => $transaction->id,
                'product_id' => $line['product_id'],
                'product_variant_id' => $line['product_variant_id'],
                'product_variant_unit_id' => $line['product_variant_unit_id'],
                'product_name' => $line['product_name'],
                'variant_name' => $line['variant_name'],
                'sku' => $line['sku'],
                'unit_name' => $line['unit_name'],
                'unit_code' => $line['unit_code'],
                'conversion_value' => $line['conversion_value'],
                'quantity' => $line['quantity'],
                'base_quantity' => $line['base_quantity'],
                'unit_price' => $line['unit_price'],
                'unit_cost' => $unitCost,
                'total_cogs' => $lineCogs,
                'discount_type' => $line['discount_type'],
                'discount_value' => $line['discount_value'],
                'discount_amount' => $line['discount_amount'],
                'tax_rate' => $line['tax_rate'],
                'tax_amount' => $line['tax_amount'],
                'subtotal' => $line['subtotal'],
                'total' => $line['total'],
                'notes' => $line['notes'],
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($hasModifiersTotalColumn) {
                $itemRow['modifiers_total'] = $line['modifiers_total'] ?? 0;
            }
            if ($hasOrderDiscountAllocatedColumn) {
                $itemRow['order_discount_allocated'] = $line['order_discount_allocated'] ?? 0;
            }
            if ($hasCourseColumns) {
                $itemRow['course_number'] = (int) ($line['course_number'] ?? 1);
                $itemRow['is_held_for_kitchen'] = (bool) ($line['is_held_for_kitchen'] ?? false);
            }
            if ($hasSendToKitchenColumn) {
                $itemRow['send_to_kitchen'] = (bool) ($line['send_to_kitchen'] ?? true);
            }

            $itemRows[] = $itemRow;
            $lineOriginalIndices[] = isset($line['line_index']) ? (int) $line['line_index'] : $idx;
            $mods = $line['modifiers'] ?? [];
            $lineModifiersList[] = $mods;
            $lineComponentsList[] = $preparedComponents;
            if (! empty($mods)) {
                $hasAnyModifiers = true;
            }
            if (! empty($preparedComponents)) {
                $hasAnyComponents = true;
            }
        }

        if (! empty($itemRows)) {
            $needsInsertedIds = ($hasAnyModifiers && $hasModifiersTable)
                || ($hasAnyComponents && $hasComponentsTable)
                || $hasItemLevelDiscountAudit;

            if ($needsInsertedIds) {
                $modifierInsertRows = [];
                $componentInsertRows = [];
                foreach ($itemRows as $idx => $itemRow) {
                    $itemId = (int) DB::table('sales_transaction_items')->insertGetId($itemRow);
                    $itemIdByLineIndex[$lineOriginalIndices[$idx]] = $itemId;

                    if ($hasModifiersTable && ! empty($lineModifiersList[$idx])) {
                        foreach ($lineModifiersList[$idx] as $mod) {
                            $modifierInsertRows[] = [
                                'merchant_id' => $merchantId,
                                'sales_transaction_item_id' => $itemId,
                                'modifier_group_id' => $mod['modifier_group_id'],
                                'modifier_option_id' => $mod['modifier_option_id'],
                                'modifier_group_name' => $mod['modifier_group_name'],
                                'modifier_option_name' => $mod['modifier_option_name'],
                                'price_adjustment' => $mod['price_adjustment'],
                                'quantity' => $mod['quantity'],
                                'subtotal' => $mod['subtotal'],
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }

                    if ($hasComponentsTable && ! empty($lineComponentsList[$idx])) {
                        foreach ($lineComponentsList[$idx] as $comp) {
                            $componentInsertRows[] = [
                                'merchant_id' => $merchantId,
                                'sales_transaction_item_id' => $itemId,
                                'product_bundle_group_id' => $comp['product_bundle_group_id'] ?? null,
                                'product_bundle_item_id' => $comp['product_bundle_item_id'] ?? null,
                                'group_name' => $comp['group_name'] ?? null,
                                'product_id' => (int) $comp['product_id'],
                                'product_variant_id' => (int) $comp['product_variant_id'],
                                'product_variant_unit_id' => (int) $comp['product_variant_unit_id'],
                                'product_name' => (string) $comp['product_name'],
                                'variant_name' => $comp['variant_name'] ?? null,
                                'unit_name' => (string) $comp['unit_name'],
                                'conversion_value' => (float) $comp['conversion_value'],
                                'quantity' => (float) $comp['quantity'],
                                'base_quantity' => (float) $comp['base_quantity'],
                                'upcharge_amount' => (float) ($comp['upcharge_amount'] ?? 0),
                                'unit_cost' => (float) ($comp['unit_cost'] ?? 0),
                                'total_cogs' => (float) ($comp['total_cogs'] ?? 0),
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }
                }
                if (! empty($modifierInsertRows)) {
                    SalesTransactionItemModifier::query()->insert($modifierInsertRows);
                }
                if (! empty($componentInsertRows)) {
                    SalesTransactionItemComponent::query()->insert($componentInsertRows);
                }
            } else {
                SalesTransactionItem::query()->insert($itemRows);
            }
        }

        return round($totalCogs, 2);
    }

    /**
     * @param  array<int, array<string, mixed>>  $appliedDiscounts
     * @param  array<int, int>  $itemIdByLineIndex
     */
    private function persistAppliedDiscounts(
        int $merchantId,
        SalesTransaction $transaction,
        array $appliedDiscounts,
        array $itemIdByLineIndex,
        mixed $now,
    ): void {
        if (empty($appliedDiscounts) || ! SchemaCache::hasTable('sales_transaction_discounts')) {
            return;
        }

        $rows = [];
        foreach ($appliedDiscounts as $disc) {
            $lineIdx = $disc['line_index'] ?? null;
            $itemId = ($lineIdx !== null && isset($itemIdByLineIndex[(int) $lineIdx]))
                ? $itemIdByLineIndex[(int) $lineIdx]
                : null;

            $rows[] = [
                'merchant_id' => $merchantId,
                'sales_transaction_id' => (int) $transaction->id,
                'sales_transaction_item_id' => $itemId,
                'source_type' => (string) $disc['source_type'],
                'source_id' => $disc['source_id'] !== null ? (int) $disc['source_id'] : null,
                'source_code' => $disc['source_code'] !== null ? (string) $disc['source_code'] : null,
                'name' => (string) $disc['name'],
                'scope' => (string) $disc['scope'],
                'discount_type' => (string) $disc['discount_type'],
                'discount_value' => round((float) ($disc['discount_value'] ?? 0), 2),
                'discount_amount' => round((float) ($disc['discount_amount'] ?? 0), 2),
                'reason_code_id' => ! empty($disc['reason_code_id']) ? (int) $disc['reason_code_id'] : null,
                'reason_note' => $disc['reason_note'] ?? null,
                'authorized_by' => ! empty($disc['authorized_by']) ? (int) $disc['authorized_by'] : null,
                'metadata' => isset($disc['metadata']) ? json_encode($disc['metadata']) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if (! empty($rows)) {
            SalesTransactionDiscount::query()->insert($rows);
        }
    }

    /**
     * Kunci & increment kuota promo secara atomik (diurutkan ID ASC cegah deadlock).
     *
     * @param  array<int, int>  $promotionIds
     */
    private function reservePromotionQuotas(int $merchantId, array $promotionIds): void
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $promotionIds), fn (int $id) => $id > 0)));
        if (empty($cleanIds) || ! SchemaCache::hasTable('promotions')) {
            return;
        }

        sort($cleanIds);

        $promos = Promotion::query()
            ->where('merchant_id', $merchantId)
            ->whereIn('id', $cleanIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($promos as $promo) {
            if ($promo->max_uses_total !== null && (int) $promo->used_count >= (int) $promo->max_uses_total) {
                throw ValidationException::withMessages([
                    'promotions' => "Kuota promo '{$promo->name}' baru saja habis. Silakan muat ulang kalkulasi keranjang.",
                ]);
            }
            $promo->increment('used_count');
        }
    }

    /**
     * Kembalikan kuota promo ketika transaksi selesai di-void.
     */
    private function restorePromotionQuotas(int $merchantId, int $transactionId): void
    {
        if (! SchemaCache::hasTable('promotions') || ! SchemaCache::hasTable('sales_transaction_discounts')) {
            return;
        }

        $promoIds = DB::table('sales_transaction_discounts')
            ->where('merchant_id', $merchantId)
            ->where('sales_transaction_id', $transactionId)
            ->where('source_type', TransactionDiscountSource::Promotion->value)
            ->whereNotNull('source_id')
            ->distinct()
            ->pluck('source_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->values()
            ->all();

        if (empty($promoIds)) {
            return;
        }

        sort($promoIds);

        $promos = Promotion::query()
            ->where('merchant_id', $merchantId)
            ->whereIn('id', $promoIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($promos as $promo) {
            if ((int) $promo->used_count > 0) {
                $promo->decrement('used_count');
            }
        }
    }

    /**
     * Kunci & klaim voucher secara atomik (anti double-spend antar kasir).
     *
     * @param  array<string, mixed>|null  $appliedVoucher
     */
    private function reserveVoucherRedemption(
        int $merchantId,
        int $transactionId,
        ?int $customerId,
        ?array $appliedVoucher,
        Carbon $now,
    ): void {
        if ($appliedVoucher === null || ! SchemaCache::hasTable('vouchers')) {
            return;
        }

        $voucherId = (int) ($appliedVoucher['voucher_id'] ?? 0);
        if ($voucherId <= 0) {
            return;
        }

        $voucher = Voucher::query()
            ->where('merchant_id', $merchantId)
            ->where('id', $voucherId)
            ->lockForUpdate()
            ->first();

        if (! $voucher || ! $voucher->is_active) {
            throw ValidationException::withMessages([
                'voucher_code' => 'Voucher tidak ditemukan atau sudah tidak aktif.',
            ]);
        }

        if ($voucher->total_quota !== null && (int) $voucher->used_count >= (int) $voucher->total_quota) {
            throw ValidationException::withMessages([
                'voucher_code' => "Kuota voucher '{$voucher->name}' baru saja habis.",
            ]);
        }

        if ($voucher->per_customer_limit !== null) {
            if ($customerId === null) {
                throw ValidationException::withMessages([
                    'voucher_code' => "Pilih pelanggan terlebih dahulu untuk memakai voucher '{$voucher->name}'.",
                ]);
            }
            if (SchemaCache::hasTable('voucher_redemptions')) {
                $usedByCustomer = DB::table('voucher_redemptions')
                    ->where('merchant_id', $merchantId)
                    ->where('voucher_id', $voucher->id)
                    ->where('customer_id', $customerId)
                    ->where('status', VoucherRedemptionStatus::Redeemed->value)
                    ->count();
                if ($usedByCustomer >= (int) $voucher->per_customer_limit) {
                    throw ValidationException::withMessages([
                        'voucher_code' => "Pelanggan ini sudah mencapai batas pemakaian voucher '{$voucher->name}'.",
                    ]);
                }
            }
        }

        $voucherCodeId = ! empty($appliedVoucher['voucher_code_id']) ? (int) $appliedVoucher['voucher_code_id'] : null;
        if ($voucherCodeId !== null && SchemaCache::hasTable('voucher_codes')) {
            $codeModel = VoucherCode::query()
                ->where('merchant_id', $merchantId)
                ->where('voucher_id', $voucher->id)
                ->where('id', $voucherCodeId)
                ->lockForUpdate()
                ->first();

            if (! $codeModel || $codeModel->status !== VoucherCodeStatus::Available) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Kode voucher unik ini baru saja digunakan atau dinonaktifkan.',
                ]);
            }

            $codeModel->update([
                'status' => VoucherCodeStatus::Redeemed->value,
                'redeemed_by_customer_id' => $customerId,
                'redeemed_transaction_id' => $transactionId,
                'redeemed_at' => $now,
            ]);
        }

        $voucher->increment('used_count');

        if (SchemaCache::hasTable('voucher_redemptions')) {
            $redemption = new VoucherRedemption([
                'voucher_id' => $voucher->id,
                'voucher_code_id' => $voucherCodeId,
                'sales_transaction_id' => $transactionId,
                'customer_id' => $customerId,
                'code_used' => (string) ($appliedVoucher['code_used'] ?? ''),
                'discount_amount' => round((float) ($appliedVoucher['discount_amount'] ?? 0), 2),
                'status' => VoucherRedemptionStatus::Redeemed->value,
                'redeemed_at' => $now,
            ]);
            $redemption->merchant_id = $merchantId;
            $redemption->save();
        }
    }

    /**
     * Kembalikan kuota & status kode unik voucher saat transaksi selesai di-void.
     */
    private function restoreVoucherRedemptions(int $merchantId, int $transactionId): void
    {
        if (! SchemaCache::hasTable('voucher_redemptions') || ! SchemaCache::hasTable('vouchers')) {
            return;
        }

        $redemptions = VoucherRedemption::query()
            ->where('merchant_id', $merchantId)
            ->where('sales_transaction_id', $transactionId)
            ->where('status', VoucherRedemptionStatus::Redeemed->value)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($redemptions->isEmpty()) {
            return;
        }

        $now = now();
        foreach ($redemptions as $redemption) {
            $redemption->update([
                'status' => VoucherRedemptionStatus::Restored->value,
                'restored_at' => $now,
            ]);

            $voucher = Voucher::query()
                ->where('merchant_id', $merchantId)
                ->where('id', (int) $redemption->voucher_id)
                ->lockForUpdate()
                ->first();

            if ($voucher && (int) $voucher->used_count > 0) {
                $voucher->decrement('used_count');
            }

            if ($redemption->voucher_code_id !== null && SchemaCache::hasTable('voucher_codes')) {
                $codeModel = VoucherCode::query()
                    ->where('merchant_id', $merchantId)
                    ->where('id', (int) $redemption->voucher_code_id)
                    ->lockForUpdate()
                    ->first();

                if ($codeModel && $codeModel->status === VoucherCodeStatus::Redeemed) {
                    $codeModel->update([
                        'status' => VoucherCodeStatus::Available->value,
                        'redeemed_by_customer_id' => null,
                        'redeemed_transaction_id' => null,
                        'redeemed_at' => null,
                    ]);
                }
            }
        }
    }

    private function loadFullRelations(
        SalesTransaction $transaction,
        bool $loadModifiers = true,
        bool $loadComponents = true,
        bool $loadAppliedDiscounts = true,
    ): SalesTransaction {
        $relations = [
            'branch:id,name',
            'warehouse:id,name',
            'items',
            'payments',
        ];
        if (! $transaction->relationLoaded('creator') && $transaction->created_by !== null) {
            $relations[] = 'creator:id,name';
        }
        if (! $transaction->relationLoaded('cashierShift') && $transaction->cashier_shift_id !== null) {
            $relations[] = 'cashierShift:id,shift_number,status';
        }
        if (! $transaction->relationLoaded('customer') && $transaction->customer_id !== null) {
            $relations[] = 'customer:id,code,name,phone';
        }
        if (! $transaction->relationLoaded('voider') && $transaction->voided_by !== null) {
            $relations[] = 'voider:id,name';
        }
        if ($loadModifiers && SchemaCache::hasTable('sales_transaction_item_modifiers')) {
            $relations[] = 'items.modifiers';
        }
        if ($loadComponents && SchemaCache::hasTable('sales_transaction_item_components')) {
            $relations[] = 'items.components';
        }
        if (! $transaction->relationLoaded('diningTable') && $transaction->dining_table_id !== null && SchemaCache::hasTable('dining_tables')) {
            $relations[] = 'diningTable:id,code,name';
        }
        if ($loadAppliedDiscounts && ! $transaction->relationLoaded('appliedDiscounts') && SchemaCache::hasTable('sales_transaction_discounts')) {
            $relations[] = SchemaCache::hasTable('reason_codes')
                ? 'appliedDiscounts.reasonCode:id,code,name'
                : 'appliedDiscounts';
            $relations[] = 'appliedDiscounts.authorizer:id,name';
        }

        return $transaction->load($relations);
    }

    private function assertValidPriceList(int $merchantId, ?int $priceListId): void
    {
        if ($priceListId === null || ! SchemaCache::hasTable('price_lists')) {
            return;
        }

        $exists = DB::table('price_lists')
            ->where('id', $priceListId)
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'price_list_id' => 'Daftar harga tidak valid atau tidak aktif.',
            ]);
        }
    }
}
