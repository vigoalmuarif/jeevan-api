<?php

namespace Modules\Inventory\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Inventory\Models\WarehouseStockThreshold;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WarehouseStockService
{
    public function __construct(protected WarehouseStock $model) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $includeUnstocked = filter_var($request->input('include_unstocked', false), FILTER_VALIDATE_BOOLEAN)
            || (string) $request->input('filter.stock_status', '') === 'unstocked';

        if ($includeUnstocked) {
            return $this->getPaginatedWithUnstocked($request, $merchantId, $canViewCost, $accessibleBranchIds);
        }

        $config = new DataTableConfig(
            allowedFields: [
                'id', 'product_id', 'product_name', 'product_type', 'product_variant_id', 'variant_name', 'sku',
                'branch_id', 'branch_name', 'warehouse_id', 'warehouse_name', 'warehouse_code', 'warehouse_type',
                'quantity', 'base_unit_name', 'base_unit_code', 'avg_cost', 'last_mutated_at',
            ],
            allowedFilters: $this->buildAllowedFilters($merchantId, includeStockStatus: true),
            allowedSorts: $this->buildAllowedSorts($canViewCost),
            searchableColumns: [],
            defaultSort: 'product_name',
        );

        $query = $this->buildBaseQuery($merchantId, $accessibleBranchIds);
        $paginator = ServerSideTable::paginate($query, $config, $request);

        $branchFilterId = $request->input('filter.branch_id');
        $selectedBranchId = is_numeric($branchFilterId) ? (int) $branchFilterId : null;
        $this->hydrateStockRows($paginator->getCollection(), $merchantId, $canViewCost, $selectedBranchId);

        return $paginator;
    }

    /**
     * Mode "Tampilkan Produk Katalog Belum Berstok" (Virtual LEFT JOIN):
     * Menampilkan baris warehouse_stocks eksisting + produk katalog cabang (branch_active_products)
     * & item dengan threshold aktif yang belum pernah bermutasi (id = null, status = 'unstocked'),
     * TANPA menyisipkan baris dummy ke tabel warehouse_stocks.
     */
    private function getPaginatedWithUnstocked(
        Request $request,
        int $merchantId,
        bool $canViewCost,
        ?array $accessibleBranchIds,
    ): LengthAwarePaginator {
        $perPage = max(1, min((int) $request->integer('per_page', 15), 100));
        $page = max(1, (int) $request->integer('page', 1));

        $branchFilter = $request->input('filter.branch_id');
        $selectedBranchId = is_numeric($branchFilter) ? (int) $branchFilter : null;
        $warehouseFilter = $request->input('filter.warehouse_id');
        $selectedWarehouseId = is_numeric($warehouseFilter) ? (int) $warehouseFilter : null;
        $productFilter = $request->input('filter.product_id');
        $selectedProductId = is_numeric($productFilter) ? (int) $productFilter : null;
        $productTypeFilter = $request->input('filter.product_type');
        $warehouseRoleFilter = $request->input('filter.warehouse_role');
        $categoryFilter = $request->input('filter.category_id');
        $stockStatusFilter = $request->input('filter.stock_status');
        $search = trim((string) $request->input('filter.search', ''));

        // 1. Existing warehouse_stocks pairs
        $pairsQuery = DB::table('warehouse_stocks')
            ->where('merchant_id', $merchantId)
            ->select(['warehouse_id', 'product_variant_id']);

        // 2. Virtual unstocked catalog pairs (deduplicated via UNION)
        if ($selectedWarehouseId !== null) {
            $whBranchIds = DB::table('branch_warehouses as bw')
                ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                ->where('bw.merchant_id', $merchantId)
                ->where('bw.warehouse_id', $selectedWarehouseId)
                ->where('bw.is_active', true)
                ->where('b.merchant_id', $merchantId)
                ->where('b.is_active', true)
                ->whereNull('b.deleted_at')
                ->pluck('bw.branch_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $targetBranches = $selectedBranchId !== null ? [$selectedBranchId] : $whBranchIds;

            $catalogForWh = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
                ->where('p.track_stock', true)
                ->where('p.is_active', true)
                ->where('pv.is_active', true)
                ->whereNull('p.deleted_at')
                ->whereNull('pv.deleted_at')
                ->selectRaw('? as warehouse_id, pv.id as product_variant_id', [$selectedWarehouseId]);

            if ($targetBranches !== [] && $this->tableExists('branch_active_products')) {
                $hasCanBeSold = $this->hasProductCanBeSoldColumn();
                $catalogForWh->where(function ($sub) use ($merchantId, $targetBranches, $hasCanBeSold) {
                    if ($hasCanBeSold) {
                        $sub->where('p.can_be_sold', false)->orWhereExists(function ($bap) use ($merchantId, $targetBranches) {
                            $bap->selectRaw('1')
                                ->from('branch_active_products as bap')
                                ->whereColumn('bap.product_variant_id', 'pv.id')
                                ->where('bap.merchant_id', $merchantId)
                                ->whereIn('bap.branch_id', $targetBranches);
                        });
                    } else {
                        $sub->whereExists(function ($bap) use ($merchantId, $targetBranches) {
                            $bap->selectRaw('1')
                                ->from('branch_active_products as bap')
                                ->whereColumn('bap.product_variant_id', 'pv.id')
                                ->where('bap.merchant_id', $merchantId)
                                ->whereIn('bap.branch_id', $targetBranches);
                        });
                    }
                });
            }

            $pairsQuery = $pairsQuery->union($catalogForWh);
        } elseif ($this->tableExists('branch_active_products')) {
            $catalogAssigned = DB::table('branch_active_products as bap')
                ->join('branch_warehouses as bw', function ($join) use ($merchantId) {
                    $join->on('bw.branch_id', '=', 'bap.branch_id')
                        ->where('bw.merchant_id', '=', $merchantId)
                        ->where('bw.is_primary', '=', true)
                        ->where('bw.is_active', '=', true);
                })
                ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                ->where('bap.merchant_id', $merchantId)
                ->where('b.merchant_id', $merchantId)
                ->where('b.is_active', true)
                ->whereNull('b.deleted_at')
                ->select(['bw.warehouse_id', 'bap.product_variant_id']);

            if ($selectedBranchId !== null) {
                $catalogAssigned->where('bap.branch_id', $selectedBranchId);
            }

            $pairsQuery = $pairsQuery->union($catalogAssigned);
        }

        // 3. Item yang sudah diatur threshold aktif sebelum mutasi pertama
        if ($this->tableExists('warehouse_stock_thresholds')) {
            $thresholdPairs = DB::table('warehouse_stock_thresholds')
                ->where('merchant_id', $merchantId)
                ->where('is_active', true)
                ->select(['warehouse_id', 'product_variant_id']);

            $pairsQuery = $pairsQuery->union($thresholdPairs);
        }

        $query = DB::query()
            ->fromSub($pairsQuery, 'stock_pairs')
            ->join('warehouses', 'warehouses.id', '=', 'stock_pairs.warehouse_id')
            ->join('product_variants', 'product_variants.id', '=', 'stock_pairs.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->leftJoin('warehouse_stocks', function ($join) use ($merchantId) {
                $join->on('warehouse_stocks.warehouse_id', '=', 'stock_pairs.warehouse_id')
                    ->on('warehouse_stocks.product_variant_id', '=', 'stock_pairs.product_variant_id')
                    ->where('warehouse_stocks.merchant_id', '=', $merchantId);
            })
            ->leftJoin('product_variant_units as base_units', function ($join) use ($merchantId) {
                $join->on('base_units.product_variant_id', '=', 'product_variants.id')
                    ->where('base_units.merchant_id', '=', $merchantId)
                    ->where('base_units.is_base', '=', true)
                    ->whereNull('base_units.deleted_at');
            })
            ->leftJoin('units as base_unit', 'base_unit.id', '=', 'base_units.unit_id')
            ->leftJoin('warehouse_stock_thresholds as wst', function ($join) use ($merchantId) {
                $join->on('wst.warehouse_id', '=', 'stock_pairs.warehouse_id')
                    ->on('wst.product_variant_id', '=', 'stock_pairs.product_variant_id')
                    ->where('wst.merchant_id', '=', $merchantId)
                    ->where('wst.is_active', '=', true);
            })
            ->where('warehouses.merchant_id', $merchantId)
            ->where('product_variants.merchant_id', $merchantId)
            ->where('products.merchant_id', $merchantId)
            ->whereIn('products.type', ['product', 'raw_material', 'semi_finished'])
            ->where('products.track_stock', true)
            ->whereNull('warehouses.deleted_at')
            ->whereNull('product_variants.deleted_at')
            ->whereNull('products.deleted_at')
            ->where(function ($q) {
                $q->where(function ($active) {
                    $active->where('warehouses.is_active', true)
                        ->where('products.is_active', true)
                        ->where('product_variants.is_active', true);
                })->orWhereRaw('COALESCE(warehouse_stocks.quantity, 0) <> 0');
            });

        // Produk menu ber-resep aktif (make-to-order) melacak stok lewat bahan bakunya, bukan stok fisik barang jadi,
        // kecuali apabila masih memiliki saldo fisik aktual (!= 0) di gudang.
        if ($this->tableExists('product_recipes')) {
            $query->where(function ($q) use ($merchantId) {
                $q->whereNotExists(function ($sub) use ($merchantId) {
                    $sub->selectRaw('1')
                        ->from('product_recipes as pr')
                        ->whereColumn('pr.product_variant_id', 'product_variants.id')
                        ->where('pr.merchant_id', $merchantId)
                        ->where('pr.is_active', true)
                        ->whereNull('pr.deleted_at');
                })->orWhereRaw('COALESCE(warehouse_stocks.quantity, 0) <> 0');
            });
        }

        // Isolasi cabang user
        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereExists(function ($sub) use ($merchantId, $accessibleBranchIds) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as ubw')
                        ->join('branches as ub', 'ub.id', '=', 'ubw.branch_id')
                        ->whereColumn('ubw.warehouse_id', 'stock_pairs.warehouse_id')
                        ->where('ubw.merchant_id', $merchantId)
                        ->where('ubw.is_active', true)
                        ->where('ub.merchant_id', $merchantId)
                        ->whereNull('ub.deleted_at')
                        ->whereIn('ub.id', $accessibleBranchIds);
                });
            }
        }

        if ($selectedBranchId !== null) {
            $query->whereExists(function ($sub) use ($merchantId, $selectedBranchId) {
                $sub->selectRaw('1')
                    ->from('branch_warehouses as fbw')
                    ->join('branches as fb', 'fb.id', '=', 'fbw.branch_id')
                    ->whereColumn('fbw.warehouse_id', 'stock_pairs.warehouse_id')
                    ->where('fbw.merchant_id', $merchantId)
                    ->where('fbw.is_active', true)
                    ->where('fb.merchant_id', $merchantId)
                    ->whereNull('fb.deleted_at')
                    ->where('fb.id', $selectedBranchId);
            });
        }
        if ($selectedWarehouseId !== null) {
            $query->where('stock_pairs.warehouse_id', $selectedWarehouseId);
        }
        if ($selectedProductId !== null) {
            $query->where('products.id', $selectedProductId);
        }
        if (is_string($productTypeFilter) && $productTypeFilter !== '') {
            $query->where('products.type', $productTypeFilter);
        }
        if (is_numeric($categoryFilter) && $this->tableExists('product_categories')) {
            $catId = (int) $categoryFilter;
            $query->whereExists(function ($sub) use ($catId) {
                $sub->selectRaw('1')
                    ->from('product_categories as pc')
                    ->whereColumn('pc.product_id', 'products.id')
                    ->where('pc.category_id', $catId);
            });
        }
        if (is_string($warehouseRoleFilter) && $warehouseRoleFilter !== '') {
            $this->applyWarehouseRoleConstraint($query, 'stock_pairs.warehouse_id', $merchantId, $warehouseRoleFilter);
        }
        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $keyword = '%'.$escaped.'%';
            $operator = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $grammar = $query->getGrammar();

            $query->where(function ($q) use ($keyword, $operator, $grammar, $merchantId) {
                foreach (['products.name', 'product_variants.name', 'product_variants.sku', 'warehouses.name', 'warehouses.code'] as $column) {
                    $wrapped = $grammar->wrap($column);
                    $q->orWhereRaw("{$wrapped} {$operator} ? ESCAPE '\\'", [$keyword]);
                }
                $q->orWhereExists(function ($sub) use ($merchantId, $keyword, $operator, $grammar) {
                    $barcodeCol = $grammar->wrap('search_pvu.barcode');
                    $sub->selectRaw('1')
                        ->from('product_variant_units as search_pvu')
                        ->whereColumn('search_pvu.product_variant_id', 'product_variants.id')
                        ->where('search_pvu.merchant_id', $merchantId)
                        ->whereNull('search_pvu.deleted_at')
                        ->whereNotNull('search_pvu.barcode')
                        ->whereRaw("{$barcodeCol} {$operator} ? ESCAPE '\\'", [$keyword]);
                });
            });
        }

        if (is_string($stockStatusFilter) && $stockStatusFilter !== '') {
            $effectiveMinExpr = $this->effectiveMinExpression();
            match ($stockStatusFilter) {
                'unstocked' => $query->whereNull('warehouse_stocks.id'),
                'negative' => $query->whereNotNull('warehouse_stocks.id')->where('warehouse_stocks.quantity', '<', 0),
                'out_of_stock' => $query->whereNotNull('warehouse_stocks.id')->where('warehouse_stocks.quantity', '=', 0),
                'low_stock' => $query
                    ->whereNotNull('warehouse_stocks.id')
                    ->where('warehouse_stocks.quantity', '>', 0)
                    ->whereRaw("{$effectiveMinExpr} > 0 AND warehouse_stocks.quantity <= {$effectiveMinExpr}"),
                'overstock' => $query
                    ->whereNotNull('warehouse_stocks.id')
                    ->whereNotNull('wst.max_quantity')
                    ->where('wst.max_quantity', '>', 0)
                    ->whereColumn('warehouse_stocks.quantity', '>', 'wst.max_quantity'),
                'in_stock' => $query->whereNotNull('warehouse_stocks.id')->where('warehouse_stocks.quantity', '>', 0),
                default => null,
            };
        }

        $total = (clone $query)->count();

        $sortParam = (string) $request->input('sort', 'product_name');
        $descending = str_starts_with($sortParam, '-');
        $sortKey = ltrim($sortParam, '-');
        $dir = $descending ? 'desc' : 'asc';

        match ($sortKey) {
            'sku', 'product_variants.sku' => $query->orderBy('product_variants.sku', $dir),
            'warehouse_name' => $query->orderBy('warehouses.name', $dir),
            'quantity', 'warehouse_stocks.quantity' => $query->orderByRaw("COALESCE(warehouse_stocks.quantity, 0) {$dir}"),
            'avg_cost' => $canViewCost
                ? $query->orderByRaw("COALESCE(warehouse_stocks.avg_cost, 0) {$dir}")
                : $query->orderBy('products.name', 'asc'),
            'stock_value' => $canViewCost
                ? $query->orderByRaw("(COALESCE(warehouse_stocks.quantity, 0) * COALESCE(warehouse_stocks.avg_cost, 0)) {$dir}")
                : $query->orderBy('products.name', 'asc'),
            'last_mutated_at', 'warehouse_stocks.last_mutated_at' => $query->orderBy('warehouse_stocks.last_mutated_at', $dir),
            default => $query->orderBy('products.name', $dir),
        };
        $query->orderBy('stock_pairs.warehouse_id', 'asc')->orderBy('stock_pairs.product_variant_id', 'asc');

        $selects = [
            'warehouse_stocks.id',
            'products.id as product_id',
            'products.name as product_name',
            'products.type as product_type',
            'products.is_active as is_product_active',
            'product_variants.id as product_variant_id',
            'product_variants.name as variant_name',
            'product_variants.sku',
            'warehouses.id as warehouse_id',
            'warehouses.name as warehouse_name',
            'warehouses.code as warehouse_code',
            'warehouses.type as warehouse_type',
            'warehouses.is_active as is_warehouse_active',
            DB::raw('COALESCE(warehouse_stocks.quantity, 0) as quantity'),
            'base_unit.name as base_unit_name',
            'base_unit.code as base_unit_code',
            DB::raw('COALESCE(warehouse_stocks.avg_cost, 0) as avg_cost'),
            'warehouse_stocks.last_mutated_at',
            'wst.id as threshold_id',
            'wst.min_quantity as threshold_min_quantity',
            'wst.max_quantity as threshold_max_quantity',
        ];
        $selects[] = $this->hasProductMinStockColumn()
            ? 'products.min_stock as product_min_stock'
            : DB::raw('NULL as product_min_stock');

        $rows = $query->forPage($page, $perPage)->get($selects);
        $this->hydrateStockRows($rows, $merchantId, $canViewCost, $selectedBranchId);

        return new LengthAwarePaginator(
            items: $rows,
            total: $total,
            perPage: $perPage,
            currentPage: $page,
            options: [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );
    }

    /**
     * Tampilan Konsolidasi per Produk/Varian: menggabungkan saldo
     * Etalase / Area Jual (pos_primary), Gudang Belakang (backroom),
     * dan Gudang Pusat / DC (distribution_center) dalam 1 baris tanpa N+1.
     */
    public function getConsolidated(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $perPage = max(1, min((int) $request->integer('per_page', 15), 100));
        $page = max(1, (int) $request->integer('page', 1));
        $branchFilterId = $request->input('filter.branch_id');
        $selectedBranchId = is_numeric($branchFilterId) ? (int) $branchFilterId : null;

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleBranchIds);
        $filtered = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId, includeStockStatus: true))
            ->getEloquentBuilder();

        $grouped = $filtered
            ->reorder()
            ->select([
                'products.id as product_id',
                'products.name as product_name',
                'products.type as product_type',
                'products.is_active as is_product_active',
                'product_variants.id as product_variant_id',
                'product_variants.name as variant_name',
                'product_variants.sku',
                'base_unit.name as base_unit_name',
                'base_unit.code as base_unit_code',
                DB::raw('SUM(warehouse_stocks.quantity) as total_quantity'),
                DB::raw('SUM(warehouse_stocks.quantity * warehouse_stocks.avg_cost) as total_stock_value'),
                DB::raw('MAX(warehouse_stocks.last_mutated_at) as last_mutated_at'),
                DB::raw('COUNT(warehouse_stocks.id) as warehouses_count'),
            ])
            ->groupBy([
                'products.id',
                'products.name',
                'products.type',
                'products.is_active',
                'product_variants.id',
                'product_variants.name',
                'product_variants.sku',
                'base_unit.name',
                'base_unit.code',
            ]);

        $sortParam = (string) $request->input('sort', 'product_name');
        $descending = str_starts_with($sortParam, '-');
        $sortKey = ltrim($sortParam, '-');
        $dir = $descending ? 'desc' : 'asc';

        match ($sortKey) {
            'sku' => $grouped->orderBy('product_variants.sku', $dir),
            'total_quantity', 'quantity' => $grouped->orderByRaw("SUM(warehouse_stocks.quantity) {$dir}"),
            'total_stock_value', 'stock_value' => $canViewCost
                ? $grouped->orderByRaw("SUM(warehouse_stocks.quantity * warehouse_stocks.avg_cost) {$dir}")
                : $grouped->orderBy('products.name', 'asc'),
            'last_mutated_at' => $grouped->orderByRaw("MAX(warehouse_stocks.last_mutated_at) {$dir}"),
            default => $grouped->orderBy('products.name', $dir),
        };
        $grouped->orderBy('product_variants.id', 'asc');

        $total = DB::query()->fromSub(clone $grouped, 'consolidated_variants')->count();
        $variantRows = $grouped
            ->forPage($page, $perPage)
            ->get();

        $variantIds = $variantRows->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();

        $detailsByVariant = collect();
        if (! empty($variantIds)) {
            $detailBase = $this->buildBaseQuery($merchantId, $accessibleBranchIds)
                ->whereIn('warehouse_stocks.product_variant_id', $variantIds);

            $detailFiltered = QueryBuilder::for($detailBase, $request)
                ->allowedFilters(...$this->buildAllowedFilters($merchantId, includeStockStatus: true))
                ->getEloquentBuilder()
                ->get();

            $this->hydrateStockRows($detailFiltered, $merchantId, $canViewCost, $selectedBranchId);
            $detailsByVariant = $detailFiltered->groupBy('product_variant_id');
        }

        $roleOrder = ['pos_primary' => 1, 'backroom' => 2, 'distribution_center' => 3];

        $data = $variantRows->map(function ($v) use ($detailsByVariant, $canViewCost, $roleOrder) {
            $variantId = (int) $v->product_variant_id;
            $rows = ($detailsByVariant->get($variantId) ?? collect())
                ->sortBy(fn ($r) => sprintf('%d-%s', $roleOrder[$r->warehouse_role ?? 'backroom'] ?? 9, strtolower((string) $r->warehouse_name)))
                ->values();

            $posQty = 0.0;
            $backroomQty = 0.0;
            $dcQty = 0.0;
            $inTransitQty = 0.0;
            $onOrderQty = 0.0;
            $hasNegative = false;
            $hasLow = false;

            $warehouses = $rows->map(function ($r) use (
                &$posQty,
                &$backroomQty,
                &$dcQty,
                &$inTransitQty,
                &$onOrderQty,
                &$hasNegative,
                &$hasLow,
                $canViewCost,
            ) {
                $qty = (float) $r->quantity;
                $role = $r->warehouse_role ?? 'backroom';
                if ($role === 'pos_primary') {
                    $posQty += $qty;
                } elseif ($role === 'distribution_center') {
                    $dcQty += $qty;
                } else {
                    $backroomQty += $qty;
                }

                $inTransitQty += (float) ($r->in_transit_quantity ?? 0);
                $onOrderQty += (float) ($r->on_order_quantity ?? 0);
                if (($r->stock_status ?? '') === 'negative') {
                    $hasNegative = true;
                }
                if (($r->stock_status ?? '') === 'low_stock') {
                    $hasLow = true;
                }

                return [
                    'warehouse_stock_id' => (int) $r->id,
                    'warehouse_id' => (int) $r->warehouse_id,
                    'warehouse_name' => $r->warehouse_name,
                    'warehouse_code' => $r->warehouse_code ?? null,
                    'warehouse_role' => $role,
                    'branches' => $r->branches ?? [],
                    'quantity' => $qty,
                    'in_transit_quantity' => (float) ($r->in_transit_quantity ?? 0),
                    'on_order_quantity' => (float) ($r->on_order_quantity ?? 0),
                    'min_quantity' => $r->min_quantity !== null ? (float) $r->min_quantity : null,
                    'max_quantity' => $r->max_quantity !== null ? (float) $r->max_quantity : null,
                    'stock_status' => $r->stock_status ?? 'in_stock',
                    'avg_cost' => $canViewCost ? (float) ($r->avg_cost ?? 0) : null,
                    'stock_value' => $canViewCost ? (float) ($r->stock_value ?? 0) : null,
                ];
            })->all();

            $totalQty = round((float) $v->total_quantity, 4);
            $projected = round($totalQty + $inTransitQty + $onOrderQty, 4);

            $overallStatus = 'in_stock';
            if ($hasNegative || $totalQty < 0) {
                $overallStatus = 'negative';
            } elseif ($totalQty == 0.0) {
                $overallStatus = 'out_of_stock';
            } elseif ($hasLow) {
                $overallStatus = 'low_stock';
            }

            return [
                'product_id' => (int) $v->product_id,
                'product_name' => $v->product_name,
                'product_type' => $v->product_type,
                'is_product_active' => (bool) ($v->is_product_active ?? true),
                'product_variant_id' => $variantId,
                'variant_name' => $v->variant_name,
                'sku' => $v->sku,
                'base_unit_name' => $v->base_unit_name ?? '',
                'base_unit_code' => $v->base_unit_code ?? '',
                'pos_primary_quantity' => round($posQty, 4),
                'backroom_quantity' => round($backroomQty, 4),
                'dc_quantity' => round($dcQty, 4),
                'total_quantity' => $totalQty,
                'in_transit_quantity' => round($inTransitQty, 4),
                'on_order_quantity' => round($onOrderQty, 4),
                'projected_quantity' => $projected,
                'stock_status' => $overallStatus,
                'warehouses_count' => (int) $v->warehouses_count,
                'can_view_cost' => $canViewCost,
                'total_stock_value' => $canViewCost ? round((float) $v->total_stock_value, 2) : null,
                'last_mutated_at' => $v->last_mutated_at ? Carbon::parse($v->last_mutated_at)->toIso8601String() : null,
                'warehouses' => $warehouses,
            ];
        })->values()->all();

        $lastPage = max(1, (int) ceil($total / $perPage));

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ];
    }

    public function quickRestock(array $data): array
    {
        $merchantId = $this->requireMerchant();
        $user = auth('merchant')->user();
        if ($user) {
            $isOwner = method_exists($user, 'hasRole') && $user->hasRole('owner');
            $hasTransferPerms = method_exists($user, 'can')
                && $user->can('inventory.transfer.create')
                && $user->can('inventory.transfer.ship')
                && $user->can('inventory.transfer.receive');
            abort_unless($isOwner || $hasTransferPerms, 403, 'Anda memerlukan izin lengkap transfer (buat, kirim, terima) untuk melakukan isi ulang cepat.');
        }

        $fromWarehouseId = (int) $data['from_warehouse_id'];
        $toWarehouseId = (int) $data['to_warehouse_id'];
        $this->assertCanAccessWarehouse($merchantId, $fromWarehouseId);
        $this->assertCanAccessWarehouse($merchantId, $toWarehouseId);

        $transfer = app(StockTransferService::class)->quickInternalTransfer(
            fromWarehouseId: $fromWarehouseId,
            toWarehouseId: $toWarehouseId,
            productVariantId: (int) $data['product_variant_id'],
            unitId: isset($data['unit_id']) ? (int) $data['unit_id'] : null,
            unitQuantity: (float) $data['unit_quantity'],
            notes: $data['notes'] ?? null,
        );

        $firstItem = $transfer->items->first();

        return [
            'id' => (int) $transfer->id,
            'document_number' => $transfer->document_number,
            'from_warehouse_id' => (int) $transfer->from_warehouse_id,
            'from_warehouse_name' => $transfer->fromWarehouse?->name,
            'to_warehouse_id' => (int) $transfer->to_warehouse_id,
            'to_warehouse_name' => $transfer->toWarehouse?->name,
            'base_quantity' => $firstItem ? (float) $firstItem->base_quantity : 0.0,
            'status' => $transfer->status->value,
        ];
    }

    public function getSummary(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleBranchIds);

        // Terapkan filter cakupan (branch, warehouse, product, category, type, search)
        // namun kecualikan stock_status agar seluruh KPI card tetap interaktif untuk berpindah filter.
        $summaryRequest = Request::create($request->getPathInfo(), 'GET', [
            'filter' => collect((array) $request->input('filter', []))
                ->except('stock_status')
                ->all(),
        ]);

        $filtered = QueryBuilder::for($baseQuery, $summaryRequest)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId, includeStockStatus: false))
            ->getEloquentBuilder();

        $effectiveMinExpr = $this->effectiveMinExpression();

        $agg = $filtered
            ->reorder()
            ->select([])
            ->selectRaw('COUNT(*) as total_records')
            ->selectRaw('COALESCE(SUM(warehouse_stocks.quantity), 0) as total_on_hand_units')
            ->selectRaw('COALESCE(SUM(warehouse_stocks.quantity * warehouse_stocks.avg_cost), 0) as total_stock_value')
            ->selectRaw('SUM(CASE WHEN warehouse_stocks.quantity < 0 THEN 1 ELSE 0 END) as negative_stock_count')
            ->selectRaw('SUM(CASE WHEN warehouse_stocks.quantity = 0 THEN 1 ELSE 0 END) as out_of_stock_count')
            ->selectRaw("SUM(CASE WHEN warehouse_stocks.quantity > 0 AND {$effectiveMinExpr} > 0 AND warehouse_stocks.quantity <= {$effectiveMinExpr} THEN 1 ELSE 0 END) as low_stock_count")
            ->selectRaw('SUM(CASE WHEN wst.max_quantity IS NOT NULL AND wst.max_quantity > 0 AND warehouse_stocks.quantity > wst.max_quantity THEN 1 ELSE 0 END) as overstock_count')
            ->first();

        return [
            'total_records' => (int) ($agg->total_records ?? 0),
            'total_on_hand_units' => round((float) ($agg->total_on_hand_units ?? 0), 4),
            'total_stock_value' => $canViewCost ? round((float) ($agg->total_stock_value ?? 0), 2) : null,
            'low_stock_count' => (int) ($agg->low_stock_count ?? 0),
            'out_of_stock_count' => (int) ($agg->out_of_stock_count ?? 0),
            'negative_stock_count' => (int) ($agg->negative_stock_count ?? 0),
            'overstock_count' => (int) ($agg->overstock_count ?? 0),
            'can_view_cost' => $canViewCost,
        ];
    }

    public function getDetail(int $warehouseStockId): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $row = $this->buildBaseQuery($merchantId, $accessibleBranchIds)
            ->where('warehouse_stocks.id', $warehouseStockId)
            ->first();

        abort_if(! $row, 404, 'Data stok tidak ditemukan.');

        $rows = collect([$row]);
        $this->hydrateStockRows($rows, $merchantId, $canViewCost);
        $stock = $rows->first();

        $warehouseId = (int) $stock->warehouse_id;
        $variantId = (int) $stock->product_variant_id;
        $onHandQty = (float) $stock->quantity;

        // 1. Konversi Multi-Satuan (product_variant_units)
        $unitConversions = DB::table('product_variant_units as pvu')
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->where('pvu.merchant_id', $merchantId)
            ->where('pvu.product_variant_id', $variantId)
            ->whereNull('pvu.deleted_at')
            ->where('pvu.is_active', true)
            ->orderByDesc('pvu.is_base')
            ->orderBy('pvu.conversion_value')
            ->get([
                'pvu.unit_id',
                'u.name as unit_name',
                'u.code as unit_code',
                'pvu.conversion_value',
                'pvu.is_base',
                'pvu.barcode',
            ])
            ->map(function ($unit) use ($onHandQty) {
                $conv = (float) $unit->conversion_value;

                return [
                    'unit_id' => (int) $unit->unit_id,
                    'unit_name' => $unit->unit_name,
                    'unit_code' => $unit->unit_code,
                    'conversion_value' => $conv,
                    'is_base' => (bool) $unit->is_base,
                    'barcode' => $unit->barcode,
                    'converted_quantity' => $conv > 0 ? round($onHandQty / $conv, 4) : 0.0,
                ];
            })
            ->values()
            ->all();

        // 2. Batch & Kedaluwarsa Aktif (FEFO)
        $activeBatches = [];
        if ($this->tableExists('stock_batches')) {
            $activeBatches = DB::table('stock_batches')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $variantId)
                ->where('qty_remaining', '>', 0)
                ->orderBy('expiry_date')
                ->orderBy('id')
                ->limit(20)
                ->get(['id', 'batch_number', 'expiry_date', 'qty_received', 'qty_remaining', 'unit_cost'])
                ->map(fn ($b) => [
                    'id' => (int) $b->id,
                    'batch_number' => $b->batch_number,
                    'expiry_date' => $b->expiry_date,
                    'qty_received' => (float) $b->qty_received,
                    'qty_remaining' => (float) $b->qty_remaining,
                    'unit_cost' => $canViewCost ? (float) $b->unit_cost : null,
                ])
                ->values()
                ->all();
        }

        // 3. 10 Mutasi Terakhir (Mini Stock Card)
        $recentMutations = [];
        if ($this->tableExists('stock_mutations')) {
            $recentMutations = DB::table('stock_mutations')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('product_variant_id', $variantId)
                ->orderByDesc('mutated_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get([
                    'id', 'mutation_type', 'quantity', 'quantity_before', 'quantity_after',
                    'unit_cost', 'total_cost', 'avg_cost_after',
                    'reference_type', 'reference_number', 'notes', 'mutated_at',
                ])
                ->map(fn ($m) => [
                    'id' => (int) $m->id,
                    'mutation_type' => $m->mutation_type,
                    'quantity' => (float) $m->quantity,
                    'quantity_before' => (float) $m->quantity_before,
                    'quantity_after' => (float) $m->quantity_after,
                    'unit_cost' => $canViewCost ? (float) $m->unit_cost : null,
                    'total_cost' => $canViewCost ? (float) $m->total_cost : null,
                    'avg_cost_after' => $canViewCost ? (float) $m->avg_cost_after : null,
                    'reference_type' => $m->reference_type,
                    'reference_number' => $m->reference_number,
                    'notes' => $m->notes,
                    'mutated_at' => $m->mutated_at ? Carbon::parse($m->mutated_at)->toIso8601String() : null,
                ])
                ->values()
                ->all();
        }

        // 4. Transfer Masuk Dalam Perjalanan (In-Transit)
        $incomingTransfers = [];
        if ($this->tableExists('stock_transfers') && $this->tableExists('stock_transfer_items')) {
            $incomingTransfers = DB::table('stock_transfer_items as sti')
                ->join('stock_transfers as st', 'st.id', '=', 'sti.stock_transfer_id')
                ->join('warehouses as fw', 'fw.id', '=', 'st.from_warehouse_id')
                ->where('st.merchant_id', $merchantId)
                ->where('st.status', 'shipped')
                ->whereNull('st.deleted_at')
                ->where('st.to_warehouse_id', $warehouseId)
                ->where('sti.product_variant_id', $variantId)
                ->orderBy('st.transfer_date')
                ->get([
                    'st.id',
                    'st.document_number',
                    'st.transfer_date',
                    'fw.name as from_warehouse_name',
                    'sti.base_quantity',
                ])
                ->map(fn ($t) => [
                    'id' => (int) $t->id,
                    'document_number' => $t->document_number,
                    'transfer_date' => $t->transfer_date,
                    'from_warehouse_name' => $t->from_warehouse_name,
                    'base_quantity' => (float) $t->base_quantity,
                ])
                ->values()
                ->all();
        }

        // 5. Purchase Order Terbuka (On-Order)
        $openPurchaseOrders = [];
        if ($this->tableExists('purchase_orders') && $this->tableExists('purchase_order_items')) {
            $openPurchaseOrders = DB::table('purchase_order_items as poi')
                ->join('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')
                ->leftJoin('suppliers as sup', 'sup.id', '=', 'po.supplier_id')
                ->where('po.merchant_id', $merchantId)
                ->whereIn('po.status', ['approved', 'partially_received'])
                ->whereNull('po.deleted_at')
                ->where('po.warehouse_id', $warehouseId)
                ->where('poi.product_variant_id', $variantId)
                ->whereRaw('(poi.base_quantity - poi.received_base_quantity) > 0')
                ->orderBy('po.expected_date')
                ->orderBy('po.order_date')
                ->get([
                    'po.id',
                    'po.document_number',
                    'po.order_date',
                    'po.expected_date',
                    'po.status',
                    'sup.name as supplier_name',
                    DB::raw('(poi.base_quantity - poi.received_base_quantity) as remaining_base_quantity'),
                ])
                ->map(fn ($po) => [
                    'id' => (int) $po->id,
                    'document_number' => $po->document_number,
                    'order_date' => $po->order_date,
                    'expected_date' => $po->expected_date,
                    'status' => $po->status,
                    'supplier_name' => $po->supplier_name,
                    'remaining_base_quantity' => (float) $po->remaining_base_quantity,
                ])
                ->values()
                ->all();
        }

        return [
            'stock' => [
                'id' => (int) $stock->id,
                'product_id' => (int) $stock->product_id,
                'product_name' => $stock->product_name,
                'product_type' => $stock->product_type,
                'is_product_active' => (bool) ($stock->is_product_active ?? true),
                'product_variant_id' => $variantId,
                'variant_name' => $stock->variant_name,
                'sku' => $stock->sku,
                'branch_id' => $stock->branch_id !== null ? (int) $stock->branch_id : null,
                'branch_name' => $stock->branch_name,
                'branches' => $stock->branches ?? [],
                'warehouse_id' => $warehouseId,
                'warehouse_name' => $stock->warehouse_name,
                'warehouse_code' => $stock->warehouse_code ?? null,
                'warehouse_type' => $stock->warehouse_type ?? 'storage',
                'warehouse_role' => $stock->warehouse_role ?? 'backroom',
                'is_warehouse_active' => (bool) ($stock->is_warehouse_active ?? true),
                'quantity' => $onHandQty,
                'in_transit_quantity' => (float) ($stock->in_transit_quantity ?? 0),
                'on_order_quantity' => (float) ($stock->on_order_quantity ?? 0),
                'projected_quantity' => (float) ($stock->projected_quantity ?? $onHandQty),
                'threshold_id' => $stock->threshold_id !== null ? (int) $stock->threshold_id : null,
                'min_quantity' => $stock->min_quantity !== null ? (float) $stock->min_quantity : null,
                'min_quantity_source' => $stock->min_quantity_source ?? null,
                'max_quantity' => $stock->max_quantity !== null ? (float) $stock->max_quantity : null,
                'stock_status' => $stock->stock_status ?? 'in_stock',
                'base_unit_name' => $stock->base_unit_name ?? '',
                'base_unit_code' => $stock->base_unit_code ?? '',
                'can_view_cost' => $canViewCost,
                'avg_cost' => $canViewCost ? (float) $stock->avg_cost : null,
                'stock_value' => $canViewCost ? (float) ($stock->stock_value ?? 0) : null,
                'last_mutated_at' => $stock->last_mutated_at
                    ? Carbon::parse($stock->last_mutated_at)->toIso8601String()
                    : null,
            ],
            'unit_conversions' => $unitConversions,
            'active_batches' => $activeBatches,
            'recent_mutations' => $recentMutations,
            'incoming_transfers' => $incomingTransfers,
            'open_purchase_orders' => $openPurchaseOrders,
        ];
    }

    public function upsertThreshold(array $data): WarehouseStockThreshold
    {
        $merchantId = $this->requireMerchant();
        $warehouseId = (int) $data['warehouse_id'];
        $variantId = (int) $data['product_variant_id'];

        $warehouseExists = DB::table('warehouses')
            ->where('id', $warehouseId)
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $warehouseExists) {
            throw ValidationException::withMessages(['warehouse_id' => 'Gudang tidak ditemukan.']);
        }

        $this->assertCanAccessWarehouse($merchantId, $warehouseId);

        $variantExists = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('pv.id', $variantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->where('p.track_stock', true)
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->exists();

        if (! $variantExists) {
            throw ValidationException::withMessages(['product_variant_id' => 'Varian produk tidak valid atau tidak melacak stok.']);
        }

        return WarehouseStockThreshold::query()->updateOrCreate(
            [
                'merchant_id' => $merchantId,
                'warehouse_id' => $warehouseId,
                'product_variant_id' => $variantId,
            ],
            [
                'min_quantity' => round((float) $data['min_quantity'], 4),
                'max_quantity' => round((float) $data['max_quantity'], 4),
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]
        );
    }

    public function deleteThreshold(int $thresholdId): void
    {
        $merchantId = $this->requireMerchant();

        $threshold = WarehouseStockThreshold::query()
            ->where('merchant_id', $merchantId)
            ->find($thresholdId);

        abort_if(! $threshold, 404, 'Batas stok tidak ditemukan.');

        $this->assertCanAccessWarehouse($merchantId, (int) $threshold->warehouse_id);

        $threshold->delete();
    }

    public function streamExportCsv(Request $request): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $query = QueryBuilder::for($this->buildBaseQuery($merchantId, $accessibleBranchIds), $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId, includeStockStatus: true))
            ->allowedSorts(...$this->buildAllowedSorts($canViewCost))
            ->defaultSort('product_name')
            ->getEloquentBuilder();

        $filename = 'stok-produk-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query, $merchantId, $canViewCost) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            // UTF-8 BOM agar Excel membaca karakter Indonesia dengan benar
            fwrite($out, "\xEF\xBB\xBF");

            $headers = [
                'Produk / Bahan', 'Jenis', 'Varian', 'SKU', 'Gudang', 'Kode Gudang', 'Peran Lokasi', 'Cabang Terafiliasi',
                'Stok On Hand', 'In-Transit (Masuk)', 'On Order (PO)', 'Proyeksi Stok', 'Satuan',
                'Min Stok', 'Max Stok', 'Status Stok',
            ];
            if ($canViewCost) {
                $headers[] = 'HPP Rata-rata';
                $headers[] = 'Nilai Persediaan';
            }
            $headers[] = 'Mutasi Terakhir';

            fputcsv($out, $headers);

            $productTypeLabels = [
                'product' => 'Produk Jadi',
                'raw_material' => 'Bahan Baku',
                'semi_finished' => 'Setengah Jadi',
            ];
            $roleLabels = [
                'pos_primary' => 'Stok Outlet (POS)',
                'backroom' => 'Gudang Cabang',
                'distribution_center' => 'Gudang Pusat (DC)',
            ];
            $statusLabels = [
                'in_stock' => 'Aman',
                'low_stock' => 'Menipis',
                'out_of_stock' => 'Habis',
                'negative' => 'Negatif',
                'overstock' => 'Overstock',
            ];

            $query->orderBy('warehouse_stocks.id')->chunk(500, function (Collection $chunk) use ($out, $merchantId, $canViewCost, $productTypeLabels, $roleLabels, $statusLabels) {
                $this->hydrateStockRows($chunk, $merchantId, $canViewCost);

                foreach ($chunk as $row) {
                    $branchNames = collect($row->branches ?? [])->pluck('name')->implode(', ');
                    if ($branchNames === '') {
                        $branchNames = 'Gudang Pusat / Independen';
                    }

                    $csvRow = [
                        $this->sanitizeCsvCell((string) $row->product_name),
                        $productTypeLabels[$row->product_type] ?? 'Produk Jadi',
                        $this->sanitizeCsvCell((string) ($row->variant_name ?: 'Default')),
                        $this->sanitizeCsvCell((string) $row->sku),
                        $this->sanitizeCsvCell((string) $row->warehouse_name),
                        $this->sanitizeCsvCell((string) ($row->warehouse_code ?? '')),
                        $roleLabels[$row->warehouse_role ?? 'backroom'] ?? 'Gudang Cabang',
                        $this->sanitizeCsvCell($branchNames),
                        number_format((float) $row->quantity, 4, '.', ''),
                        number_format((float) ($row->in_transit_quantity ?? 0), 4, '.', ''),
                        number_format((float) ($row->on_order_quantity ?? 0), 4, '.', ''),
                        number_format((float) ($row->projected_quantity ?? $row->quantity), 4, '.', ''),
                        $this->sanitizeCsvCell((string) ($row->base_unit_code ?: $row->base_unit_name)),
                        $row->min_quantity !== null ? number_format((float) $row->min_quantity, 4, '.', '') : '',
                        $row->max_quantity !== null ? number_format((float) $row->max_quantity, 4, '.', '') : '',
                        $statusLabels[$row->stock_status ?? 'in_stock'] ?? 'Aman',
                    ];

                    if ($canViewCost) {
                        $csvRow[] = number_format((float) ($row->avg_cost ?? 0), 2, '.', '');
                        $csvRow[] = number_format((float) ($row->stock_value ?? 0), 2, '.', '');
                    }

                    $csvRow[] = $row->last_mutated_at
                        ? Carbon::parse($row->last_mutated_at)->toIso8601String()
                        : '';

                    fputcsv($out, $csvRow);
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function getFilterOptions(): array
    {
        $merchantId = $this->requireMerchant();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $branchesQuery = Branch::query()
            ->where('branches.merchant_id', $merchantId)
            ->where('branches.is_active', true)
            ->whereNull('branches.deleted_at')
            ->whereExists(function ($sub) use ($merchantId) {
                $sub->selectRaw('1')
                    ->from('branch_warehouses as bw')
                    ->join('warehouses as w', 'w.id', '=', 'bw.warehouse_id')
                    ->whereColumn('bw.branch_id', 'branches.id')
                    ->where('bw.merchant_id', $merchantId)
                    ->where('bw.is_active', true)
                    ->where('w.merchant_id', $merchantId)
                    ->where('w.is_active', true)
                    ->whereNull('w.deleted_at');
            });

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $branchesQuery->whereRaw('1 = 0');
            } else {
                $branchesQuery->whereIn('branches.id', $accessibleBranchIds);
            }
        }

        $branches = $branchesQuery
            ->select('branches.id', 'branches.name', 'branches.code')
            ->orderBy('branches.name')
            ->get();

        // Gudang unik: mencakup gudang cabang aktif DAN gudang independen/pusat (untuk user is_all_branches)
        $warehousesQuery = Warehouse::query()
            ->where('warehouses.merchant_id', $merchantId)
            ->where('warehouses.is_active', true)
            ->whereNull('warehouses.deleted_at');

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $warehousesQuery->whereRaw('1 = 0');
            } else {
                $warehousesQuery->whereExists(function ($sub) use ($merchantId, $accessibleBranchIds) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as bw')
                        ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                        ->whereColumn('bw.warehouse_id', 'warehouses.id')
                        ->where('bw.merchant_id', $merchantId)
                        ->where('bw.is_active', true)
                        ->where('b.merchant_id', $merchantId)
                        ->where('b.is_active', true)
                        ->whereNull('b.deleted_at')
                        ->whereIn('b.id', $accessibleBranchIds);
                });
            }
        }

        $hasSystemOutletCol = Schema::hasColumn('warehouses', 'is_system_outlet');
        $warehouseSelect = ['warehouses.id', 'warehouses.name', 'warehouses.code', 'warehouses.type'];
        if ($hasSystemOutletCol) {
            $warehouseSelect[] = 'warehouses.is_system_outlet';
        }

        $rawWarehouses = $warehousesQuery
            ->select($warehouseSelect)
            ->orderBy('warehouses.name')
            ->get();

        $warehouseIds = $rawWarehouses->pluck('id')->all();
        $branchLinksByWarehouse = collect();
        if (! empty($warehouseIds)) {
            $linkQuery = DB::table('branch_warehouses as bw')
                ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                ->where('bw.merchant_id', $merchantId)
                ->where('bw.is_active', true)
                ->where('b.merchant_id', $merchantId)
                ->where('b.is_active', true)
                ->whereNull('b.deleted_at')
                ->whereIn('bw.warehouse_id', $warehouseIds);

            if ($accessibleBranchIds !== null && $accessibleBranchIds !== []) {
                $linkQuery->whereIn('b.id', $accessibleBranchIds);
            }

            $branchLinksByWarehouse = $linkQuery
                ->orderByDesc('bw.is_primary')
                ->orderBy('b.name')
                ->get(['bw.warehouse_id', 'b.id as branch_id', 'bw.is_primary'])
                ->groupBy('warehouse_id');
        }

        $warehouses = $rawWarehouses->map(function ($wh) use ($branchLinksByWarehouse, $hasSystemOutletCol) {
            $links = $branchLinksByWarehouse->get($wh->id) ?? collect();
            $branchIds = $links
                ->pluck('branch_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $primaryBranchIds = $links
                ->filter(fn ($l) => (bool) $l->is_primary)
                ->pluck('branch_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $whType = $wh->type ?? 'storage';
            $isSystemOutlet = $hasSystemOutletCol ? (bool) ($wh->is_system_outlet ?? false) : false;
            if ($primaryBranchIds !== []) {
                $role = 'pos_primary';
            } elseif ($whType === 'distribution_center' || $branchIds === []) {
                $role = 'distribution_center';
            } else {
                $role = 'backroom';
            }

            return [
                'id' => (int) $wh->id,
                'name' => $wh->name,
                'code' => $wh->code,
                'type' => $whType,
                'is_system_outlet' => $isSystemOutlet,
                'warehouse_role' => $role,
                'branch_id' => $branchIds[0] ?? null,
                'branch_ids' => $branchIds,
                'primary_branch_ids' => $primaryBranchIds,
            ];
        })->values();

        $categories = [];
        if ($this->tableExists('categories')) {
            $categories = DB::table('categories')
                ->where(function ($q) use ($merchantId) {
                    $q->where('merchant_id', $merchantId)->orWhereNull('merchant_id');
                })
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name', 'code'])
                ->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'code' => $c->code])
                ->values()
                ->all();
        }

        return [
            'branches' => $branches,
            'warehouses' => $warehouses,
            'has_physical_warehouses' => $warehouses->contains(fn (array $w) => ! $w['is_system_outlet']),
            'categories' => $categories,
        ];
    }

    // -------------------------------------------------------
    // Internal Query Builders & Batch Hydration
    // -------------------------------------------------------

    private function buildBaseQuery(int $merchantId, ?array $accessibleBranchIds): Builder
    {
        $query = $this->model->newQuery()
            ->join('warehouses', 'warehouses.id', '=', 'warehouse_stocks.warehouse_id')
            ->join('product_variants', 'product_variants.id', '=', 'warehouse_stocks.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->leftJoin('product_variant_units as base_units', function ($join) use ($merchantId) {
                $join->on('base_units.product_variant_id', '=', 'product_variants.id')
                    ->where('base_units.merchant_id', '=', $merchantId)
                    ->where('base_units.is_base', '=', true)
                    ->whereNull('base_units.deleted_at');
            })
            ->leftJoin('units as base_unit', 'base_unit.id', '=', 'base_units.unit_id')
            ->leftJoin('warehouse_stock_thresholds as wst', function ($join) use ($merchantId) {
                $join->on('wst.warehouse_id', '=', 'warehouse_stocks.warehouse_id')
                    ->on('wst.product_variant_id', '=', 'warehouse_stocks.product_variant_id')
                    ->where('wst.merchant_id', '=', $merchantId)
                    ->where('wst.is_active', '=', true);
            })
            ->where('warehouse_stocks.merchant_id', $merchantId)
            ->where('warehouses.merchant_id', $merchantId)
            ->where('product_variants.merchant_id', $merchantId)
            ->where('products.merchant_id', $merchantId)
            ->whereIn('products.type', ['product', 'raw_material', 'semi_finished'])
            ->where('products.track_stock', true)
            ->whereNull('warehouses.deleted_at')
            ->whereNull('product_variants.deleted_at')
            ->whereNull('products.deleted_at')
            // Standar ERP: item/gudang nonaktif tetap tampil jika masih memiliki saldo fisik (!= 0)
            ->where(function (Builder $q) {
                $q->where(function (Builder $active) {
                    $active->where('warehouses.is_active', true)
                        ->where('products.is_active', true)
                        ->where('product_variants.is_active', true);
                })->orWhere('warehouse_stocks.quantity', '<>', 0);
            });

        // Produk menu ber-resep aktif (make-to-order) melacak stok lewat bahan bakunya,
        // kecuali masih memiliki saldo fisik aktual (!= 0) di gudang.
        if ($this->tableExists('product_recipes')) {
            $query->where(function (Builder $q) use ($merchantId) {
                $q->whereNotExists(function ($sub) use ($merchantId) {
                    $sub->selectRaw('1')
                        ->from('product_recipes as pr')
                        ->whereColumn('pr.product_variant_id', 'product_variants.id')
                        ->where('pr.merchant_id', $merchantId)
                        ->where('pr.is_active', true)
                        ->whereNull('pr.deleted_at');
                })->orWhere('warehouse_stocks.quantity', '<>', 0);
            });
        }

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereExists(function ($sub) use ($merchantId, $accessibleBranchIds) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as ubw')
                        ->join('branches as ub', 'ub.id', '=', 'ubw.branch_id')
                        ->whereColumn('ubw.warehouse_id', 'warehouse_stocks.warehouse_id')
                        ->where('ubw.merchant_id', $merchantId)
                        ->where('ubw.is_active', true)
                        ->where('ub.merchant_id', $merchantId)
                        ->whereNull('ub.deleted_at')
                        ->whereIn('ub.id', $accessibleBranchIds);
                });
            }
        }

        $selects = [
            'warehouse_stocks.id',
            'products.id as product_id',
            'products.name as product_name',
            'products.type as product_type',
            'products.is_active as is_product_active',
            'product_variants.id as product_variant_id',
            'product_variants.name as variant_name',
            'product_variants.sku',
            'warehouses.id as warehouse_id',
            'warehouses.name as warehouse_name',
            'warehouses.code as warehouse_code',
            'warehouses.type as warehouse_type',
            'warehouses.is_active as is_warehouse_active',
            'warehouse_stocks.quantity',
            'base_unit.name as base_unit_name',
            'base_unit.code as base_unit_code',
            'warehouse_stocks.avg_cost',
            'warehouse_stocks.last_mutated_at',
            'wst.id as threshold_id',
            'wst.min_quantity as threshold_min_quantity',
            'wst.max_quantity as threshold_max_quantity',
        ];

        if ($this->hasProductMinStockColumn()) {
            $selects[] = 'products.min_stock as product_min_stock';
        } else {
            $selects[] = DB::raw('NULL as product_min_stock');
        }

        return $query->select($selects);
    }

    private function buildAllowedFilters(int $merchantId, bool $includeStockStatus): array
    {
        $filters = [
            AllowedFilter::callback('branch_id', function (Builder $query, mixed $value) use ($merchantId) {
                $branchId = (int) $value;
                $query->whereExists(function ($sub) use ($merchantId, $branchId) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as filter_bw')
                        ->join('branches as filter_branch', 'filter_branch.id', '=', 'filter_bw.branch_id')
                        ->whereColumn('filter_bw.warehouse_id', 'warehouse_stocks.warehouse_id')
                        ->where('filter_bw.merchant_id', $merchantId)
                        ->where('filter_bw.is_active', true)
                        ->where('filter_branch.merchant_id', $merchantId)
                        ->whereNull('filter_branch.deleted_at')
                        ->where('filter_branch.id', $branchId);
                });
            }),
            AllowedFilter::exact('warehouse_id', 'warehouse_stocks.warehouse_id'),
            AllowedFilter::exact('product_id', 'products.id'),
            AllowedFilter::exact('product_type', 'products.type'),
            AllowedFilter::callback('warehouse_role', function (Builder $query, mixed $value) use ($merchantId) {
                $role = (string) $value;
                if ($role === 'pos_primary') {
                    $query->whereExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as role_bw')
                            ->join('branches as role_b', 'role_b.id', '=', 'role_bw.branch_id')
                            ->whereColumn('role_bw.warehouse_id', 'warehouse_stocks.warehouse_id')
                            ->where('role_bw.merchant_id', $merchantId)
                            ->where('role_bw.is_active', true)
                            ->where('role_bw.is_primary', true)
                            ->where('role_b.merchant_id', $merchantId)
                            ->whereNull('role_b.deleted_at');
                    });
                } elseif ($role === 'backroom') {
                    $query->where('warehouses.type', '<>', 'distribution_center')
                        ->whereExists(function ($sub) use ($merchantId) {
                            $sub->selectRaw('1')
                                ->from('branch_warehouses as role_bw')
                                ->join('branches as role_b', 'role_b.id', '=', 'role_bw.branch_id')
                                ->whereColumn('role_bw.warehouse_id', 'warehouse_stocks.warehouse_id')
                                ->where('role_bw.merchant_id', $merchantId)
                                ->where('role_bw.is_active', true)
                                ->where('role_b.merchant_id', $merchantId)
                                ->whereNull('role_b.deleted_at');
                        })
                        ->whereNotExists(function ($sub) use ($merchantId) {
                            $sub->selectRaw('1')
                                ->from('branch_warehouses as role_bw_p')
                                ->join('branches as role_b_p', 'role_b_p.id', '=', 'role_bw_p.branch_id')
                                ->whereColumn('role_bw_p.warehouse_id', 'warehouse_stocks.warehouse_id')
                                ->where('role_bw_p.merchant_id', $merchantId)
                                ->where('role_bw_p.is_active', true)
                                ->where('role_bw_p.is_primary', true)
                                ->where('role_b_p.merchant_id', $merchantId)
                                ->whereNull('role_b_p.deleted_at');
                        });
                } elseif ($role === 'distribution_center') {
                    $query->where(function (Builder $q) use ($merchantId) {
                        $q->where('warehouses.type', 'distribution_center')
                            ->orWhereNotExists(function ($sub) use ($merchantId) {
                                $sub->selectRaw('1')
                                    ->from('branch_warehouses as role_bw_dc')
                                    ->join('branches as role_b_dc', 'role_b_dc.id', '=', 'role_bw_dc.branch_id')
                                    ->whereColumn('role_bw_dc.warehouse_id', 'warehouse_stocks.warehouse_id')
                                    ->where('role_bw_dc.merchant_id', $merchantId)
                                    ->where('role_bw_dc.is_active', true)
                                    ->where('role_b_dc.merchant_id', $merchantId)
                                    ->whereNull('role_b_dc.deleted_at');
                            });
                    })->whereNotExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as role_bw_p2')
                            ->join('branches as role_b_p2', 'role_b_p2.id', '=', 'role_bw_p2.branch_id')
                            ->whereColumn('role_bw_p2.warehouse_id', 'warehouse_stocks.warehouse_id')
                            ->where('role_bw_p2.merchant_id', $merchantId)
                            ->where('role_bw_p2.is_active', true)
                            ->where('role_bw_p2.is_primary', true)
                            ->where('role_b_p2.merchant_id', $merchantId)
                            ->whereNull('role_b_p2.deleted_at');
                    });
                }
            }),
            AllowedFilter::callback('category_id', function (Builder $query, mixed $value) {
                if (! $this->tableExists('product_categories')) {
                    return;
                }
                $categoryId = (int) $value;
                $query->whereExists(function ($sub) use ($categoryId) {
                    $sub->selectRaw('1')
                        ->from('product_categories as pc')
                        ->whereColumn('pc.product_id', 'products.id')
                        ->where('pc.category_id', $categoryId);
                });
            }),
            AllowedFilter::callback('search', function (Builder $query, mixed $value) use ($merchantId) {
                $raw = trim((string) $value);
                if ($raw === '') {
                    return;
                }

                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $raw);
                $keyword = '%'.$escaped.'%';
                $operator = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
                $grammar = $query->getGrammar();

                $query->where(function (Builder $q) use ($keyword, $operator, $grammar, $merchantId) {
                    foreach (['products.name', 'product_variants.name', 'product_variants.sku', 'warehouses.name', 'warehouses.code'] as $column) {
                        $wrapped = $grammar->wrap($column);
                        $q->orWhereRaw("{$wrapped} {$operator} ? ESCAPE '\\'", [$keyword]);
                    }

                    $q->orWhereExists(function ($sub) use ($merchantId, $keyword, $operator, $grammar) {
                        $barcodeCol = $grammar->wrap('search_pvu.barcode');
                        $sub->selectRaw('1')
                            ->from('product_variant_units as search_pvu')
                            ->whereColumn('search_pvu.product_variant_id', 'product_variants.id')
                            ->where('search_pvu.merchant_id', $merchantId)
                            ->whereNull('search_pvu.deleted_at')
                            ->whereNotNull('search_pvu.barcode')
                            ->whereRaw("{$barcodeCol} {$operator} ? ESCAPE '\\'", [$keyword]);
                    });
                });
            }),
        ];

        if ($includeStockStatus) {
            $effectiveMinExpr = $this->effectiveMinExpression();

            $filters[] = AllowedFilter::callback('stock_status', function (Builder $query, mixed $value) use ($effectiveMinExpr) {
                match ((string) $value) {
                    'negative' => $query->where('warehouse_stocks.quantity', '<', 0),
                    'out_of_stock' => $query->where('warehouse_stocks.quantity', '=', 0),
                    'low_stock' => $query
                        ->where('warehouse_stocks.quantity', '>', 0)
                        ->whereRaw("{$effectiveMinExpr} > 0 AND warehouse_stocks.quantity <= {$effectiveMinExpr}"),
                    'overstock' => $query
                        ->whereNotNull('wst.max_quantity')
                        ->where('wst.max_quantity', '>', 0)
                        ->whereColumn('warehouse_stocks.quantity', '>', 'wst.max_quantity'),
                    'in_stock' => $query->where('warehouse_stocks.quantity', '>', 0),
                    default => null,
                };
            });
        }

        return $filters;
    }

    private function buildAllowedSorts(bool $canViewCost): array
    {
        $sorts = [
            AllowedSort::field('product_name', 'products.name'),
            AllowedSort::field('sku', 'product_variants.sku'),
            AllowedSort::field('warehouse_name', 'warehouses.name'),
            AllowedSort::field('quantity', 'warehouse_stocks.quantity'),
            AllowedSort::field('last_mutated_at', 'warehouse_stocks.last_mutated_at'),
            // Backward-compatible column-qualified aliases
            'products.name',
            'product_variants.sku',
            'warehouse_stocks.quantity',
            'warehouse_stocks.last_mutated_at',
        ];

        if ($canViewCost) {
            $sorts[] = AllowedSort::field('avg_cost', 'warehouse_stocks.avg_cost');
            $sorts[] = AllowedSort::callback('stock_value', function (Builder $query, bool $descending) {
                $direction = $descending ? 'DESC' : 'ASC';
                $query->orderByRaw("(warehouse_stocks.quantity * warehouse_stocks.avg_cost) {$direction}");
            });
        }

        return $sorts;
    }

    /**
     * Batch hydrate (0 N+1) untuk cabang terafiliasi, stok In-Transit, stok On-Order PO,
     * status kesehatan stok, serta masking HPP/valuasi.
     */
    private function hydrateStockRows(Collection $rows, int $merchantId, bool $canViewCost, ?int $selectedBranchId = null): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $warehouseIds = $rows->pluck('warehouse_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $variantIds = $rows->pluck('product_variant_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        // 1. Affiliated Branches (1 batch query)
        $branchesByWarehouse = DB::table('branch_warehouses as bw')
            ->join('branches as b', 'b.id', '=', 'bw.branch_id')
            ->where('bw.merchant_id', $merchantId)
            ->where('bw.is_active', true)
            ->where('b.merchant_id', $merchantId)
            ->whereNull('b.deleted_at')
            ->whereIn('bw.warehouse_id', $warehouseIds)
            ->orderByDesc('bw.is_primary')
            ->orderBy('b.name')
            ->get(['bw.warehouse_id', 'b.id', 'b.name', 'b.code', 'bw.is_primary'])
            ->groupBy('warehouse_id');

        // 2. In-Transit Incoming from Stock Transfers (1 batch query)
        $inTransitMap = [];
        if ($this->tableExists('stock_transfers') && $this->tableExists('stock_transfer_items')) {
            $inTransitRows = DB::table('stock_transfer_items as sti')
                ->join('stock_transfers as st', 'st.id', '=', 'sti.stock_transfer_id')
                ->where('st.merchant_id', $merchantId)
                ->where('st.status', 'shipped')
                ->whereNull('st.deleted_at')
                ->whereIn('st.to_warehouse_id', $warehouseIds)
                ->whereIn('sti.product_variant_id', $variantIds)
                ->groupBy('st.to_warehouse_id', 'sti.product_variant_id')
                ->select([
                    'st.to_warehouse_id as warehouse_id',
                    'sti.product_variant_id',
                    DB::raw('SUM(sti.base_quantity) as total_qty'),
                ])
                ->get();

            foreach ($inTransitRows as $tr) {
                $inTransitMap["{$tr->warehouse_id}:{$tr->product_variant_id}"] = (float) $tr->total_qty;
            }
        }

        // 3. On-Order Incoming from Open Purchase Orders (1 batch query)
        $onOrderMap = [];
        if ($this->tableExists('purchase_orders') && $this->tableExists('purchase_order_items')) {
            $onOrderRows = DB::table('purchase_order_items as poi')
                ->join('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')
                ->where('po.merchant_id', $merchantId)
                ->whereIn('po.status', ['approved', 'partially_received'])
                ->whereNull('po.deleted_at')
                ->whereIn('po.warehouse_id', $warehouseIds)
                ->whereIn('poi.product_variant_id', $variantIds)
                ->groupBy('po.warehouse_id', 'poi.product_variant_id')
                ->select([
                    'po.warehouse_id',
                    'poi.product_variant_id',
                    DB::raw('SUM(CASE WHEN (poi.base_quantity - poi.received_base_quantity) > 0 THEN (poi.base_quantity - poi.received_base_quantity) ELSE 0 END) as total_qty'),
                ])
                ->get();

            foreach ($onOrderRows as $po) {
                $onOrderMap["{$po->warehouse_id}:{$po->product_variant_id}"] = (float) $po->total_qty;
            }
        }

        foreach ($rows as $row) {
            $whId = (int) $row->warehouse_id;
            $varId = (int) $row->product_variant_id;
            $pairKey = "{$whId}:{$varId}";

            $whBranches = ($branchesByWarehouse->get($whId) ?? collect())
                ->map(fn ($b) => [
                    'id' => (int) $b->id,
                    'name' => $b->name,
                    'code' => $b->code,
                    'is_primary' => (bool) $b->is_primary,
                ])
                ->values()
                ->all();

            $row->branches = $whBranches;
            $row->branch_id = $whBranches[0]['id'] ?? null;
            $row->branch_name = $whBranches[0]['name'] ?? null;

            // Klasifikasi peran lokasi: Etalase/Area Jual (pos_primary) vs Gudang Belakang (backroom) vs Gudang Pusat (distribution_center)
            $isPrimary = false;
            if ($selectedBranchId !== null) {
                foreach ($whBranches as $b) {
                    if ($b['id'] === $selectedBranchId && $b['is_primary']) {
                        $isPrimary = true;
                        break;
                    }
                }
            } else {
                foreach ($whBranches as $b) {
                    if ($b['is_primary']) {
                        $isPrimary = true;
                        break;
                    }
                }
            }

            $whType = (string) ($row->warehouse_type ?? 'storage');
            if ($isPrimary) {
                $row->warehouse_role = 'pos_primary';
            } elseif ($whType === 'distribution_center' || $whBranches === []) {
                $row->warehouse_role = 'distribution_center';
            } else {
                $row->warehouse_role = 'backroom';
            }

            $qty = (float) $row->quantity;
            $inTransit = round($inTransitMap[$pairKey] ?? 0.0, 4);
            $onOrder = round($onOrderMap[$pairKey] ?? 0.0, 4);
            $projected = round($qty + $inTransit + $onOrder, 4);

            $row->in_transit_quantity = $inTransit;
            $row->on_order_quantity = $onOrder;
            $row->projected_quantity = $projected;

            $minQty = null;
            $minSource = null;
            if ($row->threshold_min_quantity !== null) {
                $minQty = (float) $row->threshold_min_quantity;
                $minSource = 'warehouse';
            } elseif ($row->product_min_stock !== null) {
                $minQty = (float) $row->product_min_stock;
                $minSource = 'product';
            }

            $maxQty = $row->threshold_max_quantity !== null ? (float) $row->threshold_max_quantity : null;

            $row->min_quantity = $minQty;
            $row->min_quantity_source = $minSource;
            $row->max_quantity = $maxQty;

            if ($row->id === null) {
                $row->stock_status = 'unstocked';
            } elseif ($qty < 0) {
                $row->stock_status = 'negative';
            } elseif ($qty == 0.0) {
                $row->stock_status = 'out_of_stock';
            } elseif ($minQty !== null && $minQty > 0 && $qty <= $minQty) {
                $row->stock_status = 'low_stock';
            } elseif ($maxQty !== null && $maxQty > 0 && $qty > $maxQty) {
                $row->stock_status = 'overstock';
            } else {
                $row->stock_status = 'in_stock';
            }

            $row->can_view_cost = $canViewCost;
            if ($canViewCost) {
                $row->stock_value = round($qty * (float) $row->avg_cost, 2);
            } else {
                $row->avg_cost = null;
                $row->stock_value = null;
            }
        }
    }

    private function effectiveMinExpression(): string
    {
        if ($this->hasProductMinStockColumn()) {
            return 'COALESCE(wst.min_quantity, products.min_stock, 0)';
        }

        return 'COALESCE(wst.min_quantity, 0)';
    }

    private function hasProductMinStockColumn(): bool
    {
        if (DB::getDriverName() === 'pgsql') {
            return true;
        }

        return Schema::hasColumn('products', 'min_stock');
    }

    private function hasProductCanBeSoldColumn(): bool
    {
        if (DB::getDriverName() === 'pgsql') {
            return true;
        }

        return Schema::hasColumn('products', 'can_be_sold');
    }

    private function applyWarehouseRoleConstraint(\Illuminate\Database\Query\Builder $query, string $warehouseColumn, int $merchantId, string $role): void
    {
        if ($role === 'pos_primary') {
            $query->whereExists(function ($sub) use ($merchantId, $warehouseColumn) {
                $sub->selectRaw('1')
                    ->from('branch_warehouses as role_bw')
                    ->join('branches as role_b', 'role_b.id', '=', 'role_bw.branch_id')
                    ->whereColumn('role_bw.warehouse_id', $warehouseColumn)
                    ->where('role_bw.merchant_id', $merchantId)
                    ->where('role_bw.is_active', true)
                    ->where('role_bw.is_primary', true)
                    ->where('role_b.merchant_id', $merchantId)
                    ->whereNull('role_b.deleted_at');
            });
        } elseif ($role === 'backroom') {
            $query->where('warehouses.type', '<>', 'distribution_center')
                ->whereExists(function ($sub) use ($merchantId, $warehouseColumn) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as role_bw')
                        ->join('branches as role_b', 'role_b.id', '=', 'role_bw.branch_id')
                        ->whereColumn('role_bw.warehouse_id', $warehouseColumn)
                        ->where('role_bw.merchant_id', $merchantId)
                        ->where('role_bw.is_active', true)
                        ->where('role_b.merchant_id', $merchantId)
                        ->whereNull('role_b.deleted_at');
                })
                ->whereNotExists(function ($sub) use ($merchantId, $warehouseColumn) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as role_bw_p')
                        ->join('branches as role_b_p', 'role_b_p.id', '=', 'role_bw_p.branch_id')
                        ->whereColumn('role_bw_p.warehouse_id', $warehouseColumn)
                        ->where('role_bw_p.merchant_id', $merchantId)
                        ->where('role_bw_p.is_active', true)
                        ->where('role_bw_p.is_primary', true)
                        ->where('role_b_p.merchant_id', $merchantId)
                        ->whereNull('role_b_p.deleted_at');
                });
        } elseif ($role === 'distribution_center') {
            $query->where(function ($q) use ($merchantId, $warehouseColumn) {
                $q->where('warehouses.type', 'distribution_center')
                    ->orWhereNotExists(function ($sub) use ($merchantId, $warehouseColumn) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as role_bw_dc')
                            ->join('branches as role_b_dc', 'role_b_dc.id', '=', 'role_bw_dc.branch_id')
                            ->whereColumn('role_bw_dc.warehouse_id', $warehouseColumn)
                            ->where('role_bw_dc.merchant_id', $merchantId)
                            ->where('role_bw_dc.is_active', true)
                            ->where('role_b_dc.merchant_id', $merchantId)
                            ->whereNull('role_b_dc.deleted_at');
                    });
            })->whereNotExists(function ($sub) use ($merchantId, $warehouseColumn) {
                $sub->selectRaw('1')
                    ->from('branch_warehouses as role_bw_p2')
                    ->join('branches as role_b_p2', 'role_b_p2.id', '=', 'role_bw_p2.branch_id')
                    ->whereColumn('role_bw_p2.warehouse_id', $warehouseColumn)
                    ->where('role_bw_p2.merchant_id', $merchantId)
                    ->where('role_bw_p2.is_active', true)
                    ->where('role_bw_p2.is_primary', true)
                    ->where('role_b_p2.merchant_id', $merchantId)
                    ->whereNull('role_b_p2.deleted_at');
            });
        }
    }

    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'pgsql') {
            return true;
        }

        return Schema::hasTable($table);
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }

    public function canViewCost(?Authenticatable $user = null): bool
    {
        $user ??= auth('merchant')->user();
        if (! $user) {
            return false;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
            return true;
        }

        if (method_exists($user, 'can') && $user->can('inventory.report')) {
            return true;
        }

        return false;
    }

    /**
     * Kembalikan null bila user berhak melihat seluruh cabang & gudang independen,
     * atau array branch_id yang diizinkan bila akses cabang user dibatasi.
     */
    private function accessibleBranchIds(int $merchantId, ?Authenticatable $user = null): ?array
    {
        $user ??= auth('merchant')->user();
        if (! $user) {
            return null;
        }

        if ((bool) ($user->is_all_branches ?? false)) {
            return null;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
            return null;
        }

        if (! $this->tableExists('user_branches')) {
            return [];
        }

        return DB::table('user_branches')
            ->where('merchant_id', $merchantId)
            ->where('user_id', $user->getAuthIdentifier())
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function assertCanAccessWarehouse(int $merchantId, int $warehouseId): void
    {
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        if ($accessibleBranchIds === null) {
            return;
        }

        if ($accessibleBranchIds === []) {
            abort(403, 'Anda tidak memiliki akses ke gudang ini.');
        }

        $allowed = DB::table('branch_warehouses as bw')
            ->join('branches as b', 'b.id', '=', 'bw.branch_id')
            ->where('bw.merchant_id', $merchantId)
            ->where('bw.warehouse_id', $warehouseId)
            ->where('bw.is_active', true)
            ->where('b.merchant_id', $merchantId)
            ->whereNull('b.deleted_at')
            ->whereIn('b.id', $accessibleBranchIds)
            ->exists();

        abort_unless($allowed, 403, 'Anda tidak memiliki akses ke gudang ini.');
    }

    private function sanitizeCsvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
