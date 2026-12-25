<?php

declare(strict_types=1);

namespace Modules\ExtPurchaseRequest\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Modules\Core\Helpers\MerchantContext;
use Modules\ExtPurchaseRequest\Enums\PurchaseRequestStatus;
use Modules\ExtPurchaseRequest\Models\PurchaseRequest;
use Modules\ExtPurchaseRequest\Models\PurchaseRequestItem;
use Modules\ExtPurchaseRequest\Models\PurchaseRequestOrderLink;
use Modules\Purchase\Contracts\PurchaseOrderRequestLinkResolver;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\PurchaseOrder;

/**
 * Menjaga hubungan item PR <-> item PO beserta pembukuan qty yang sudah dipesan.
 *
 * Dipisahkan dari PurchaseRequestService agar TIDAK ada ketergantungan melingkar.
 * Semua method mutasi WAJIB dipanggil di dalam DB::transaction() pemanggilnya.
 */
class PurchaseRequestOrderLinker implements PurchaseOrderRequestLinkResolver
{
    /**
     * Hubungkan item PR ke item PO: qty dipesan item PR bertambah, link dibuat, status PR dihitung ulang.
     *
     * @param  list<array{purchase_request_item_id:int, purchase_order_item_id:int, base_quantity:string}>  $allocations
     */
    public function link(array $allocations): void
    {
        if ($allocations === []) {
            return;
        }

        $this->assertInTransaction();
        $this->requireMerchant();

        $itemIds = array_values(array_unique(array_map(static fn (array $a): int => (int) $a['purchase_request_item_id'], $allocations)));
        [$requests, $items] = $this->lockByItemIds($itemIds);

        // Total qty yang diminta per item PR (satu item PR dapat dipecah ke beberapa baris PO).
        $sum = [];
        foreach ($allocations as $a) {
            $id = (int) $a['purchase_request_item_id'];
            $sum[$id] = bcadd($sum[$id] ?? '0', (string) $a['base_quantity'], 4);
        }

        foreach ($sum as $itemId => $qty) {
            $item = $items->get($itemId);
            if (! $item) {
                throw new PurchaseRuleException('Ada item Purchase Request yang tidak ditemukan.');
            }
            $request = $requests->get($item->purchase_request_id);
            if (! $request) {
                throw new PurchaseRuleException('Dokumen Purchase Request tidak ditemukan.');
            }

            if (! $request->status->canConvert()) {
                throw new PurchaseRuleException("PR {$request->document_number} tidak dapat dipesan (status: {$request->status->label()}).");
            }

            $new = bcadd((string) $item->ordered_base_quantity, $qty, 4);
            if (bccomp($new, (string) $item->base_quantity, 4) > 0) {
                throw new PurchaseRuleException("Qty yang dipesan melebihi sisa permintaan pada PR {$request->document_number}.");
            }

            $item->forceFill(['ordered_base_quantity' => $new])->save();
        }

        foreach ($allocations as $a) {
            PurchaseRequestOrderLink::query()->create([
                'purchase_request_item_id' => (int) $a['purchase_request_item_id'],
                'purchase_order_item_id' => (int) $a['purchase_order_item_id'],
                'base_quantity' => (string) $a['base_quantity'],
            ]);
        }

        $this->syncStatuses($requests->keys()->all());
    }

    /** PO ini dibuat dari PR (memiliki link)? */
    public function hasLinks(PurchaseOrder $order): bool
    {
        $this->requireMerchant();
        if (! Schema::hasTable('purchase_request_order_links')) {
            return false;
        }

        return PurchaseRequestOrderLink::query()
            ->whereIn('purchase_order_item_id', $order->items()->pluck('id'))
            ->exists();
    }

    /**
     * @return list<array{id: int, document_number: string, request_date: ?string}>
     */
    public function getLinkedRequestsForOrder(PurchaseOrder $order): array
    {
        $merchantId = $this->requireMerchant();
        if (! Schema::hasTable('purchase_request_order_links') || ! Schema::hasTable('purchase_requests') || ! Schema::hasTable('purchase_request_items')) {
            return [];
        }

        $orderItemIds = $order->relationLoaded('items')
            ? $order->items->pluck('id')->filter()->values()->all()
            : $order->items()->pluck('id')->filter()->values()->all();

        if ($orderItemIds === []) {
            return [];
        }

        return DB::table('purchase_request_order_links as prol')
            ->join('purchase_request_items as pri', 'pri.id', '=', 'prol.purchase_request_item_id')
            ->join('purchase_requests as pr', 'pr.id', '=', 'pri.purchase_request_id')
            ->where('prol.merchant_id', $merchantId)
            ->where('pri.merchant_id', $merchantId)
            ->where('pr.merchant_id', $merchantId)
            ->whereNull('pr.deleted_at')
            ->whereIn('prol.purchase_order_item_id', $orderItemIds)
            ->orderBy('pr.id')
            ->select(['pr.id', 'pr.document_number', 'pr.request_date'])
            ->get()
            ->unique('id')
            ->values()
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'document_number' => (string) $row->document_number,
                'request_date' => $row->request_date ? substr((string) $row->request_date, 0, 10) : null,
            ])
            ->all();
    }

    /**
     * Lepas seluruh link PO ini (PO draft dihapus / PO dibatalkan): qty dikembalikan menjadi
     * sisa PR, link dihapus, dan status PR dihitung ulang.
     */
    public function release(PurchaseOrder $order): void
    {
        $this->assertInTransaction();
        $this->requireMerchant();

        $links = PurchaseRequestOrderLink::query()
            ->whereIn('purchase_order_item_id', $order->items()->pluck('id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($links->isEmpty()) {
            return;
        }

        [$requests, $items] = $this->lockByItemIds($links->pluck('purchase_request_item_id')->unique()->all());

        foreach ($links as $link) {
            $item = $items->get($link->purchase_request_item_id);
            if (! $item) {
                continue;
            }
            $new = bcsub((string) $item->ordered_base_quantity, (string) $link->base_quantity, 4);

            if (bccomp($new, '0', 4) < 0) {
                $new = '0';
            }

            $item->forceFill(['ordered_base_quantity' => $new])->save();
        }

        PurchaseRequestOrderLink::query()->whereIn('id', $links->pluck('id'))->delete();

        $this->syncStatuses($requests->keys()->all());
    }

    /**
     * Lepas sisa kuantitas link PR yang belum diterima saat PO ditutup (close)
     * atau saat penerimaan pada PO tertutup di-void. Bersifat idempoten.
     */
    public function releaseUnreceived(PurchaseOrder $order): void
    {
        $this->assertInTransaction();
        $this->requireMerchant();

        $poItems = $order->items()
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'received_base_quantity'])
            ->keyBy('id');

        if ($poItems->isEmpty()) {
            return;
        }

        $links = PurchaseRequestOrderLink::query()
            ->whereIn('purchase_order_item_id', $poItems->keys()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($links->isEmpty()) {
            return;
        }

        [$requests, $items] = $this->lockByItemIds(
            $links->pluck('purchase_request_item_id')->unique()->values()->all()
        );

        foreach ($links->groupBy('purchase_order_item_id') as $poItemId => $itemLinks) {
            $totalLinked = '0.0000';
            foreach ($itemLinks as $link) {
                $totalLinked = bcadd($totalLinked, (string) $link->base_quantity, 4);
            }

            $received = bcadd((string) ($poItems->get((int) $poItemId)?->received_base_quantity ?? '0'), '0', 4);
            $excessToRelease = bcsub($totalLinked, $received, 4);

            if (bccomp($excessToRelease, '0', 4) <= 0) {
                continue;
            }

            foreach ($itemLinks->sortByDesc('id') as $link) {
                if (bccomp($excessToRelease, '0', 4) <= 0) {
                    break;
                }

                $linkQty = bcadd((string) $link->base_quantity, '0', 4);
                $releaseQty = bccomp($linkQty, $excessToRelease, 4) <= 0 ? $linkQty : $excessToRelease;

                $prItem = $items->get($link->purchase_request_item_id);
                if ($prItem) {
                    $newOrdered = bcsub((string) $prItem->ordered_base_quantity, $releaseQty, 4);
                    if (bccomp($newOrdered, '0', 4) < 0) {
                        $newOrdered = '0.0000';
                    }
                    $prItem->forceFill(['ordered_base_quantity' => $newOrdered])->save();
                }

                $remainingLinkQty = bcsub($linkQty, $releaseQty, 4);
                if (bccomp($remainingLinkQty, '0', 4) <= 0) {
                    $link->delete();
                } else {
                    $link->forceFill(['base_quantity' => $remainingLinkQty])->save();
                }

                $excessToRelease = bcsub($excessToRelease, $releaseQty, 4);
            }
        }

        $this->syncStatuses($requests->keys()->all());
    }

    /**
     * Status PR TURUNAN dari qty dipesan.
     *
     * @param  list<int>  $requestIds
     */
    public function syncStatuses(array $requestIds): void
    {
        $this->assertInTransaction();
        $this->requireMerchant();

        $requests = PurchaseRequest::query()->whereIn('id', $requestIds)->with('items')->get();

        foreach ($requests as $request) {
            if (! in_array($request->status, [
                PurchaseRequestStatus::Approved,
                PurchaseRequestStatus::PartiallyOrdered,
                PurchaseRequestStatus::Ordered,
            ], true)) {
                continue;
            }

            $any = $request->items->contains(fn ($i) => bccomp((string) $i->ordered_base_quantity, '0', 4) > 0);
            $all = $request->items->every(fn ($i) => bccomp((string) $i->ordered_base_quantity, (string) $i->base_quantity, 4) >= 0);

            $status = match (true) {
                $all => PurchaseRequestStatus::Ordered,
                $any => PurchaseRequestStatus::PartiallyOrdered,
                default => PurchaseRequestStatus::Approved,
            };

            if ($status !== $request->status) {
                $request->forceFill(['status' => $status])->save();
            }
        }
    }

    /**
     * @param  list<int>  $itemIds
     * @return array{0: Collection<int,PurchaseRequest>, 1: Collection<int,PurchaseRequestItem>}
     */
    private function lockByItemIds(array $itemIds): array
    {
        $found = PurchaseRequestItem::query()->whereIn('id', $itemIds)->get(['id', 'purchase_request_id']);
        if ($found->count() !== count($itemIds)) {
            throw new PurchaseRuleException('Ada item Purchase Request yang tidak ditemukan.');
        }

        $requestIds = $found->pluck('purchase_request_id')->unique()->sort()->values()->all();

        $requests = PurchaseRequest::query()->whereIn('id', $requestIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $items = PurchaseRequestItem::query()->whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        if ($items->count() !== count($itemIds)) {
            throw new PurchaseRuleException('Ada item Purchase Request yang tidak ditemukan atau telah diubah bersamaan.');
        }

        return [$requests, $items];
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('PurchaseRequestOrderLinker harus dipanggil di dalam DB::transaction().');
        }
    }

    private function requireMerchant(): int
    {
        $id = MerchantContext::id();
        abort_unless($id !== null, 403, 'Merchant context is required.');

        return $id;
    }
}
