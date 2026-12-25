<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Abstracts\BaseService;
use Modules\Core\Enums\ReasonCategory;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\ReasonCode;

class ReasonCodeService extends BaseService
{
    public function list(array $filters = []): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchantId();

        $query = ReasonCode::query()
            ->where('merchant_id', $merchantId);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search): void {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['category']) && in_array((string) $filters['category'], ReasonCategory::values(), true)) {
            $query->where('category', (string) $filters['category']);
        }

        foreach (['is_active', 'requires_note', 'requires_approval'] as $flag) {
            if (array_key_exists($flag, $filters) && $filters[$flag] !== null && $filters[$flag] !== '') {
                $parsed = filter_var($filters[$flag], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($parsed !== null) {
                    $query->where($flag, $parsed);
                }
            }
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);

        return $query
            ->orderBy('category')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function options(?string $category = null): EloquentCollection
    {
        $merchantId = $this->requireMerchantId();

        $query = ReasonCode::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true);

        if ($category !== null && in_array($category, ReasonCategory::values(), true)) {
            $query->where('category', $category);
        }

        return $query
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function findOrFail(int $id): ReasonCode
    {
        $merchantId = $this->requireMerchantId();

        return ReasonCode::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);
    }

    public function create(array $data): ReasonCode
    {
        $merchantId = $this->requireMerchantId();
        $code = strtoupper(trim((string) ($data['code'] ?? '')));

        $this->assertUniqueCode($merchantId, $code);

        return DB::transaction(function () use ($merchantId, $code, $data): ReasonCode {
            $model = new ReasonCode;
            $model->merchant_id = $merchantId;
            $model->code = $code;
            $model->name = trim((string) $data['name']);
            $model->category = (string) $data['category'];
            $model->requires_note = (bool) ($data['requires_note'] ?? false);
            $model->requires_approval = (bool) ($data['requires_approval'] ?? false);
            $model->affects_inventory = (bool) ($data['affects_inventory'] ?? $this->defaultAffectsInventory((string) $data['category']));
            $model->is_system = false;
            $model->is_active = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
            $model->description = isset($data['description']) && trim((string) $data['description']) !== ''
                ? trim((string) $data['description'])
                : null;
            $model->sort_order = max(0, (int) ($data['sort_order'] ?? 0));
            $model->save();

            return $model->fresh();
        });
    }

    public function update(int $id, array $data): ReasonCode
    {
        $merchantId = $this->requireMerchantId();
        $model = $this->findOrFail($id);

        if (array_key_exists('code', $data)) {
            $code = strtoupper(trim((string) $data['code']));
            if ($code !== $model->code) {
                $this->assertUniqueCode($merchantId, $code, $model->id);
            }
            $model->code = $code;
        }

        if (array_key_exists('name', $data)) {
            $model->name = trim((string) $data['name']);
        }
        if (array_key_exists('category', $data)) {
            $model->category = (string) $data['category'];
        }
        if (array_key_exists('requires_note', $data)) {
            $model->requires_note = (bool) $data['requires_note'];
        }
        if (array_key_exists('requires_approval', $data)) {
            $model->requires_approval = (bool) $data['requires_approval'];
        }
        if (array_key_exists('affects_inventory', $data)) {
            $model->affects_inventory = (bool) $data['affects_inventory'];
        }
        if (array_key_exists('is_active', $data)) {
            $model->is_active = (bool) $data['is_active'];
        }
        if (array_key_exists('description', $data)) {
            $desc = $data['description'] !== null ? trim((string) $data['description']) : '';
            $model->description = $desc !== '' ? $desc : null;
        }
        if (array_key_exists('sort_order', $data)) {
            $model->sort_order = max(0, (int) $data['sort_order']);
        }

        $model->save();

        return $model->fresh();
    }

    public function delete(int $id): void
    {
        $model = $this->findOrFail($id);
        $model->delete();
    }

    /**
     * Seed preset alasan operasional standar secara idempoten untuk merchant.
     *
     * @return EloquentCollection<int, ReasonCode>
     */
    public function seedDefaultsForMerchant(int $merchantId): EloquentCollection
    {
        $presets = [
            // Stock Adjustment
            [
                'code' => 'ADJ-OPNAME',
                'name' => 'Selisih Stock Opname',
                'category' => ReasonCategory::StockAdjustment->value,
                'requires_note' => false,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Penyesuaian stok berdasarkan hasil hitung fisik berkala.',
                'sort_order' => 1,
            ],
            [
                'code' => 'ADJ-DAMAGED',
                'name' => 'Barang Rusak / Cacat',
                'category' => ReasonCategory::StockAdjustment->value,
                'requires_note' => true,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Pengurangan stok akibat barang rusak saat penyimpanan atau handling.',
                'sort_order' => 2,
            ],
            [
                'code' => 'ADJ-LOST',
                'name' => 'Stok Hilang / Susut',
                'category' => ReasonCategory::StockAdjustment->value,
                'requires_note' => true,
                'requires_approval' => true,
                'affects_inventory' => true,
                'description' => 'Kehilangan atau penyusutan stok yang memerlukan tinjauan supervisor.',
                'sort_order' => 3,
            ],
            [
                'code' => 'ADJ-FOUND',
                'name' => 'Stok Ditemukan',
                'category' => ReasonCategory::StockAdjustment->value,
                'requires_note' => false,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Penambahan stok dari barang yang ditemukan kembali di gudang/outlet.',
                'sort_order' => 4,
            ],

            // Stock Write-Off
            [
                'code' => 'WO-EXPIRED',
                'name' => 'Pemusnahan Kedaluwarsa',
                'category' => ReasonCategory::StockWriteOff->value,
                'requires_note' => false,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Pemusnahan batch yang telah melewati tanggal kedaluwarsa.',
                'sort_order' => 1,
            ],
            [
                'code' => 'WO-SPOILAGE',
                'name' => 'Basi / Terkontaminasi / Rusak Total',
                'category' => ReasonCategory::StockWriteOff->value,
                'requires_note' => true,
                'requires_approval' => true,
                'affects_inventory' => true,
                'description' => 'Pemusnahan stok yang tidak layak jual/konsumsi.',
                'sort_order' => 2,
            ],
            [
                'code' => 'WO-INTERNAL',
                'name' => 'Pemakaian Internal / Sampel',
                'category' => ReasonCategory::StockWriteOff->value,
                'requires_note' => true,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Stok digunakan untuk keperluan operasional internal atau uji coba.',
                'sort_order' => 3,
            ],

            // Sales Void
            [
                'code' => 'VOID-INPUT',
                'name' => 'Salah Input Kasir',
                'category' => ReasonCategory::SalesVoid->value,
                'requires_note' => false,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Kesalahan input item, qty, atau harga saat transaksi POS.',
                'sort_order' => 1,
            ],
            [
                'code' => 'VOID-CANCEL',
                'name' => 'Pelanggan Membatalkan Pesanan',
                'category' => ReasonCategory::SalesVoid->value,
                'requires_note' => false,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Pembatalan atas permintaan pelanggan sebelum transaksi selesai.',
                'sort_order' => 2,
            ],
            [
                'code' => 'VOID-OOS',
                'name' => 'Stok / Bahan Habis',
                'category' => ReasonCategory::SalesVoid->value,
                'requires_note' => false,
                'requires_approval' => false,
                'affects_inventory' => false,
                'description' => 'Item dibatalkan karena stok fisik atau bahan dapur habis.',
                'sort_order' => 3,
            ],

            // Sales Return
            [
                'code' => 'SRET-DEFECT',
                'name' => 'Produk Cacat / Tidak Layak',
                'category' => ReasonCategory::SalesReturn->value,
                'requires_note' => true,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Pelanggan mengembalikan barang karena rusak atau cacat produksi.',
                'sort_order' => 1,
            ],
            [
                'code' => 'SRET-EXCHANGE',
                'name' => 'Tukar Ukuran / Varian',
                'category' => ReasonCategory::SalesReturn->value,
                'requires_note' => false,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Penukaran varian/ukuran oleh pelanggan sesuai kebijakan toko.',
                'sort_order' => 2,
            ],

            // Purchase Return
            [
                'code' => 'PRET-DAMAGED',
                'name' => 'Barang Diterima Rusak',
                'category' => ReasonCategory::PurchaseReturn->value,
                'requires_note' => true,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Retur ke supplier karena barang tiba dalam kondisi rusak/cacat.',
                'sort_order' => 1,
            ],
            [
                'code' => 'PRET-WRONG',
                'name' => 'Salah Kirim Supplier',
                'category' => ReasonCategory::PurchaseReturn->value,
                'requires_note' => true,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Barang yang dikirim supplier tidak sesuai dengan PO.',
                'sort_order' => 2,
            ],
            [
                'code' => 'PRET-EXPIRED',
                'name' => 'Kedaluwarsa / Dekat Expired',
                'category' => ReasonCategory::PurchaseReturn->value,
                'requires_note' => false,
                'requires_approval' => false,
                'affects_inventory' => true,
                'description' => 'Retur barang yang sudah atau mendekati tanggal kedaluwarsa.',
                'sort_order' => 3,
            ],

            // Discount / Price Override
            [
                'code' => 'DISC-PROMO',
                'name' => 'Promo Khusus / Diskon Outlet',
                'category' => ReasonCategory::DiscountOverride->value,
                'requires_note' => false,
                'requires_approval' => false,
                'affects_inventory' => false,
                'description' => 'Pemberian diskon manual untuk promo cabang atau clearance.',
                'sort_order' => 1,
            ],
            [
                'code' => 'DISC-COMP',
                'name' => 'Kompensasi Layanan Pelanggan',
                'category' => ReasonCategory::DiscountOverride->value,
                'requires_note' => true,
                'requires_approval' => true,
                'affects_inventory' => false,
                'description' => 'Potongan harga sebagai kompensasi keluhan pelanggan.',
                'sort_order' => 2,
            ],
        ];

        return DB::transaction(function () use ($merchantId, $presets): EloquentCollection {
            foreach ($presets as $preset) {
                $existing = ReasonCode::withTrashed()
                    ->where('merchant_id', $merchantId)
                    ->where('code', $preset['code'])
                    ->first();

                if ($existing) {
                    continue;
                }

                $model = new ReasonCode;
                $model->merchant_id = $merchantId;
                $model->code = $preset['code'];
                $model->name = $preset['name'];
                $model->category = $preset['category'];
                $model->requires_note = $preset['requires_note'];
                $model->requires_approval = $preset['requires_approval'];
                $model->affects_inventory = $preset['affects_inventory'];
                $model->is_system = true;
                $model->is_active = true;
                $model->description = $preset['description'];
                $model->sort_order = $preset['sort_order'];
                $model->save();
            }

            return ReasonCode::query()
                ->where('merchant_id', $merchantId)
                ->orderBy('category')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
        });
    }

    private function defaultAffectsInventory(string $category): bool
    {
        return in_array($category, [
            ReasonCategory::StockAdjustment->value,
            ReasonCategory::StockWriteOff->value,
            ReasonCategory::SalesReturn->value,
            ReasonCategory::PurchaseReturn->value,
        ], true);
    }

    private function assertUniqueCode(int $merchantId, string $code, ?int $ignoreId = null): void
    {
        $query = ReasonCode::withTrashed()
            ->where('merchant_id', $merchantId)
            ->whereRaw('UPPER(code) = ?', [strtoupper($code)]);

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'code' => ['Kode alasan operasional sudah digunakan pada merchant ini.'],
            ]);
        }
    }

    private function requireMerchantId(): int
    {
        return (int) MerchantContext::getOrFail()->id;
    }
}
