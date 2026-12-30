<?php

namespace Modules\Purchase\Services;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Enums\CashTransactionType;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Services\CashLedgerService;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\Inventory\Enums\MutationType;
use Modules\Inventory\Services\StockBatchService;
use Modules\Inventory\Services\StockService;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Enums\PaymentMethod;
use Modules\Purchase\Enums\SettlementMethod;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\GoodsReceiptItem;
use Modules\Purchase\Models\PurchaseInvoice;
use Modules\Purchase\Models\PurchaseReturn;
use Spatie\QueryBuilder\AllowedFilter;

/**
 * Service untuk mengelola siklus hidup Dokumen Retur Pembelian (Purchase Return - DEC-10).
 */
class PurchaseReturnService
{
    private const HEADER_FIELDS = [
        'branch_id', 'supplier_id', 'warehouse_id', 'goods_receipt_id',
        'purchase_invoice_id', 'return_date', 'settlement_method',
        'refund_method', 'refund_cash_bank_account_id', 'refund_account_name', 'refund_reference_number', 'refund_received_at',
        'reason_code', 'notes',
    ];

    public function __construct(
        private readonly PurchaseDocumentNumberService $numbers,
        private readonly StockService $stockService,
        private readonly StockBatchService $stockBatches,
        private readonly PurchasePaymentService $payments,
        private readonly SupplierCreditService $supplierCredits,
        private readonly CashLedgerService $cashLedger,
    ) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $config = new DataTableConfig(
            allowedFilters: [
                AllowedFilter::exact('status'),
                AllowedFilter::exact('supplier_id'),
                AllowedFilter::exact('warehouse_id'),
                AllowedFilter::exact('branch_id'),
                AllowedFilter::exact('settlement_method'),
            ],
            allowedSorts: ['document_number', 'return_date', 'grand_total', 'created_at'],
            searchableColumns: ['document_number', 'notes'],
            defaultSort: '-return_date',
        );

        return ServerSideTable::paginate(
            PurchaseReturn::query()
                ->with([
                    'supplier:id,name,code',
                    'warehouse:id,name,code',
                    'goodsReceipt:id,document_number',
                ])
                ->withCount('items'),
            $config,
            $request
        );
    }

    private const DETAIL_RELATIONS = [
        'supplier:id,name,code,payment_term_days,phone,email',
        'warehouse:id,name,code',
        'branch:id,name',
        'goodsReceipt:id,document_number,receipt_date,created_at',
        'purchaseInvoice:id,document_number',
        'items.productVariant.product:id,name',
        'items.unit:id,name,code',
    ];

    public function find(int $id): PurchaseReturn
    {
        return PurchaseReturn::query()
            ->with(self::DETAIL_RELATIONS)
            ->findOrFail($id);
    }

    public function loadDetail(PurchaseReturn $return): PurchaseReturn
    {
        return $return->load(self::DETAIL_RELATIONS);
    }

    public function create(array $data, array $items): PurchaseReturn
    {
        return DB::transaction(function () use ($data, $items) {
            $merchantId = MerchantContext::id();
            abort_unless($merchantId, 403, 'Merchant context is required.');

            $receipt = $this->loadReceiptForReturn((int) $data['goods_receipt_id']);
            $this->assertReturnDateValid($receipt, $data['return_date'] ?? null);
            $prepared = $this->prepareItems($receipt, $items);
            $header = $this->normalizeHeaderData($data, $receipt);

            $return = new PurchaseReturn;
            $return->fill(array_merge(
                $header,
                [
                    'document_number' => $this->numbers->generate('purchase_return'),
                    'subtotal' => $prepared['subtotal'],
                    'tax_amount' => $prepared['tax_amount'],
                    'grand_total' => $prepared['grand_total'],
                ]
            ));
            $return->save();

            $return->items()->createMany($prepared['items']);

            return $return->load('items');
        });
    }

    public function update(PurchaseReturn|int $return, array $data, array $items): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $data, $items) {
            $return = $this->lock($return);

            if (! $return->status->isEditable()) {
                throw new PurchaseRuleException('Hanya retur berstatus draft yang dapat diubah.');
            }

            $receipt = $this->loadReceiptForReturn((int) $data['goods_receipt_id']);
            $this->assertReturnDateValid($receipt, $data['return_date'] ?? null);
            $prepared = $this->prepareItems($receipt, $items, ignoreReturnId: $return->id);
            $header = $this->normalizeHeaderData($data, $receipt);

            $return->fill(array_merge(
                $header,
                [
                    'subtotal' => $prepared['subtotal'],
                    'tax_amount' => $prepared['tax_amount'],
                    'grand_total' => $prepared['grand_total'],
                ]
            ))->save();

            $return->items()->delete();
            $return->items()->createMany($prepared['items']);

            return $return->load('items');
        });
    }

    public function delete(PurchaseReturn|int $return): void
    {
        DB::transaction(function () use ($return) {
            $return = $this->lock($return);

            if (! $return->status->isEditable()) {
                throw new PurchaseRuleException('Hanya retur berstatus draft yang dapat dihapus. Retur yang sudah diposting dibatalkan (void).');
            }

            $return->delete();
        });
    }

    public function post(PurchaseReturn|int $return): PurchaseReturn
    {
        return DB::transaction(function () use ($return) {
            // Urutan kunci diseragamkan dengan PurchaseInvoiceService::post() untuk mencegah AB-BA deadlock:
            // purchase_invoices -> goods_receipts -> purchase_returns -> warehouse_stocks -> stock_batches.
            $returnId = $return instanceof PurchaseReturn ? $return->id : $return;
            $peek = PurchaseReturn::query()->select(['id', 'goods_receipt_id', 'settlement_method'])->findOrFail($returnId);
            $peekInvoiceId = GoodsReceipt::query()->whereKey($peek->goods_receipt_id)->value('purchase_invoice_id');

            $lockedInvoice = null;
            if ($peek->settlement_method === SettlementMethod::InvoiceDeduction && $peekInvoiceId) {
                $lockedInvoice = PurchaseInvoice::query()
                    ->where('id', $peekInvoiceId)
                    ->lockForUpdate()
                    ->first();
            }

            $receipt = $this->loadReceiptForReturn((int) $peek->goods_receipt_id);
            $return = $this->lock($returnId, withItems: true);

            // Guard TOCTOU: jika update() paralel mengubah goods_receipt_id sebelum lock(), kunci ulang GR yang sebenarnya.
            if ((int) $return->goods_receipt_id !== (int) $peek->goods_receipt_id) {
                $receipt = $this->loadReceiptForReturn((int) $return->goods_receipt_id);
            }

            if ($return->status !== DocumentStatus::Draft) {
                throw new PurchaseRuleException('Hanya retur berstatus draft yang dapat diposting.');
            }

            if ($return->items->isEmpty()) {
                throw new PurchaseRuleException('Dokumen retur tidak memiliki item untuk dikembalikan.');
            }

            // Validasi sisa kuantitas receipt kembali saat transaksi terkunci
            $this->validateReturnableQuantities($receipt, $return->items, ignoreReturnId: $return->id);

            // DEC-07: Urutkan deterministik (product_variant_id asc, id asc) sebelum mengunci baris stok
            $items = $return->items->sortBy([['product_variant_id', 'asc'], ['id', 'asc']]);
            $expiryDatesByGrItem = $this->loadReceiptItemExpiryDates($items->pluck('goods_receipt_item_id')->all());
            $hasBatchTable = Schema::hasTable('stock_batches');

            foreach ($items as $item) {
                // DEC-08 & DEC-10: Berikan reversedUnitCost sebesar HPP masuk aslinya
                $this->stockService->recordMutation(
                    warehouseId: (int) $return->warehouse_id,
                    productVariantId: (int) $item->product_variant_id,
                    baseQuantity: -(float) $item->base_quantity,
                    mutationType: MutationType::PurchaseReturn->value,
                    referenceType: 'purchase_return',
                    referenceId: (int) $return->id,
                    referenceNumber: $return->document_number,
                    notes: 'Retur: '.($item->reason ?: $return->notes),
                    reversedUnitCost: (float) $item->unit_cost,
                );

                if ($hasBatchTable) {
                    $this->stockBatches->deductForReturn(
                        warehouseId: (int) $return->warehouse_id,
                        productVariantId: (int) $item->product_variant_id,
                        baseQuantity: (float) $item->base_quantity,
                        preferredExpiryDates: $expiryDatesByGrItem[(int) $item->goods_receipt_item_id] ?? [],
                    );
                }
            }

            // Jika settlement_method adalah potong faktur dan faktur sudah ada, hubungkan dan otomatis potong sisa hutang faktur
            if ($return->settlement_method === SettlementMethod::InvoiceDeduction && $receipt->purchase_invoice_id) {
                $return->purchase_invoice_id = $receipt->purchase_invoice_id;

                $invoice = ($lockedInvoice && (int) $lockedInvoice->id === (int) $receipt->purchase_invoice_id)
                    ? $lockedInvoice
                    : PurchaseInvoice::query()
                        ->where('id', $receipt->purchase_invoice_id)
                        ->lockForUpdate()
                        ->first();

                if ($invoice && $invoice->status === DocumentStatus::Posted) {
                    $balance = bcsub((string) $invoice->grand_total, (string) $invoice->paid_amount, 4);
                    $returnTotal = $this->formatDecimal($return->grand_total);

                    if (bccomp($returnTotal, '0', 4) > 0) {
                        if (bccomp($returnTotal, $balance, 4) > 0) {
                            $balanceDisplay = number_format((float) $balance, 0, ',', '.');
                            $returnDisplay = number_format((float) $returnTotal, 0, ',', '.');
                            throw new PurchaseRuleException(
                                "Sisa hutang faktur {$invoice->document_number} (Rp {$balanceDisplay}) tidak mencukupi untuk pemotongan penuh retur sebesar Rp {$returnDisplay}. Ubah metode penyelesaian ke Saldo Deposit Supplier atau Refund Kas/Transfer."
                            );
                        }

                        $payment = $this->payments->create(
                            [
                                'supplier_id' => $return->supplier_id,
                                'payment_date' => $return->return_date?->toDateString() ?? today()->toDateString(),
                                'payment_method' => PaymentMethod::DebitNote->value,
                                'reference_number' => $return->document_number,
                                'notes' => "Pemotongan faktur dari Retur Pembelian {$return->document_number}",
                            ],
                            [
                                [
                                    'purchase_invoice_id' => $invoice->id,
                                    'amount' => $returnTotal,
                                ],
                            ],
                            allowSystemDebitNote: true,
                        );
                        $return->purchase_payment_id = $payment->id;
                    }
                }
            }

            // Jika settlement_method adalah saldo kredit/deposit supplier (GAP-PURCHASE-03), tambahkan ke ledger saldo kredit
            if ($return->settlement_method === SettlementMethod::CreditBalance && bccomp((string) $return->grand_total, '0', 4) > 0) {
                $this->supplierCredits->recordMutation(
                    supplierId: (int) $return->supplier_id,
                    amount: (string) $return->grand_total,
                    mutationType: 'purchase_return_credit',
                    referenceType: 'purchase_return',
                    referenceId: (int) $return->id,
                    referenceNumber: $return->document_number,
                    notes: "Saldo kredit dari Retur Pembelian {$return->document_number}",
                    mutatedAt: $return->return_date ?? now(),
                );
            }

            // Jika settlement_method adalah pengembalian dana tunai/transfer (GAP-PURCHASE-02 Fase 1 & 2),
            // catat nilai refund, metode, akun tujuan, nomor referensi, tanggal penerimaan dana, serta mutasi Kas & Bank.
            if ($return->settlement_method === SettlementMethod::CashRefund && bccomp((string) $return->grand_total, '0', 4) > 0) {
                $refundMethod = $return->refund_method ?: 'cash';
                $refundAccountId = Schema::hasColumn('purchase_returns', 'refund_cash_bank_account_id') && $return->refund_cash_bank_account_id
                    ? (int) $return->refund_cash_bank_account_id
                    : $this->cashLedger->resolveDefaultAccountId((int) $return->merchant_id, $refundMethod);

                $fillData = [
                    'refund_method' => $refundMethod,
                    'refund_received_at' => $return->refund_received_at ?? $return->return_date ?? today(),
                    'refund_amount' => $return->grand_total,
                ];
                if (Schema::hasColumn('purchase_returns', 'refund_cash_bank_account_id') && $refundAccountId) {
                    $fillData['refund_cash_bank_account_id'] = $refundAccountId;
                }
                $return->forceFill($fillData);

                if ($refundAccountId && Schema::hasTable('cash_transactions')) {
                    $this->cashLedger->recordMutation(
                        accountId: $refundAccountId,
                        direction: 'in',
                        type: CashTransactionType::PurchaseRefund,
                        amount: (float) $return->grand_total,
                        branchId: $return->branch_id ? (int) $return->branch_id : null,
                        category: 'Refund Retur Pembelian',
                        description: "Penerimaan refund retur pembelian {$return->document_number}",
                        referenceType: 'purchase_return',
                        referenceId: (int) $return->id,
                        referenceNumber: (string) $return->document_number,
                    );
                }
            }

            $return->forceFill([
                'status' => DocumentStatus::Posted,
                'posted_at' => now(),
                'posted_by' => auth('merchant')->id(),
            ])->save();

            return $return;
        });
    }

    public function void(PurchaseReturn|int $return, string $reason): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $reason) {
            $return = $this->lock($return, withItems: true);

            if (! $return->status->canVoid()) {
                throw new PurchaseRuleException('Hanya retur berstatus diposting yang dapat di-void.');
            }

            // DEC-07: Urutkan deterministik
            $items = $return->items->sortBy([['product_variant_id', 'asc'], ['id', 'asc']]);
            $expiryDatesByGrItem = $this->loadReceiptItemExpiryDates($items->pluck('goods_receipt_item_id')->all());
            $hasBatchTable = Schema::hasTable('stock_batches');

            foreach ($items as $item) {
                // Kembalikan stok ke gudang (mutasi masuk pembalik retur)
                $this->stockService->recordMutation(
                    warehouseId: (int) $return->warehouse_id,
                    productVariantId: (int) $item->product_variant_id,
                    baseQuantity: (float) $item->base_quantity,
                    mutationType: MutationType::PurchaseReturnVoid->value,
                    referenceType: 'purchase_return',
                    referenceId: (int) $return->id,
                    referenceNumber: $return->document_number,
                    notes: "Void Retur {$return->document_number}: {$reason}",
                    incomingUnitCost: (float) $item->unit_cost,
                );

                if ($hasBatchTable) {
                    $this->stockBatches->restoreForReturnVoid(
                        warehouseId: (int) $return->warehouse_id,
                        productVariantId: (int) $item->product_variant_id,
                        baseQuantity: (float) $item->base_quantity,
                        preferredExpiryDates: $expiryDatesByGrItem[(int) $item->goods_receipt_item_id] ?? [],
                    );
                }
            }

            // Jika retur ini pernah memotong faktur (punya purchase_payment_id), batalkan alokasi pembayaran tersebut
            if ($return->purchase_payment_id) {
                $this->payments->void(
                    $return->purchase_payment_id,
                    "Pembatalan retur pembelian {$return->document_number}: {$reason}",
                    allowSystemDebitNote: true
                );
                $return->purchase_payment_id = null;
            }

            // Jika retur ini menambah saldo kredit/deposit supplier, tarik kembali saldonya
            // (otomatis gagal 422 jika saldo kredit sudah terpakai untuk pembayaran faktur lain).
            if ($return->settlement_method === SettlementMethod::CreditBalance && bccomp((string) $return->grand_total, '0', 4) > 0) {
                $this->supplierCredits->recordMutation(
                    supplierId: (int) $return->supplier_id,
                    amount: '-'.bcadd((string) $return->grand_total, '0', 4),
                    mutationType: 'purchase_return_credit_void',
                    referenceType: 'purchase_return',
                    referenceId: (int) $return->id,
                    referenceNumber: $return->document_number,
                    notes: "Void Retur Pembelian {$return->document_number}: {$reason}",
                    mutatedAt: now(),
                );
            }

            if ($return->settlement_method === SettlementMethod::CashRefund) {
                if (Schema::hasTable('cash_transactions')) {
                    $this->cashLedger->reverseByReference('purchase_return', (int) $return->id, $reason);
                }
                $return->forceFill(['refund_amount' => null]);
            }

            $return->forceFill([
                'status' => DocumentStatus::Voided,
                'voided_at' => now(),
                'voided_by' => auth('merchant')->id(),
                'void_reason' => $reason,
            ])->save();

            return $return;
        });
    }

    /**
     * Mengambil daftar GoodsReceipt yang sudah posted dan masih memiliki sisa kuantitas untuk diretur.
     */
    public function getReturnableReceipts(Request $request): Collection
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $likeOp = DB::getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $activeStatuses = [DocumentStatus::Draft->value, DocumentStatus::Posted->value];

        $query = GoodsReceipt::query()
            ->where('status', DocumentStatus::Posted->value)
            ->whereExists(function ($sub) use ($merchantId, $activeStatuses) {
                $sub->selectRaw('1')
                    ->from('goods_receipt_items as gri')
                    ->whereColumn('gri.goods_receipt_id', 'goods_receipts.id')
                    ->where('gri.merchant_id', $merchantId)
                    ->whereRaw(
                        'gri.unit_quantity > COALESCE((SELECT SUM(pri.unit_quantity) FROM purchase_return_items pri INNER JOIN purchase_returns pr ON pr.id = pri.purchase_return_id WHERE pri.goods_receipt_item_id = gri.id AND pr.merchant_id = ? AND pri.merchant_id = ? AND pr.status IN (?, ?) AND pr.deleted_at IS NULL), 0)',
                        [$merchantId, $merchantId, $activeStatuses[0], $activeStatuses[1]]
                    );
            })
            ->with(['supplier:id,name,code', 'warehouse:id,name,code'])
            ->orderByDesc('receipt_date')
            ->orderByDesc('id');

        if ($receiptId = $request->integer('receipt_id')) {
            $query->where('id', $receiptId);
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search, $likeOp) {
                $q->where('document_number', $likeOp, "%{$search}%")
                    ->orWhereHas('supplier', fn ($sq) => $sq->where('name', $likeOp, "%{$search}%"));
            });
        }

        if ($supplierId = $request->input('supplier_id')) {
            $query->where('supplier_id', $supplierId);
        }

        if ($warehouseId = $request->input('warehouse_id')) {
            $query->where('warehouse_id', $warehouseId);
        }

        return $query->limit(50)->get(['id', 'document_number', 'supplier_id', 'warehouse_id', 'receipt_date', 'created_at', 'grand_total']);
    }

    /**
     * Mengambil item GoodsReceipt beserta sisa kuantitas yang masih dapat diretur.
     */
    public function getReceiptReturnableItems(int $receiptId, ?int $ignoreReturnId = null): array
    {
        $receipt = $this->loadReceiptForReturn($receiptId, lock: false);
        $receipt->load(['items.productVariant.product:id,name', 'items.unit:id,name,code']);

        $returnedQuantities = $this->getReturnedQuantities($receipt->id, $ignoreReturnId);

        return $receipt->items->map(function (GoodsReceiptItem $item) use ($returnedQuantities) {
            $receivedStr = $this->formatDecimal($item->unit_quantity);
            $alreadyReturnedStr = $this->formatDecimal($returnedQuantities[$item->id] ?? '0');
            $remainingStr = bcsub($receivedStr, $alreadyReturnedStr, 4);
            if (bccomp($remainingStr, '0', 4) < 0) {
                $remainingStr = '0.0000';
            }

            $grLineTotalStr = bcadd($this->formatDecimal($item->subtotal), $this->formatDecimal($item->tax_amount), 4);
            $netUnitTotal = bccomp($receivedStr, '0', 4) > 0
                ? (float) $this->roundHalfUp(bcdiv($grLineTotalStr, $receivedStr, 10))
                : (float) $item->unit_price;

            return [
                'goods_receipt_item_id' => $item->id,
                'product_variant_id' => $item->product_variant_id,
                'product_name' => $item->productVariant?->product?->name ?? 'Produk',
                'variant_name' => $item->productVariant?->name ?? '',
                'sku' => $item->productVariant?->sku ?? '',
                'unit_id' => $item->unit_id,
                'unit_name' => $item->unit?->name ?? '',
                'conversion_rate' => (float) $item->conversion_rate,
                'received_unit_quantity' => (float) $receivedStr,
                'already_returned_unit_quantity' => (float) $alreadyReturnedStr,
                'available_unit_quantity' => (float) $remainingStr,
                'unit_price' => (float) $item->unit_price,
                'net_unit_total' => $netUnitTotal,
                'unit_cost' => (float) $item->unit_cost,
                'tax_rate' => (float) $item->tax_rate,
            ];
        })->values()->toArray();
    }

    private function loadReceiptForReturn(int $receiptId, bool $lock = true): GoodsReceipt
    {
        $query = GoodsReceipt::query()->with('items');
        if ($lock) {
            $query->lockForUpdate();
        }
        $receipt = $query->findOrFail($receiptId);

        if ($receipt->status !== DocumentStatus::Posted) {
            throw new PurchaseRuleException('Hanya penerimaan berstatus Posted yang dapat diretur.');
        }

        return $receipt;
    }

    private function assertReturnDateValid(GoodsReceipt $receipt, mixed $returnDate): void
    {
        if (! $receipt->receipt_date || ! $returnDate) {
            return;
        }

        $retDate = Carbon::parse($returnDate)->toDateString();
        $recDate = $receipt->receipt_date->toDateString();

        if ($retDate < $recDate) {
            throw ValidationException::withMessages([
                'return_date' => "Tanggal retur ({$retDate}) tidak boleh sebelum tanggal penerimaan barang ({$recDate}).",
            ]);
        }
    }

    private function normalizeHeaderData(array $data, GoodsReceipt $receipt): array
    {
        $header = Arr::only($data, self::HEADER_FIELDS);
        $settlement = $header['settlement_method'] ?? SettlementMethod::InvoiceDeduction->value;

        if ($settlement !== SettlementMethod::CashRefund->value) {
            $header['refund_method'] = null;
            $header['refund_account_name'] = null;
            $header['refund_reference_number'] = null;
            $header['refund_received_at'] = null;
            $header['refund_amount'] = null;
        }

        return array_merge($header, [
            'supplier_id' => $receipt->supplier_id,
            'warehouse_id' => $receipt->warehouse_id,
            'branch_id' => $receipt->branch_id ?? ($data['branch_id'] ?? null),
            'purchase_invoice_id' => $receipt->purchase_invoice_id,
        ]);
    }

    private function lock(PurchaseReturn|int $return, bool $withItems = false): PurchaseReturn
    {
        $id = $return instanceof PurchaseReturn ? $return->id : $return;
        $query = PurchaseReturn::query()->lockForUpdate();

        if ($withItems) {
            $query->with('items');
        }

        return $query->findOrFail($id);
    }

    private function prepareItems(GoodsReceipt $receipt, array $itemsInput, ?int $ignoreReturnId = null): array
    {
        if (empty($itemsInput)) {
            throw ValidationException::withMessages(['items' => 'Retur harus memiliki minimal satu item.']);
        }

        $receiptItems = $receipt->items->keyBy('id');
        $returnedSummary = $this->getReturnedSummary($receipt->id, $ignoreReturnId);

        $prepared = [];
        $seenReceiptItemIds = [];
        $subtotal = '0';
        $taxAmount = '0';
        $grandTotal = '0';

        foreach ($itemsInput as $index => $line) {
            $receiptItemId = (int) ($line['goods_receipt_item_id'] ?? 0);
            if (isset($seenReceiptItemIds[$receiptItemId])) {
                throw ValidationException::withMessages([
                    "items.{$index}.goods_receipt_item_id" => 'Item penerimaan yang sama tidak boleh diduplikasi dalam satu dokumen retur.',
                ]);
            }
            $seenReceiptItemIds[$receiptItemId] = true;

            $grItem = $receiptItems->get($receiptItemId);

            if (! $grItem) {
                throw ValidationException::withMessages([
                    "items.{$index}.goods_receipt_item_id" => 'Item tidak ditemukan pada dokumen penerimaan yang dipilih.',
                ]);
            }

            $unitQtyStr = $this->formatDecimal($line['unit_quantity'] ?? '0');
            if (bccomp($unitQtyStr, '0', 4) <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_quantity" => 'Jumlah retur harus lebih besar dari 0.',
                ]);
            }

            $prevSummary = $returnedSummary[$grItem->id] ?? [
                'qty' => '0.0000',
                'subtotal' => '0.0000',
                'tax_amount' => '0.0000',
            ];
            $grUnitQtyStr = $this->formatDecimal($grItem->unit_quantity);
            $alreadyReturnedStr = $prevSummary['qty'];
            $maxReturnableStr = bcsub($grUnitQtyStr, $alreadyReturnedStr, 4);
            if (bccomp($maxReturnableStr, '0', 4) < 0) {
                $maxReturnableStr = '0.0000';
            }

            if (bccomp($unitQtyStr, $maxReturnableStr, 4) > 0) {
                $unitQtyDisplay = rtrim(rtrim($unitQtyStr, '0'), '.');
                $maxDisplay = rtrim(rtrim($maxReturnableStr, '0'), '.');
                throw ValidationException::withMessages([
                    "items.{$index}.unit_quantity" => "Jumlah retur ({$unitQtyDisplay}) melebihi sisa penerimaan yang dapat diretur ({$maxDisplay}).",
                ]);
            }

            $conversionRateStr = $this->formatDecimal($grItem->conversion_rate);
            $baseQtyStr = $this->roundHalfUp(bcmul($unitQtyStr, $conversionRateStr, 10));

            // Hitung proporsional dari kolom ternormalisasi eksklusif pada goods_receipt_items
            // (sudah memperhitungkan diskon item, alokasi diskon header, dan ekstraksi pajak inklusif).
            // Bila retur menghabiskan 100% sisa qty item GR, serap selisih pembulatan (final remainder)
            // agar total kumulatif retur bertahap selalu sama persis dengan nilai GR item.
            $grSubtotalStr = $this->formatDecimal($grItem->subtotal);
            $grTaxAmountStr = $this->formatDecimal($grItem->tax_amount);
            $grLineTotalStr = bcadd($grSubtotalStr, $grTaxAmountStr, 4);

            if (bccomp($unitQtyStr, $maxReturnableStr, 4) === 0) {
                $lineSubtotalStr = bcsub($grSubtotalStr, $prevSummary['subtotal'], 4);
                $lineTaxStr = bcsub($grTaxAmountStr, $prevSummary['tax_amount'], 4);
                if (bccomp($lineSubtotalStr, '0', 4) < 0) {
                    $lineSubtotalStr = '0.0000';
                }
                if (bccomp($lineTaxStr, '0', 4) < 0) {
                    $lineTaxStr = '0.0000';
                }
                $lineTotalStr = bcadd($lineSubtotalStr, $lineTaxStr, 4);
            } else {
                $ratio = bcdiv($unitQtyStr, $grUnitQtyStr, 10);
                $lineTotalStr = $this->roundHalfUp(bcmul($grLineTotalStr, $ratio, 10));
                $lineSubtotalStr = $this->roundHalfUp(bcmul($grSubtotalStr, $ratio, 10));
                $lineTaxStr = bcsub($lineTotalStr, $lineSubtotalStr, 4);
                if (bccomp($lineTaxStr, '0', 4) < 0) {
                    $lineTaxStr = '0.0000';
                    $lineSubtotalStr = $lineTotalStr;
                }
            }

            $returnedSummary[$grItem->id] = [
                'qty' => bcadd($alreadyReturnedStr, $unitQtyStr, 4),
                'subtotal' => bcadd($prevSummary['subtotal'], $lineSubtotalStr, 4),
                'tax_amount' => bcadd($prevSummary['tax_amount'], $lineTaxStr, 4),
            ];

            $prepared[] = [
                'goods_receipt_item_id' => $grItem->id,
                'product_variant_id' => $grItem->product_variant_id,
                'unit_id' => $grItem->unit_id,
                'unit_quantity' => $unitQtyStr,
                'conversion_rate' => $conversionRateStr,
                'base_quantity' => $baseQtyStr,
                'unit_price' => $this->formatDecimal($grItem->unit_price),
                'unit_cost' => $this->formatDecimal($grItem->unit_cost),
                'subtotal' => $lineSubtotalStr,
                'tax_rate' => $this->formatDecimal($grItem->tax_rate),
                'tax_amount' => $lineTaxStr,
                'line_total' => $lineTotalStr,
                'reason' => $line['reason'] ?? null,
            ];

            $subtotal = bcadd($subtotal, $lineSubtotalStr, 4);
            $taxAmount = bcadd($taxAmount, $lineTaxStr, 4);
            $grandTotal = bcadd($grandTotal, $lineTotalStr, 4);
        }

        return [
            'items' => $prepared,
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'grand_total' => $grandTotal,
        ];
    }

    private function validateReturnableQuantities(GoodsReceipt $receipt, Collection $items, ?int $ignoreReturnId = null): void
    {
        $returnedQuantities = $this->getReturnedQuantities($receipt->id, $ignoreReturnId);
        $receiptItems = $receipt->items->keyBy('id');
        $requestedByReceiptItem = [];

        foreach ($items as $item) {
            $grItem = $receiptItems->get($item->goods_receipt_item_id);
            if (! $grItem) {
                throw new PurchaseRuleException('Item penerimaan tidak valid.');
            }

            $grItemId = (int) $grItem->id;
            $qtyStr = $this->formatDecimal($item->unit_quantity);
            $requestedByReceiptItem[$grItemId] = bcadd($requestedByReceiptItem[$grItemId] ?? '0.0000', $qtyStr, 4);
        }

        foreach ($requestedByReceiptItem as $grItemId => $totalRequestedStr) {
            $grItem = $receiptItems->get($grItemId);
            $grUnitQtyStr = $this->formatDecimal($grItem->unit_quantity);
            $alreadyReturnedStr = $this->formatDecimal($returnedQuantities[$grItemId] ?? '0');
            $maxReturnableStr = bcsub($grUnitQtyStr, $alreadyReturnedStr, 4);
            if (bccomp($maxReturnableStr, '0', 4) < 0) {
                $maxReturnableStr = '0.0000';
            }

            if (bccomp($totalRequestedStr, $maxReturnableStr, 4) > 0) {
                throw new PurchaseRuleException("Jumlah retur untuk item {$grItemId} melebihi sisa yang dapat diretur.");
            }
        }
    }

    /**
     * Menghitung total kuantitas yang sudah diretur (dari draft dan posted return) per goods_receipt_item.
     *
     * @return array<int, string>
     */
    private function getReturnedQuantities(int $receiptId, ?int $ignoreReturnId = null): array
    {
        return array_map(
            fn (array $row) => $row['qty'],
            $this->getReturnedSummary($receiptId, $ignoreReturnId)
        );
    }

    /**
     * Menghitung agregasi qty, subtotal, dan tax_amount yang sudah diretur (draft + posted)
     * per goods_receipt_item untuk mencegah rounding drift saat retur parsial bertahap.
     *
     * @return array<int, array{qty: string, subtotal: string, tax_amount: string}>
     */
    private function getReturnedSummary(int $receiptId, ?int $ignoreReturnId = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $query = DB::table('purchase_return_items as pri')
            ->join('purchase_returns as pr', 'pr.id', '=', 'pri.purchase_return_id')
            ->where('pr.merchant_id', $merchantId)
            ->where('pri.merchant_id', $merchantId)
            ->where('pr.goods_receipt_id', $receiptId)
            ->whereIn('pr.status', [DocumentStatus::Draft->value, DocumentStatus::Posted->value])
            ->whereNull('pr.deleted_at');

        if ($ignoreReturnId !== null) {
            $query->where('pr.id', '<>', $ignoreReturnId);
        }

        $rows = $query
            ->groupBy('pri.goods_receipt_item_id')
            ->selectRaw('pri.goods_receipt_item_id, SUM(pri.unit_quantity) as total_qty, SUM(pri.subtotal) as total_subtotal, SUM(pri.tax_amount) as total_tax')
            ->get();

        $summary = [];
        foreach ($rows as $row) {
            $summary[(int) $row->goods_receipt_item_id] = [
                'qty' => $this->formatDecimal($row->total_qty),
                'subtotal' => $this->formatDecimal($row->total_subtotal),
                'tax_amount' => $this->formatDecimal($row->total_tax),
            ];
        }

        return $summary;
    }

    /**
     * Memuat daftar expiry_date milik goods_receipt_item_batches secara batch (bebas N+1).
     *
     * @param  list<int>  $grItemIds
     * @return array<int, list<string>>
     */
    private function loadReceiptItemExpiryDates(array $grItemIds): array
    {
        if ($grItemIds === [] || ! Schema::hasTable('goods_receipt_item_batches')) {
            return [];
        }

        $merchantId = MerchantContext::id();
        if (! $merchantId) {
            return [];
        }

        return DB::table('goods_receipt_item_batches')
            ->where('merchant_id', $merchantId)
            ->whereIn('goods_receipt_item_id', array_values(array_unique($grItemIds)))
            ->whereNotNull('expiry_date')
            ->orderBy('expiry_date')
            ->get(['goods_receipt_item_id', 'expiry_date'])
            ->groupBy('goods_receipt_item_id')
            ->map(fn ($rows) => $rows->pluck('expiry_date')->map(fn ($d) => (string) $d)->unique()->values()->all())
            ->all();
    }

    /** Format nilai numerik ke string desimal skala 4 dengan pembulatan HALF-UP (DEC-06). */
    private function formatDecimal(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.0000';
        }

        $str = is_string($value) ? trim($value) : number_format((float) $value, 10, '.', '');
        if (! preg_match('/^-?\d+(\.\d+)?$/', $str)) {
            return '0.0000';
        }

        return $this->roundHalfUp($str);
    }

    private function roundHalfUp(string $value): string
    {
        $half = '0.00005';

        return bccomp($value, '0', 10) >= 0
            ? bcadd($value, $half, 4)
            : bcsub($value, $half, 4);
    }
}
