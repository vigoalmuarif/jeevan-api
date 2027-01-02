<?php

declare(strict_types=1);

namespace Modules\Product\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Product\Excel\ProductImportSchema;

class ProductImportLookupService
{
    /**
     * Memuat seluruh master referensi aktif milik merchant (plus global bila berlaku)
     * dalam 1 query per tabel untuk validasi & eksekusi bebas N+1.
     *
     * @return array<string, mixed>
     */
    public function loadForMerchant(int $merchantId): array
    {
        $units = DB::table('units')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))
            ->orderByRaw('CASE WHEN merchant_id IS NULL THEN 1 ELSE 0 END')
            ->orderBy('code')
            ->get(['id', 'merchant_id', 'code', 'name']);

        $unitByCode = [];
        $unitByName = [];
        $unitList = [];
        foreach ($units as $row) {
            $item = [
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'is_global' => $row->merchant_id === null,
            ];
            $unitList[] = $item;
            $codeKey = ProductImportSchema::normalizeLookupKey((string) $row->code);
            $nameKey = ProductImportSchema::normalizeLookupKey((string) $row->name);
            $unitByCode[$codeKey] ??= $item;
            $unitByName[$nameKey] ??= $item;
        }

        $categories = DB::table('categories')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))
            ->orderByRaw('CASE WHEN merchant_id IS NULL THEN 1 ELSE 0 END')
            ->orderBy('name')
            ->get(['id', 'merchant_id', 'code', 'name']);

        $categoryByCode = [];
        $categoryByName = [];
        $categoryList = [];
        foreach ($categories as $row) {
            $item = [
                'id' => (int) $row->id,
                'code' => (string) ($row->code ?? ''),
                'name' => (string) $row->name,
                'is_global' => $row->merchant_id === null,
            ];
            $categoryList[] = $item;
            if ($item['code'] !== '') {
                $categoryByCode[ProductImportSchema::normalizeLookupKey($item['code'])] ??= $item;
            }
            $categoryByName[ProductImportSchema::normalizeLookupKey($item['name'])] ??= $item;
        }

        $brands = DB::table('brands')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('merchant_id')->orWhere('merchant_id', $merchantId))
            ->orderByRaw('CASE WHEN merchant_id IS NULL THEN 1 ELSE 0 END')
            ->orderBy('name')
            ->get(['id', 'merchant_id', 'name']);

        $brandByName = [];
        $brandList = [];
        foreach ($brands as $row) {
            $item = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'is_global' => $row->merchant_id === null,
            ];
            $brandList[] = $item;
            $brandByName[ProductImportSchema::normalizeLookupKey($item['name'])] ??= $item;
        }

        $branches = DB::table('branches')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderByDesc('is_main')
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'is_main']);

        $branchByCode = [];
        $branchByName = [];
        $branchList = [];
        foreach ($branches as $row) {
            $item = [
                'id' => (int) $row->id,
                'code' => (string) ($row->code ?? ''),
                'name' => (string) $row->name,
                'is_main' => (bool) $row->is_main,
            ];
            $branchList[] = $item;
            if ($item['code'] !== '') {
                $branchByCode[ProductImportSchema::normalizeLookupKey($item['code'])] = $item;
            }
            $branchByName[ProductImportSchema::normalizeLookupKey($item['name'])] ??= $item;
        }

        $assortmentGroups = DB::table('assortment_groups')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        $assortmentByCode = [];
        $assortmentByName = [];
        $assortmentList = [];
        foreach ($assortmentGroups as $row) {
            $item = [
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
            ];
            $assortmentList[] = $item;
            $assortmentByCode[ProductImportSchema::normalizeLookupKey($item['code'])] = $item;
            $assortmentByName[ProductImportSchema::normalizeLookupKey($item['name'])] ??= $item;
        }

        $priceLists = DB::table('price_lists')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_default']);

        $priceListByCode = [];
        $priceListByName = [];
        $priceListList = [];
        foreach ($priceLists as $row) {
            $item = [
                'id' => (int) $row->id,
                'code' => (string) ($row->code ?? ''),
                'name' => (string) $row->name,
                'is_default' => (bool) $row->is_default,
            ];
            $priceListList[] = $item;
            if ($item['code'] !== '') {
                $priceListByCode[ProductImportSchema::normalizeLookupKey($item['code'])] = $item;
            }
            $priceListByName[ProductImportSchema::normalizeLookupKey($item['name'])] ??= $item;
        }

        $taxByCode = [];
        $taxByName = [];
        $taxList = [];
        if (Schema::hasTable('taxes')) {
            $taxes = DB::table('taxes')
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'rate']);

            foreach ($taxes as $row) {
                $item = [
                    'id' => (int) $row->id,
                    'code' => (string) ($row->code ?? ''),
                    'name' => (string) $row->name,
                    'rate' => (float) $row->rate,
                ];
                $taxList[] = $item;
                if ($item['code'] !== '') {
                    $taxByCode[ProductImportSchema::normalizeLookupKey($item['code'])] = $item;
                }
                $taxByName[ProductImportSchema::normalizeLookupKey($item['name'])] ??= $item;
            }
        }

        $supplierByCode = [];
        $supplierByName = [];
        $supplierList = [];
        if (Schema::hasTable('suppliers')) {
            $suppliers = DB::table('suppliers')
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('code')
                ->get(['id', 'code', 'name']);

            foreach ($suppliers as $row) {
                $item = [
                    'id' => (int) $row->id,
                    'code' => (string) ($row->code ?? ''),
                    'name' => (string) $row->name,
                ];
                $supplierList[] = $item;
                if ($item['code'] !== '') {
                    $supplierByCode[ProductImportSchema::normalizeLookupKey($item['code'])] = $item;
                }
                $supplierByName[ProductImportSchema::normalizeLookupKey($item['name'])] ??= $item;
            }
        }

        $warehouseByCode = [];
        $warehouseByName = [];
        $warehouseList = [];
        if (Schema::hasTable('warehouses')) {
            $hasSystemOutlet = Schema::hasColumn('warehouses', 'is_system_outlet');
            $hasCode = Schema::hasColumn('warehouses', 'code');
            $cols = ['id', 'name'];
            if ($hasCode) {
                $cols[] = 'code';
            }
            if ($hasSystemOutlet) {
                $cols[] = 'is_system_outlet';
            }

            $warehouses = DB::table('warehouses')
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->when($hasSystemOutlet, fn ($q) => $q->orderByDesc('is_system_outlet'))
                ->orderBy('name')
                ->get($cols);

            foreach ($warehouses as $row) {
                $code = $hasCode ? (string) ($row->code ?? '') : '';
                $item = [
                    'id' => (int) $row->id,
                    'code' => $code,
                    'name' => (string) $row->name,
                    'is_system_outlet' => $hasSystemOutlet ? (bool) ($row->is_system_outlet ?? false) : false,
                ];
                $warehouseList[] = $item;
                if ($code !== '') {
                    $warehouseByCode[ProductImportSchema::normalizeLookupKey($code)] = $item;
                }
                $warehouseByName[ProductImportSchema::normalizeLookupKey($item['name'])] ??= $item;
            }
        }

        $modifierGroupByName = [];
        $modifierGroupList = [];
        if (Schema::hasTable('modifier_groups')) {
            $modifierGroups = DB::table('modifier_groups')
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'selection_type']);

            foreach ($modifierGroups as $row) {
                $item = [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'selection_type' => (string) ($row->selection_type ?? 'single'),
                ];
                $modifierGroupList[] = $item;
                $modifierGroupByName[ProductImportSchema::normalizeLookupKey($item['name'])] = $item;
            }
        }

        return [
            'units' => ['list' => $unitList, 'by_code' => $unitByCode, 'by_name' => $unitByName],
            'categories' => ['list' => $categoryList, 'by_code' => $categoryByCode, 'by_name' => $categoryByName],
            'brands' => ['list' => $brandList, 'by_name' => $brandByName],
            'branches' => ['list' => $branchList, 'by_code' => $branchByCode, 'by_name' => $branchByName],
            'warehouses' => ['list' => $warehouseList, 'by_code' => $warehouseByCode, 'by_name' => $warehouseByName],
            'assortment_groups' => ['list' => $assortmentList, 'by_code' => $assortmentByCode, 'by_name' => $assortmentByName],
            'price_lists' => ['list' => $priceListList, 'by_code' => $priceListByCode, 'by_name' => $priceListByName],
            'taxes' => ['list' => $taxList, 'by_code' => $taxByCode, 'by_name' => $taxByName],
            'suppliers' => ['list' => $supplierList, 'by_code' => $supplierByCode, 'by_name' => $supplierByName],
            'modifier_groups' => ['list' => $modifierGroupList, 'by_name' => $modifierGroupByName],
        ];
    }

    /**
     * Format ringkas referensi untuk sheet Panduan & Referensi pada template Excel.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function templateReferences(int $merchantId): array
    {
        $loaded = $this->loadForMerchant($merchantId);

        return [
            'units' => $loaded['units']['list'],
            'categories' => $loaded['categories']['list'],
            'brands' => $loaded['brands']['list'],
            'branches' => $loaded['branches']['list'],
            'warehouses' => $loaded['warehouses']['list'],
            'assortment_groups' => $loaded['assortment_groups']['list'],
            'price_lists' => $loaded['price_lists']['list'],
            'taxes' => $loaded['taxes']['list'],
            'suppliers' => $loaded['suppliers']['list'],
            'modifier_groups' => $loaded['modifier_groups']['list'],
        ];
    }
}
