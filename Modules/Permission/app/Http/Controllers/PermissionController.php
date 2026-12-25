<?php

namespace Modules\Permission\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Abstracts\BaseController;
use Modules\Permission\Database\Seeders\PermissionSeeder;
use Modules\Permission\Models\Permission;
use Modules\Permission\Transformers\PermissionResource;

class PermissionController extends BaseController
{
    private const GROUP_LABELS = [
        'dashboard' => 'Dashboard',
        'user' => 'Manajemen Staf',
        'role' => 'Role & Hak Akses',
        'regional' => 'Regional',
        'branch' => 'Cabang / Outlet',
        'warehouse' => 'Gudang',
        'setting' => 'Pengaturan Toko',
        'product' => 'Produk & Katalog',
        'category' => 'Kategori Produk',
        'brand' => 'Merek',
        'unit' => 'Satuan',
        'modifier' => 'Modifier & Topping',
        'price_list' => 'Daftar Harga / Channel',
        'recipe' => 'Resep / BOM',
        'customer' => 'Pelanggan',
        'supplier' => 'Supplier',
        'sales' => 'Penjualan & Kasir POS',
        'purchase' => 'Pembelian & Pengadaan',
        'inventory' => 'Inventori & Stok',
        'report' => 'Laporan',
    ];

    public function index(Request $request): JsonResponse
    {
        $permissions = Permission::query()
            ->where('guard_name', 'merchant')
            ->orderBy('group')
            ->orderBy('name')
            ->get();

        $grouped = $permissions
            ->groupBy(fn (Permission $p) => $p->group ?: 'other')
            ->map(function ($items, string $groupKey) use ($request) {
                return [
                    'group' => $groupKey,
                    'label' => self::GROUP_LABELS[$groupKey] ?? ucfirst(str_replace('_', ' ', $groupKey)),
                    'permissions' => PermissionResource::collection($items)->resolve($request),
                ];
            })
            ->values();

        return $this->success($grouped);
    }

    public function sync(): JsonResponse
    {
        $count = app(PermissionSeeder::class)->sync();

        return $this->success(
            ['synced' => $count],
            'Katalog permission berhasil disinkronkan.'
        );
    }
}
