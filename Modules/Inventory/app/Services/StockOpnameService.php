<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\Inventory\Enums\MutationType;
use Modules\Inventory\Enums\StockOpnameCountMode;
use Modules\Inventory\Enums\StockOpnameReconciliationMode;
use Modules\Inventory\Enums\StockOpnameStatus;
use Modules\Inventory\Enums\StockOpnameType;
use Modules\Inventory\Excel\StockOpnameWorksheetExport;
use Modules\Inventory\Models\StockOpname;
use Modules\Inventory\Models\StockOpnameItem;
use Modules\Inventory\Models\StockOpnameItemBatch;
use Modules\Product\Excel\ProductImportSchema;
use Modules\Product\Excel\RawSheetRowsCollector;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockOpnameService
{
    /** @var array<string, bool> */
    private static array $tableExistsCache = [];

    /** @var array<string, bool> */
    private static array $columnExistsCache = [];

    public function __construct(
        protected StockOpname $model,
        protected DocumentNumberService $documentNumberService,
        protected StockService $stockService,
        protected StockBatchService $stockBatchService,
        protected WarehouseStockService $warehouseStockService,
    ) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $canApprove = $this->canApproveOpname();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $config = new DataTableConfig(
            allowedFields: [
                'id', 'document_number', 'session_group_code', 'warehouse_id', 'warehouse_name',
                'warehouse_code', 'is_system_outlet', 'opname_date', 'opname_type', 'count_mode',
                'reconciliation_mode', 'status', 'notes', 'items_count', 'created_at', 'posted_at',
            ],
            allowedFilters: $this->buildAllowedFilters($merchantId),
            allowedSorts: $this->buildAllowedSorts(),
            searchableColumns: [],
            defaultSort: '-opname_date',
            withCount: ['items'],
        );

        $query = $this->buildBaseQuery($merchantId, $accessibleBranchIds);
        $paginator = ServerSideTable::paginate($query, $config, $request);

        $branchFilterId = $request->input('filter.branch_id');
        $selectedBranchId = is_numeric($branchFilterId) ? (int) $branchFilterId : null;
        $this->hydrateListRows($paginator->getCollection(), $merchantId, $canViewCost, $canApprove, $selectedBranchId);

        return $paginator;
    }

    public function getSummary(Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);

        $baseQuery = $this->buildBaseQuery($merchantId, $accessibleBranchIds);
        $filtered = QueryBuilder::for($baseQuery, $request)
            ->allowedFilters(...$this->buildAllowedFilters($merchantId))
            ->getEloquentBuilder();

        $counts = (clone $filtered)
            ->reorder()
            ->select([])
            ->selectRaw("
                COUNT(*) as total_documents,
                COALESCE(SUM(CASE WHEN stock_opnames.status = 'draft' THEN 1 ELSE 0 END), 0) as draft_count,
                COALESCE(SUM(CASE WHEN stock_opnames.status = 'in_progress' THEN 1 ELSE 0 END), 0) as in_progress_count,
                COALESCE(SUM(CASE WHEN stock_opnames.status = 'in_review' THEN 1 ELSE 0 END), 0) as in_review_count,
                COALESCE(SUM(CASE WHEN stock_opnames.status = 'posted' THEN 1 ELSE 0 END), 0) as posted_count,
                COALESCE(SUM(CASE WHEN stock_opnames.status = 'cancelled' THEN 1 ELSE 0 END), 0) as cancelled_count
            ")
            ->first();

        $netVarianceValue = null;
        if ($canViewCost) {
            $filteredIds = (clone $filtered)->reorder()->select('stock_opnames.id');
            $netVal = DB::table('stock_opname_items')
                ->where('merchant_id', $merchantId)
                ->whereIn('stock_opname_id', $filteredIds)
                ->whereNotNull('variance_value')
                ->sum('variance_value');
            $netVarianceValue = round((float) $netVal, 2);
        }

        return [
            'total_documents' => (int) ($counts->total_documents ?? 0),
            'draft_count' => (int) ($counts->draft_count ?? 0),
            'in_progress_count' => (int) ($counts->in_progress_count ?? 0),
            'in_review_count' => (int) ($counts->in_review_count ?? 0),
            'posted_count' => (int) ($counts->posted_count ?? 0),
            'cancelled_count' => (int) ($counts->cancelled_count ?? 0),
            'can_view_cost' => $canViewCost,
            'net_variance_value' => $netVarianceValue,
        ];
    }

    public function getOptions(): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $base = $this->warehouseStockService->getFilterOptions();

        $assignees = [];
        if ($this->tableExists('users')) {
            $userQuery = DB::table('users')
                ->where('merchant_id', $merchantId)
                ->whereNull('deleted_at');
            if ($this->columnExists('users', 'is_active')) {
                $userQuery->where('is_active', true);
            }
            $assignees = $userQuery
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->map(fn ($u) => [
                    'id' => (int) $u->id,
                    'name' => (string) $u->name,
                    'email' => (string) ($u->email ?? ''),
                ])
                ->values()
                ->all();
        }

        return [
            'branches' => $base['branches'] ?? [],
            'warehouses' => $base['warehouses'] ?? [],
            'has_physical_warehouses' => (bool) ($base['has_physical_warehouses'] ?? true),
            'categories' => $base['categories'] ?? [],
            'assignees' => $assignees,
            'opname_types' => array_map(static fn (StockOpnameType $t) => [
                'value' => $t->value,
                'label' => $t->label(),
                'description' => $t->description(),
            ], StockOpnameType::cases()),
            'count_modes' => array_map(static fn (StockOpnameCountMode $m) => [
                'value' => $m->value,
                'label' => $m->label(),
                'description' => $m->description(),
            ], StockOpnameCountMode::cases()),
            'reconciliation_modes' => array_map(static fn (StockOpnameReconciliationMode $r) => [
                'value' => $r->value,
                'label' => $r->label(),
                'description' => $r->description(),
            ], StockOpnameReconciliationMode::cases()),
            'can_view_cost' => $canViewCost,
            'can_approve' => $this->canApproveOpname(),
        ];
    }

    public function searchProductOptions(int $warehouseId, string $search = '', int $perPage = 20): array
    {
        $merchantId = $this->requireMerchant();
        $this->assertWarehouse($warehouseId, $merchantId);

        $query = DB::table('products as p')
            ->join('product_variants as pv', 'pv.product_id', '=', 'p.id')
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereNull('pv.deleted_at');

        $trimmed = trim($search);
        if ($trimmed !== '') {
            $likeOp = $this->likeOperator();
            $pattern = '%'.$this->escapeLike($trimmed).'%';
            $hasBarcode = $this->columnExists('product_variant_units', 'barcode');

            $query->where(function ($builder) use ($likeOp, $pattern, $merchantId, $hasBarcode) {
                $builder->whereRaw("p.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("pv.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("pv.sku {$likeOp} ? ESCAPE '\\'", [$pattern]);

                if ($hasBarcode) {
                    $builder->orWhereExists(function ($bSub) use ($likeOp, $pattern, $merchantId) {
                        $bSub->selectRaw('1')
                            ->from('product_variant_units as pvu_search')
                            ->whereColumn('pvu_search.product_variant_id', 'pv.id')
                            ->where('pvu_search.merchant_id', $merchantId)
                            ->whereNull('pvu_search.deleted_at')
                            ->whereRaw("pvu_search.barcode {$likeOp} ? ESCAPE '\\'", [$pattern]);
                    });
                }
            });
        }

        $rows = $query
            ->leftJoin('warehouse_stocks as ws', function ($join) use ($merchantId, $warehouseId) {
                $join->on('ws.product_variant_id', '=', 'pv.id')
                    ->where('ws.merchant_id', '=', $merchantId)
                    ->where('ws.warehouse_id', '=', $warehouseId);
            })
            ->select([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'p.type as product_type',
                'pv.name as variant_name',
                'pv.sku',
                DB::raw('COALESCE(ws.quantity, 0) as stock_quantity'),
            ])
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->limit(min(max($perPage, 1), 50))
            ->get();

        return $rows->map(fn ($r) => [
            'product_variant_id' => (int) $r->product_variant_id,
            'product_id' => (int) $r->product_id,
            'product_name' => $r->product_name,
            'product_type' => $r->product_type,
            'variant_name' => $r->variant_name,
            'sku' => $r->sku,
            'label' => $r->product_name.($r->variant_name ? ' / '.$r->variant_name : '').' · '.$r->sku,
            'stock_quantity' => round((float) $r->stock_quantity, 4),
        ])->values()->all();
    }

    public function create(array $data): array
    {
        $merchantId = $this->requireMerchant();
        $userId = auth()->guard('merchant')->id();
        $autoStart = filter_var($data['auto_start'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $createForBranch = filter_var($data['create_for_branch_locations'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $warehouseIds = [];
        $sessionGroupCode = null;

        if ($createForBranch) {
            $branchId = (int) ($data['branch_id'] ?? 0);
            if ($branchId <= 0) {
                throw ValidationException::withMessages(['branch_id' => 'Cabang wajib dipilih untuk paket opname cabang.']);
            }
            $this->assertCanAccessBranch($merchantId, $branchId);

            $requestedWhIds = array_values(array_unique(array_map('intval', (array) ($data['warehouse_ids'] ?? []))));
            $branchWhQuery = DB::table('branch_warehouses as bw')
                ->join('warehouses as w', 'w.id', '=', 'bw.warehouse_id')
                ->where('bw.merchant_id', $merchantId)
                ->where('bw.branch_id', $branchId)
                ->where('bw.is_active', true)
                ->where('w.merchant_id', $merchantId)
                ->where('w.is_active', true)
                ->whereNull('w.deleted_at');

            if ($requestedWhIds !== []) {
                $branchWhQuery->whereIn('w.id', $requestedWhIds);
            }

            $warehouseIds = $branchWhQuery
                ->orderByDesc('bw.is_primary')
                ->orderBy('w.name')
                ->pluck('w.id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($warehouseIds === []) {
                throw ValidationException::withMessages(['warehouse_ids' => 'Tidak ada lokasi stok aktif yang ditemukan pada cabang ini.']);
            }
        } else {
            $warehouseIds = [(int) $data['warehouse_id']];
        }

        return DB::transaction(function () use ($data, $merchantId, $userId, $warehouseIds, $autoStart, &$sessionGroupCode): array {
            if (count($warehouseIds) > 1) {
                $sessionGroupCode = $this->documentNumberService->nextStockOpnameGroupCode();
            }

            $created = [];
            foreach ($warehouseIds as $whId) {
                $this->assertWarehouse($whId, $merchantId);
                $this->assertAssignee($data['assigned_to'] ?? null, $merchantId);

                $opname = $this->model->newQuery()->create([
                    'document_number' => $this->documentNumberService->nextStockOpnameNumber(),
                    'session_group_code' => $sessionGroupCode,
                    'warehouse_id' => $whId,
                    'opname_date' => $data['opname_date'],
                    'opname_type' => (string) ($data['opname_type'] ?? 'full'),
                    'count_mode' => (string) ($data['count_mode'] ?? 'guided'),
                    'reconciliation_mode' => (string) ($data['reconciliation_mode'] ?? 'delta_from_count_time'),
                    'scope_filters' => $this->sanitizeScopeFilters($data['scope_filters'] ?? null),
                    'assigned_to' => $data['assigned_to'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);

                if ($autoStart) {
                    $this->startInTransaction($opname, $merchantId);
                }

                $created[] = $this->findForCurrentMerchant((int) $opname->id);
            }

            return [
                'primary' => $created[0],
                'created_opnames' => $created,
            ];
        });
    }

    public function update(int $id, array $data): array
    {
        $merchantId = $this->requireMerchant();
        $userId = auth()->guard('merchant')->id();

        return DB::transaction(function () use ($id, $data, $merchantId, $userId): array {
            $opname = $this->lockOpname($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

            if ($opname->status !== StockOpnameStatus::Draft) {
                throw ValidationException::withMessages(['status' => 'Hanya Stock Opname berstatus draft yang dapat diubah.']);
            }

            $newWarehouseId = (int) ($data['warehouse_id'] ?? $opname->warehouse_id);
            $this->assertWarehouse($newWarehouseId, $merchantId);
            $this->assertAssignee($data['assigned_to'] ?? null, $merchantId);

            $opname->fill([
                'warehouse_id' => $newWarehouseId,
                'opname_date' => $data['opname_date'] ?? $opname->opname_date,
                'opname_type' => (string) ($data['opname_type'] ?? $opname->opname_type->value),
                'count_mode' => (string) ($data['count_mode'] ?? $opname->count_mode->value),
                'reconciliation_mode' => (string) ($data['reconciliation_mode'] ?? $opname->reconciliation_mode->value),
                'scope_filters' => array_key_exists('scope_filters', $data)
                    ? $this->sanitizeScopeFilters($data['scope_filters'])
                    : $opname->scope_filters,
                'assigned_to' => array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $opname->assigned_to,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $opname->notes,
                'updated_by' => $userId,
            ])->save();

            return $this->findForCurrentMerchant((int) $opname->id);
        });
    }

    public function delete(int $id): void
    {
        $merchantId = $this->requireMerchant();
        DB::transaction(function () use ($id, $merchantId): void {
            $opname = $this->lockOpname($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);
            if ($opname->status !== StockOpnameStatus::Draft) {
                throw ValidationException::withMessages(['status' => 'Hanya Stock Opname berstatus draft yang dapat dihapus.']);
            }
            $opname->delete();
        });
    }

    public function start(int $id): array
    {
        $merchantId = $this->requireMerchant();

        return DB::transaction(function () use ($id, $merchantId): array {
            $opname = $this->lockOpname($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

            if ($opname->status !== StockOpnameStatus::Draft) {
                throw ValidationException::withMessages(['status' => 'Sesi opname hanya dapat dimulai dari status draft.']);
            }

            $this->startInTransaction($opname, $merchantId);

            return $this->findForCurrentMerchant((int) $opname->id);
        });
    }

    public function findForCurrentMerchant(int $id): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $canApprove = $this->canApproveOpname();

        $opname = $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

        $warehouseCols = ['id', 'name'];
        if ($this->columnExists('warehouses', 'code')) {
            $warehouseCols[] = 'code';
        }
        if ($this->columnExists('warehouses', 'type')) {
            $warehouseCols[] = 'type';
        }
        if ($this->columnExists('warehouses', 'is_system_outlet')) {
            $warehouseCols[] = 'is_system_outlet';
        }

        $warehouse = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('id', $opname->warehouse_id)
            ->first($warehouseCols);

        $branches = $this->loadBranchesByWarehouseIds($merchantId, [(int) $opname->warehouse_id])
            ->get((int) $opname->warehouse_id, []);
        $primaryBranch = collect($branches)->firstWhere('is_primary', true) ?? ($branches[0] ?? null);

        $stats = DB::table('stock_opname_items')
            ->where('merchant_id', $merchantId)
            ->where('stock_opname_id', $opname->id)
            ->selectRaw("
                COUNT(*) as total_items,
                COALESCE(SUM(CASE WHEN count_status = 'counted' THEN 1 ELSE 0 END), 0) as counted_items,
                COALESCE(SUM(CASE WHEN count_status = 'pending' THEN 1 ELSE 0 END), 0) as pending_items,
                COALESCE(SUM(CASE WHEN count_status = 'needs_recount' THEN 1 ELSE 0 END), 0) as recount_items,
                COALESCE(SUM(CASE WHEN count_status = 'counted' AND COALESCE(variance_base_quantity, 0) <> 0 THEN 1 ELSE 0 END), 0) as variance_items,
                COALESCE(SUM(CASE WHEN is_batch_tracked THEN 1 ELSE 0 END), 0) as batch_tracked_items,
                COALESCE(SUM(COALESCE(variance_value, 0)), 0) as net_variance_value
            ")
            ->first();

        $isBlindInProgress = $opname->count_mode === StockOpnameCountMode::Blind
            && $opname->status === StockOpnameStatus::InProgress;

        // Sibling opnames dalam satu paket cabang
        $siblingOpnames = [];
        if ($opname->session_group_code) {
            $siblingOpnames = DB::table('stock_opnames as so')
                ->join('warehouses as w', 'w.id', '=', 'so.warehouse_id')
                ->where('so.merchant_id', $merchantId)
                ->where('so.session_group_code', $opname->session_group_code)
                ->whereNull('so.deleted_at')
                ->orderBy('so.id')
                ->get([
                    'so.id',
                    'so.document_number',
                    'so.warehouse_id',
                    'so.status',
                    'w.name as warehouse_name',
                    ...($this->columnExists('warehouses', 'is_system_outlet') ? ['w.is_system_outlet'] : []),
                ])
                ->map(fn ($s) => [
                    'id' => (int) $s->id,
                    'document_number' => $s->document_number,
                    'warehouse_id' => (int) $s->warehouse_id,
                    'warehouse_name' => $s->warehouse_name,
                    'is_system_outlet' => (bool) ($s->is_system_outlet ?? false),
                    'status' => $s->status,
                ])
                ->values()
                ->all();
        }

        $userIds = array_values(array_unique(array_filter([
            $opname->assigned_to,
            $opname->created_by,
            $opname->submitted_by,
            $opname->posted_by,
            $opname->cancelled_by,
        ])));
        $userNames = ($userIds !== [] && $this->tableExists('users'))
            ? DB::table('users')->whereIn('id', $userIds)->pluck('name', 'id')
            : collect();

        $totalItems = (int) ($stats->total_items ?? 0);
        $countedItems = (int) ($stats->counted_items ?? 0);
        $progressPercent = $totalItems > 0 ? round(($countedItems / $totalItems) * 100, 1) : 0.0;

        $canSeeSystemQty = $opname->count_mode !== StockOpnameCountMode::Blind
            || in_array($opname->status, [StockOpnameStatus::InReview, StockOpnameStatus::Posted, StockOpnameStatus::Cancelled], true);

        return [
            'id' => (int) $opname->id,
            'document_number' => $opname->document_number,
            'session_group_code' => $opname->session_group_code,
            'sibling_opnames' => $siblingOpnames,
            'branch_id' => $primaryBranch['id'] ?? null,
            'branch_name' => $primaryBranch['name'] ?? null,
            'branches' => $branches,
            'warehouse_id' => (int) $opname->warehouse_id,
            'warehouse_name' => $warehouse?->name,
            'warehouse_code' => $warehouse?->code ?? null,
            'warehouse_type' => $warehouse?->type ?? 'storage',
            'is_system_outlet' => (bool) ($warehouse?->is_system_outlet ?? false),
            'warehouse_role' => $this->resolveWarehouseRole($branches, (string) ($warehouse?->type ?? 'storage')),
            'opname_date' => $opname->opname_date?->toDateString(),
            'opname_type' => $opname->opname_type->value,
            'count_mode' => $opname->count_mode->value,
            'reconciliation_mode' => $opname->reconciliation_mode->value,
            'scope_filters' => $opname->scope_filters ?? [],
            'status' => $opname->status->value,
            'notes' => $opname->notes,
            'cancel_reason' => $opname->cancel_reason,
            'assigned_to' => $opname->assigned_to ? (int) $opname->assigned_to : null,
            'assigned_to_name' => $opname->assigned_to ? ($userNames[$opname->assigned_to] ?? null) : null,
            'created_by' => $opname->created_by ? (int) $opname->created_by : null,
            'created_by_name' => $opname->created_by ? ($userNames[$opname->created_by] ?? null) : null,
            'submitted_by' => $opname->submitted_by ? (int) $opname->submitted_by : null,
            'submitted_by_name' => $opname->submitted_by ? ($userNames[$opname->submitted_by] ?? null) : null,
            'posted_by' => $opname->posted_by ? (int) $opname->posted_by : null,
            'posted_by_name' => $opname->posted_by ? ($userNames[$opname->posted_by] ?? null) : null,
            'cancelled_by' => $opname->cancelled_by ? (int) $opname->cancelled_by : null,
            'cancelled_by_name' => $opname->cancelled_by ? ($userNames[$opname->cancelled_by] ?? null) : null,
            'started_at' => $opname->started_at?->toIso8601String(),
            'submitted_at' => $opname->submitted_at?->toIso8601String(),
            'posted_at' => $opname->posted_at?->toIso8601String(),
            'cancelled_at' => $opname->cancelled_at?->toIso8601String(),
            'created_at' => $opname->created_at?->toIso8601String(),
            'updated_at' => $opname->updated_at?->toIso8601String(),
            'can_view_cost' => $canViewCost,
            'can_approve' => $canApprove,
            'can_see_system_qty' => $canSeeSystemQty,
            'can_fast_track_post' => $canApprove
                && $opname->status === StockOpnameStatus::InProgress
                && $totalItems > 0
                && (int) ($stats->pending_items ?? 0) === 0
                && (int) ($stats->recount_items ?? 0) === 0,
            'progress' => [
                'total_items' => $totalItems,
                'counted_items' => $countedItems,
                'pending_items' => (int) ($stats->pending_items ?? 0),
                'recount_items' => (int) ($stats->recount_items ?? 0),
                'variance_items' => $isBlindInProgress ? null : (int) ($stats->variance_items ?? 0),
                'batch_tracked_items' => (int) ($stats->batch_tracked_items ?? 0),
                'percent' => $progressPercent,
                'net_variance_value' => ($canViewCost && ! $isBlindInProgress)
                    ? round((float) ($stats->net_variance_value ?? 0), 2)
                    : null,
            ],
        ];
    }

    public function getItems(int $opnameId, Request $request): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();

        $opname = $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->findOrFail($opnameId);

        $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

        $isBlindMasked = $opname->count_mode === StockOpnameCountMode::Blind
            && $opname->status === StockOpnameStatus::InProgress;

        $perPage = max(1, min((int) $request->integer('per_page', 25), 100));
        $page = max(1, (int) $request->integer('page', 1));

        $query = DB::table('stock_opname_items as item')
            ->join('product_variants as pv', 'pv.id', '=', 'item.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('units as u', 'u.id', '=', 'item.unit_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'item.counted_by')
            ->where('item.merchant_id', $merchantId)
            ->where('item.stock_opname_id', $opname->id);

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $likeOp = $this->likeOperator();
            $pattern = '%'.$this->escapeLike($search).'%';
            $hasBarcode = $this->columnExists('product_variant_units', 'barcode');
            $query->where(function ($sub) use ($likeOp, $pattern, $merchantId, $hasBarcode) {
                $sub->whereRaw("p.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("pv.name {$likeOp} ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("pv.sku {$likeOp} ? ESCAPE '\\'", [$pattern]);
                if ($hasBarcode) {
                    $sub->orWhereExists(function ($bSub) use ($likeOp, $pattern, $merchantId) {
                        $bSub->selectRaw('1')
                            ->from('product_variant_units as pvu_s')
                            ->whereColumn('pvu_s.product_variant_id', 'pv.id')
                            ->where('pvu_s.merchant_id', $merchantId)
                            ->whereNull('pvu_s.deleted_at')
                            ->whereRaw("pvu_s.barcode {$likeOp} ? ESCAPE '\\'", [$pattern]);
                    });
                }
            });
        }

        $countStatus = (string) $request->input('count_status', 'all');
        if (in_array($countStatus, ['pending', 'counted', 'needs_recount'], true)) {
            $query->where('item.count_status', $countStatus);
        }

        // Pada Blind Count saat in_progress, jangan izinkan filter variansi membocorkan item berselisih
        $varianceFilter = (string) $request->input('variance_filter', 'all');
        if (! $isBlindMasked && in_array($varianceFilter, ['with_variance', 'shortage', 'surplus', 'matched'], true)) {
            match ($varianceFilter) {
                'with_variance' => $query->where('item.count_status', 'counted')->where('item.variance_base_quantity', '<>', 0),
                'shortage' => $query->where('item.count_status', 'counted')->where('item.variance_base_quantity', '<', 0),
                'surplus' => $query->where('item.count_status', 'counted')->where('item.variance_base_quantity', '>', 0),
                'matched' => $query->where('item.count_status', 'counted')->where('item.variance_base_quantity', '=', 0),
            };
        }

        $expiryFilter = (string) $request->input('expiry_filter', 'all');
        if ($expiryFilter === 'batch_only') {
            $query->where('item.is_batch_tracked', true);
        } elseif ($expiryFilter === 'has_expired') {
            $opnameDateStr = $opname->opname_date?->toDateString() ?? now()->toDateString();
            $query->where('item.is_batch_tracked', true)
                ->whereExists(function ($b) use ($merchantId, $opnameDateStr) {
                    $b->selectRaw('1')
                        ->from('stock_opname_item_batches as oib')
                        ->whereColumn('oib.stock_opname_item_id', 'item.id')
                        ->where('oib.merchant_id', $merchantId)
                        ->whereDate('oib.expiry_date', '<', $opnameDateStr);
                });
        }

        $categoryId = $request->input('category_id');
        if (is_numeric($categoryId) && $this->tableExists('product_categories')) {
            $catId = (int) $categoryId;
            $query->whereExists(function ($sub) use ($catId) {
                $sub->selectRaw('1')
                    ->from('product_categories as pc')
                    ->whereColumn('pc.product_id', 'p.id')
                    ->where('pc.category_id', $catId);
            });
        }

        $total = (clone $query)->count();

        $rows = $query
            ->select([
                'item.id',
                'item.stock_opname_id',
                'item.product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'p.type as product_type',
                'pv.name as variant_name',
                'pv.sku',
                'item.unit_id',
                'u.name as unit_name',
                'u.code as unit_code',
                'item.conversion_rate',
                'item.is_batch_tracked',
                'item.system_quantity',
                'item.system_avg_cost',
                'item.counted_unit_quantity',
                'item.counted_base_quantity',
                'item.variance_base_quantity',
                'item.posted_delta_quantity',
                'item.variance_value',
                'item.has_batch_drift',
                'item.unbatched_system_quantity',
                'item.count_status',
                'item.counted_at',
                'item.counted_by',
                'cu.name as counted_by_name',
                'item.recount_note',
                'item.notes',
            ])
            ->orderByRaw("CASE WHEN item.count_status = 'needs_recount' THEN 0 WHEN item.count_status = 'pending' THEN 1 ELSE 2 END ASC")
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->forPage($page, $perPage)
            ->get();

        $hydrated = $this->hydrateOpnameItems($rows, $opname, $merchantId, $canViewCost, $isBlindMasked);

        return [
            'data' => $hydrated,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    public function lookupBarcode(int $opnameId, string $code, bool $autoAdd = true): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $trimmed = trim($code);

        if ($trimmed === '') {
            throw ValidationException::withMessages(['code' => 'Kode barcode atau SKU wajib diisi.']);
        }

        $opname = $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->findOrFail($opnameId);

        $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

        $variantId = $this->findVariantIdByCode($merchantId, $trimmed);
        if ($variantId === null) {
            throw ValidationException::withMessages(['code' => "Produk dengan barcode atau SKU \"{$trimmed}\" tidak ditemukan."]);
        }

        $itemRow = DB::table('stock_opname_items')
            ->where('merchant_id', $merchantId)
            ->where('stock_opname_id', $opname->id)
            ->where('product_variant_id', $variantId)
            ->first();

        $added = false;
        if (! $itemRow) {
            if (! $autoAdd || $opname->status !== StockOpnameStatus::InProgress) {
                throw ValidationException::withMessages([
                    'code' => 'Produk tidak termasuk dalam sesi opname ini atau sesi belum dimulai.',
                ]);
            }

            $this->addItems((int) $opname->id, [$variantId]);
            $added = true;
        }

        $req = new Request(['search' => '']);
        $single = $this->fetchSingleHydratedItem($opname, $variantId, $merchantId, $canViewCost);

        return [
            'added' => $added,
            'item' => $single,
        ];
    }

    public function addItems(int $opnameId, array $variantIds): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $variantIds), static fn ($v) => $v > 0)));

        if ($cleanIds === []) {
            throw ValidationException::withMessages(['product_variant_ids' => 'Pilih minimal satu varian produk.']);
        }

        return DB::transaction(function () use ($opnameId, $merchantId, $canViewCost, $cleanIds): array {
            $opname = $this->lockOpname($opnameId, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

            if ($opname->status !== StockOpnameStatus::InProgress) {
                throw ValidationException::withMessages(['status' => 'Penambahan produk hanya dapat dilakukan saat opname sedang dihitung.']);
            }

            $existingIds = DB::table('stock_opname_items')
                ->where('merchant_id', $merchantId)
                ->where('stock_opname_id', $opname->id)
                ->whereIn('product_variant_id', $cleanIds)
                ->pluck('product_variant_id')
                ->map(fn ($v) => (int) $v)
                ->all();

            $newIds = array_values(array_diff($cleanIds, $existingIds));
            $addedItems = [];

            if ($newIds !== []) {
                $validIds = DB::table('product_variants as pv')
                    ->join('products as p', 'p.id', '=', 'pv.product_id')
                    ->where('pv.merchant_id', $merchantId)
                    ->where('p.merchant_id', $merchantId)
                    ->whereIn('pv.id', $newIds)
                    ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
                    ->where('p.track_stock', true)
                    ->whereNull('pv.deleted_at')
                    ->whereNull('p.deleted_at')
                    ->pluck('pv.id')
                    ->map(fn ($v) => (int) $v)
                    ->all();

                if ($validIds === []) {
                    throw ValidationException::withMessages(['product_variant_ids' => 'Varian produk yang dipilih tidak valid atau tidak melacak stok.']);
                }

                $this->insertSnapshotItemsForVariants($opname, $merchantId, $validIds);
                foreach ($validIds as $vId) {
                    $addedItems[] = $this->fetchSingleHydratedItem($opname, $vId, $merchantId, $canViewCost);
                }
            }

            return [
                'added_count' => count($addedItems),
                'items' => $addedItems,
            ];
        });
    }

    public function saveCounts(int $opnameId, array $items): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $userId = auth()->guard('merchant')->id();

        return DB::transaction(function () use ($opnameId, $items, $merchantId, $canViewCost, $userId): array {
            $opname = $this->lockOpname($opnameId, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

            if ($opname->status !== StockOpnameStatus::InProgress) {
                throw ValidationException::withMessages(['status' => 'Input hasil hitung hanya diizinkan saat status Sedang Dihitung.']);
            }

            $itemIds = array_values(array_unique(array_map(static fn ($row) => (int) $row['id'], $items)));
            $dbItems = StockOpnameItem::query()
                ->where('merchant_id', $merchantId)
                ->where('stock_opname_id', $opname->id)
                ->whereIn('id', $itemIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($dbItems->count() !== count($itemIds)) {
                throw ValidationException::withMessages(['items' => 'Sebagian item opname tidak ditemukan pada dokumen ini.']);
            }

            $variantIds = $dbItems->pluck('product_variant_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
            $unitsByVariant = $this->loadUnitsByVariantIds($merchantId, $variantIds, true);
            $liveStocks = DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $opname->warehouse_id)
                ->whereIn('product_variant_id', $variantIds)
                ->get(['product_variant_id', 'quantity', 'avg_cost'])
                ->keyBy('product_variant_id');

            $now = now();
            $hasBatchTables = $this->hasBatchTables();

            foreach ($items as $idx => $payload) {
                /** @var StockOpnameItem $dbItem */
                $dbItem = $dbItems->get((int) $payload['id']);
                $variantId = (int) $dbItem->product_variant_id;
                $variantUnits = collect($unitsByVariant->get($variantId, []));

                $unitId = (int) ($payload['unit_id'] ?? $dbItem->unit_id);
                $selectedUnit = $variantUnits->firstWhere('unit_id', $unitId);
                if (! $selectedUnit) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.unit_id" => 'Satuan tidak valid untuk varian produk ini.',
                    ]);
                }
                $conversionRate = (float) $selectedUnit['conversion_value'];

                // Pada mode delta_from_count_time, segarkan snapshot saat item pertama kali dihitung atau direcount
                $shouldRefreshSnapshot = $opname->reconciliation_mode === StockOpnameReconciliationMode::DeltaFromCountTime
                    && ($dbItem->counted_at === null
                        || $dbItem->count_status->value === 'needs_recount'
                        || ! empty($payload['refresh_snapshot']));

                $systemQty = (float) $dbItem->system_quantity;
                $systemAvgCost = (float) $dbItem->system_avg_cost;
                if ($shouldRefreshSnapshot) {
                    $live = $liveStocks->get($variantId);
                    $systemQty = round((float) ($live->quantity ?? 0), 4);
                    $systemAvgCost = round((float) ($live->avg_cost ?? 0), 4);
                }

                $countedBaseQty = null;
                $countedUnitQty = null;

                if ($dbItem->is_batch_tracked && array_key_exists('batches', $payload)) {
                    $batchesInput = (array) ($payload['batches'] ?? []);
                    if ($batchesInput === []) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.batches" => 'Item pelacak kedaluwarsa wajib memiliki minimal satu baris batch.',
                        ]);
                    }

                    $seenDates = [];
                    $totalBatchCounted = 0.0;

                    $liveBatchesMap = $hasBatchTables
                        ? DB::table('stock_batches')
                            ->where('merchant_id', $merchantId)
                            ->where('warehouse_id', $opname->warehouse_id)
                            ->where('product_variant_id', $variantId)
                            ->get(['id', 'expiry_date', 'qty_remaining'])
                            ->keyBy(fn ($b) => Carbon::parse((string) $b->expiry_date)->toDateString())
                        : collect();

                    $existingRows = StockOpnameItemBatch::query()
                        ->where('merchant_id', $merchantId)
                        ->where('stock_opname_item_id', $dbItem->id)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    $keptIds = [];
                    $totalBatchSystem = 0.0;

                    foreach ($batchesInput as $bIdx => $bData) {
                        $expiryDate = Carbon::parse((string) $bData['expiry_date'])->toDateString();
                        if (isset($seenDates[$expiryDate])) {
                            throw ValidationException::withMessages([
                                "items.{$idx}.batches.{$bIdx}.expiry_date" => "Tanggal kedaluwarsa {$expiryDate} duplikat pada item yang sama.",
                            ]);
                        }
                        $seenDates[$expiryDate] = true;

                        $bCounted = round(max(0.0, (float) $bData['counted_quantity']), 4);
                        $bNumber = isset($bData['batch_number']) && trim((string) $bData['batch_number']) !== ''
                            ? trim((string) $bData['batch_number'])
                            : null;
                        $expiredAction = in_array($bData['expired_action'] ?? 'keep_expired', ['keep_expired', 'write_off_on_post'], true)
                            ? (string) ($bData['expired_action'] ?? 'keep_expired')
                            : 'keep_expired';

                        $rowId = ! empty($bData['id']) ? (int) $bData['id'] : null;
                        $existingBatchRow = $rowId ? $existingRows->get($rowId) : null;

                        if (! $existingBatchRow) {
                            $existingBatchRow = $existingRows->first(fn (StockOpnameItemBatch $r) => $r->expiry_date?->toDateString() === $expiryDate);
                        }

                        if ($existingBatchRow) {
                            $bSysQty = (float) $existingBatchRow->system_quantity;
                            if ($shouldRefreshSnapshot && ! $existingBatchRow->is_new_batch) {
                                $liveBatch = $liveBatchesMap->get($expiryDate);
                                $bSysQty = round((float) ($liveBatch->qty_remaining ?? 0), 4);
                            }
                            $existingBatchRow->forceFill([
                                'batch_number' => $bNumber ?? $existingBatchRow->batch_number,
                                'expiry_date' => $expiryDate,
                                'system_quantity' => $bSysQty,
                                'counted_quantity' => $bCounted,
                                'variance_quantity' => round($bCounted - $bSysQty, 4),
                                'expired_action' => $expiredAction,
                                'notes' => $bData['notes'] ?? $existingBatchRow->notes,
                            ])->save();
                            $keptIds[] = (int) $existingBatchRow->id;
                            $totalBatchSystem = round($totalBatchSystem + $bSysQty, 4);
                        } else {
                            $liveMatch = $liveBatchesMap->get($expiryDate);
                            $bSysQty = $liveMatch ? round((float) $liveMatch->qty_remaining, 4) : 0.0;
                            $newRow = StockOpnameItemBatch::query()->create([
                                'stock_opname_item_id' => $dbItem->id,
                                'stock_batch_id' => $liveMatch ? (int) $liveMatch->id : null,
                                'batch_number' => $bNumber,
                                'expiry_date' => $expiryDate,
                                'system_quantity' => $bSysQty,
                                'counted_quantity' => $bCounted,
                                'variance_quantity' => round($bCounted - $bSysQty, 4),
                                'is_new_batch' => $liveMatch === null,
                                'expired_action' => $expiredAction,
                                'notes' => $bData['notes'] ?? null,
                            ]);
                            $keptIds[] = (int) $newRow->id;
                            $totalBatchSystem = round($totalBatchSystem + $bSysQty, 4);
                        }

                        $totalBatchCounted = round($totalBatchCounted + $bCounted, 4);
                    }

                    // Hapus hanya baris temuan baru (is_new_batch = true) yang dibuang user sebelum posting; batch snapshot sistem dipertahankan
                    StockOpnameItemBatch::query()
                        ->where('merchant_id', $merchantId)
                        ->where('stock_opname_item_id', $dbItem->id)
                        ->where('is_new_batch', true)
                        ->whereNotIn('id', $keptIds)
                        ->delete();

                    $countedBaseQty = $totalBatchCounted;
                    $countedUnitQty = $conversionRate > 0 ? round($countedBaseQty / $conversionRate, 4) : $countedBaseQty;
                    $unbatched = round($systemQty - $totalBatchSystem, 4);
                    $dbItem->has_batch_drift = abs($unbatched) > 0.0001;
                    $dbItem->unbatched_system_quantity = $unbatched;
                } else {
                    if ($dbItem->is_batch_tracked && ! array_key_exists('batches', $payload)) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.batches" => 'Produk ber-batch wajib dihitung per tanggal kedaluwarsa.',
                        ]);
                    }

                    if (! isset($payload['counted_unit_quantity']) || ! is_numeric($payload['counted_unit_quantity'])) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.counted_unit_quantity" => 'Jumlah hitung fisik wajib diisi.',
                        ]);
                    }

                    $countedUnitQty = round(max(0.0, (float) $payload['counted_unit_quantity']), 4);
                    $countedBaseQty = round($countedUnitQty * $conversionRate, 4);
                }

                $varianceBase = round($countedBaseQty - $systemQty, 4);

                $dbItem->forceFill([
                    'unit_id' => $unitId,
                    'conversion_rate' => $conversionRate,
                    'system_quantity' => $systemQty,
                    'system_avg_cost' => $systemAvgCost,
                    'counted_unit_quantity' => $countedUnitQty,
                    'counted_base_quantity' => $countedBaseQty,
                    'variance_base_quantity' => $varianceBase,
                    'variance_value' => round($varianceBase * $systemAvgCost, 4),
                    'count_status' => 'counted',
                    'counted_at' => $now,
                    'counted_by' => $userId,
                    'recount_note' => null,
                    'notes' => $payload['notes'] ?? $dbItem->notes,
                ])->save();
            }

            $opname->updated_by = $userId;
            $opname->save();

            $updatedRows = DB::table('stock_opname_items as item')
                ->join('product_variants as pv', 'pv.id', '=', 'item.product_variant_id')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->join('units as u', 'u.id', '=', 'item.unit_id')
                ->leftJoin('users as cu', 'cu.id', '=', 'item.counted_by')
                ->where('item.merchant_id', $merchantId)
                ->where('item.stock_opname_id', $opname->id)
                ->whereIn('item.id', $itemIds)
                ->select([
                    'item.id', 'item.stock_opname_id', 'item.product_variant_id',
                    'p.id as product_id', 'p.name as product_name', 'p.type as product_type',
                    'pv.name as variant_name', 'pv.sku',
                    'item.unit_id', 'u.name as unit_name', 'u.code as unit_code',
                    'item.conversion_rate', 'item.is_batch_tracked',
                    'item.system_quantity', 'item.system_avg_cost',
                    'item.counted_unit_quantity', 'item.counted_base_quantity',
                    'item.variance_base_quantity', 'item.posted_delta_quantity', 'item.variance_value',
                    'item.has_batch_drift', 'item.unbatched_system_quantity',
                    'item.count_status', 'item.counted_at', 'item.counted_by', 'cu.name as counted_by_name',
                    'item.recount_note', 'item.notes',
                ])
                ->get();

            $isBlindMasked = $opname->count_mode === StockOpnameCountMode::Blind;

            return [
                'saved_count' => count($itemIds),
                'items' => $this->hydrateOpnameItems($updatedRows, $opname, $merchantId, $canViewCost, $isBlindMasked),
                'opname' => $this->findForCurrentMerchant((int) $opname->id),
            ];
        });
    }

    public function submit(int $id, bool $treatUncountedAsZero = false, bool $skipUncounted = false): array
    {
        $merchantId = $this->requireMerchant();
        $userId = auth()->guard('merchant')->id();

        return DB::transaction(function () use ($id, $merchantId, $userId, $treatUncountedAsZero, $skipUncounted): array {
            $opname = $this->lockOpname($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

            if ($opname->status !== StockOpnameStatus::InProgress) {
                throw ValidationException::withMessages(['status' => 'Hanya sesi berstatus Sedang Dihitung yang dapat disubmit untuk review.']);
            }

            $totalCount = DB::table('stock_opname_items')
                ->where('merchant_id', $merchantId)
                ->where('stock_opname_id', $opname->id)
                ->count();

            if ($totalCount === 0) {
                throw ValidationException::withMessages(['items' => 'Sesi opname harus memiliki minimal satu item sebelum disubmit.']);
            }

            $uncountedQuery = StockOpnameItem::query()
                ->where('merchant_id', $merchantId)
                ->where('stock_opname_id', $opname->id)
                ->whereIn('count_status', ['pending', 'needs_recount']);

            $uncountedCount = (clone $uncountedQuery)->count();

            if ($uncountedCount > 0) {
                if (! $treatUncountedAsZero && ! $skipUncounted) {
                    throw ValidationException::withMessages([
                        'items' => "Masih terdapat {$uncountedCount} item yang belum dihitung atau perlu hitung ulang.",
                    ]);
                }

                if ($treatUncountedAsZero) {
                    $pendingItems = (clone $uncountedQuery)->lockForUpdate()->get();
                    $now = now();
                    foreach ($pendingItems as $pi) {
                        if ($pi->is_batch_tracked) {
                            StockOpnameItemBatch::query()
                                ->where('merchant_id', $merchantId)
                                ->where('stock_opname_item_id', $pi->id)
                                ->whereNull('counted_quantity')
                                ->get()
                                ->each(function (StockOpnameItemBatch $b): void {
                                    $b->forceFill([
                                        'counted_quantity' => 0,
                                        'variance_quantity' => round(0 - (float) $b->system_quantity, 4),
                                    ])->save();
                                });
                        }
                        $variance = round(0 - (float) $pi->system_quantity, 4);
                        $pi->forceFill([
                            'counted_unit_quantity' => 0,
                            'counted_base_quantity' => 0,
                            'variance_base_quantity' => $variance,
                            'variance_value' => round($variance * (float) $pi->system_avg_cost, 4),
                            'count_status' => 'counted',
                            'counted_at' => $now,
                            'counted_by' => $userId,
                            'recount_note' => null,
                        ])->save();
                    }
                } elseif ($skipUncounted) {
                    (clone $uncountedQuery)->delete();
                    $remaining = DB::table('stock_opname_items')
                        ->where('merchant_id', $merchantId)
                        ->where('stock_opname_id', $opname->id)
                        ->count();
                    if ($remaining === 0) {
                        throw ValidationException::withMessages([
                            'items' => 'Minimal satu item harus dihitung sebelum disubmit.',
                        ]);
                    }
                }
            }

            $opname->forceFill([
                'status' => StockOpnameStatus::InReview->value,
                'submitted_at' => now(),
                'submitted_by' => $userId,
                'updated_by' => $userId,
            ])->save();

            return $this->findForCurrentMerchant((int) $opname->id);
        });
    }

    public function requestRecount(int $id, array $itemIds, string $note): array
    {
        $merchantId = $this->requireMerchant();
        $userId = auth()->guard('merchant')->id();
        $cleanIds = array_values(array_unique(array_map('intval', $itemIds)));

        return DB::transaction(function () use ($id, $cleanIds, $note, $merchantId, $userId): array {
            $opname = $this->lockOpname($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

            if ($opname->status !== StockOpnameStatus::InReview) {
                throw ValidationException::withMessages(['status' => 'Permintaan hitung ulang hanya dapat dilakukan saat status Menunggu Review.']);
            }

            $updated = StockOpnameItem::query()
                ->where('merchant_id', $merchantId)
                ->where('stock_opname_id', $opname->id)
                ->whereIn('id', $cleanIds)
                ->update([
                    'count_status' => 'needs_recount',
                    'recount_note' => trim($note),
                    'updated_at' => now(),
                ]);

            if ($updated === 0) {
                throw ValidationException::withMessages(['item_ids' => 'Pilih minimal satu item valid untuk dihitung ulang.']);
            }

            $opname->forceFill([
                'status' => StockOpnameStatus::InProgress->value,
                'updated_by' => $userId,
            ])->save();

            return $this->findForCurrentMerchant((int) $opname->id);
        });
    }

    public function getVarianceReview(int $id): array
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();

        $opname = $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

        if ($opname->status === StockOpnameStatus::Draft) {
            throw ValidationException::withMessages(['status' => 'Sesi opname masih berstatus draft.']);
        }

        $items = DB::table('stock_opname_items as item')
            ->join('product_variants as pv', 'pv.id', '=', 'item.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('units as u', 'u.id', '=', 'item.unit_id')
            ->where('item.merchant_id', $merchantId)
            ->where('item.stock_opname_id', $opname->id)
            ->orderByRaw('ABS(COALESCE(item.variance_base_quantity, 0)) DESC')
            ->orderBy('p.name')
            ->get([
                'item.id', 'item.product_variant_id', 'p.name as product_name', 'pv.name as variant_name', 'pv.sku',
                'u.code as unit_code', 'u.name as unit_name',
                'item.is_batch_tracked', 'item.system_quantity', 'item.system_avg_cost',
                'item.counted_base_quantity', 'item.variance_base_quantity', 'item.posted_delta_quantity',
                'item.variance_value', 'item.has_batch_drift', 'item.count_status', 'item.counted_at',
            ]);

        $variantIds = $items->pluck('product_variant_id')->map(fn ($v) => (int) $v)->unique()->values()->all();

        $liveStocks = $variantIds !== []
            ? DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $opname->warehouse_id)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('quantity', 'product_variant_id')
            : collect();

        // Deteksi mutasi live yang terjadi setelah barang dihitung (khusus saat belum posted)
        $movementsDuringCount = [];
        if ($variantIds !== [] && $this->tableExists('stock_mutations') && $opname->status !== StockOpnameStatus::Posted) {
            $sinceFallback = $opname->started_at ?? $opname->created_at;
            $countedAtMap = $items->pluck('counted_at', 'product_variant_id');
            $minSince = $countedAtMap->filter()->min() ?? $sinceFallback;

            if ($minSince) {
                $recentMuts = DB::table('stock_mutations')
                    ->where('merchant_id', $merchantId)
                    ->where('warehouse_id', $opname->warehouse_id)
                    ->whereIn('product_variant_id', $variantIds)
                    ->where('mutated_at', '>', Carbon::parse((string) $minSince))
                    ->get(['product_variant_id', 'mutation_type', 'quantity', 'mutated_at']);

                foreach ($recentMuts as $mut) {
                    $vId = (int) $mut->product_variant_id;
                    $itemCutOff = $countedAtMap->get($vId) ?? $sinceFallback;
                    if ($itemCutOff && Carbon::parse((string) $mut->mutated_at)->gt(Carbon::parse((string) $itemCutOff))) {
                        $movementsDuringCount[$vId] = round(($movementsDuringCount[$vId] ?? 0.0) + (float) $mut->quantity, 4);
                    }
                }
            }
        }

        // Batch kedaluwarsa yang dijadwalkan auto write-off saat posting
        $scheduledWriteoffs = DB::table('stock_opname_item_batches as oib')
            ->join('stock_opname_items as oi', 'oi.id', '=', 'oib.stock_opname_item_id')
            ->join('product_variants as pv', 'pv.id', '=', 'oi.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('oib.merchant_id', $merchantId)
            ->where('oi.stock_opname_id', $opname->id)
            ->where('oib.expired_action', 'write_off_on_post')
            ->where('oib.counted_quantity', '>', 0)
            ->orderBy('oib.expiry_date')
            ->get([
                'oib.id',
                'oi.product_variant_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'oib.batch_number',
                'oib.expiry_date',
                'oib.counted_quantity',
                'oib.writeoff_id',
            ])
            ->map(fn ($w) => [
                'id' => (int) $w->id,
                'product_variant_id' => (int) $w->product_variant_id,
                'product_name' => $w->product_name,
                'variant_name' => $w->variant_name,
                'sku' => $w->sku,
                'batch_number' => $w->batch_number,
                'expiry_date' => Carbon::parse((string) $w->expiry_date)->toDateString(),
                'quantity' => round((float) $w->counted_quantity, 4),
                'writeoff_id' => $w->writeoff_id ? (int) $w->writeoff_id : null,
            ])
            ->values()
            ->all();

        $matched = 0;
        $surplus = 0;
        $shortage = 0;
        $totalSurplusQty = 0.0;
        $totalShortageQty = 0.0;
        $totalSurplusValue = 0.0;
        $totalShortageValue = 0.0;
        $movementWarnings = [];
        $varianceRows = [];

        foreach ($items as $item) {
            $sysQty = round((float) $item->system_quantity, 4);
            $countedQty = $item->counted_base_quantity !== null ? round((float) $item->counted_base_quantity, 4) : null;
            $varQty = $item->variance_base_quantity !== null ? round((float) $item->variance_base_quantity, 4) : 0.0;
            $avgCost = (float) $item->system_avg_cost;
            $varVal = $item->variance_value !== null ? round((float) $item->variance_value, 2) : round($varQty * $avgCost, 2);
            $liveQty = round((float) ($liveStocks->get($item->product_variant_id) ?? 0), 4);
            $netMove = round((float) ($movementsDuringCount[(int) $item->product_variant_id] ?? 0), 4);

            if ($countedQty !== null) {
                if ($varQty == 0.0) {
                    $matched++;
                } elseif ($varQty > 0) {
                    $surplus++;
                    $totalSurplusQty = round($totalSurplusQty + $varQty, 4);
                    $totalSurplusValue = round($totalSurplusValue + $varVal, 2);
                } else {
                    $shortage++;
                    $totalShortageQty = round($totalShortageQty + abs($varQty), 4);
                    $totalShortageValue = round($totalShortageValue + abs($varVal), 2);
                }
            }

            if ($netMove != 0.0) {
                $movementWarnings[] = [
                    'product_variant_id' => (int) $item->product_variant_id,
                    'product_name' => $item->product_name,
                    'variant_name' => $item->variant_name,
                    'sku' => $item->sku,
                    'system_at_count' => $sysQty,
                    'current_live_qty' => $liveQty,
                    'net_movement_during_count' => $netMove,
                    'projected_after_post' => $opname->reconciliation_mode === StockOpnameReconciliationMode::DeltaFromCountTime
                        ? round($liveQty + $varQty, 4)
                        : ($countedQty ?? $liveQty),
                ];
            }

            if ($varQty != 0.0 || $item->has_batch_drift || $netMove != 0.0) {
                $varianceRows[] = [
                    'id' => (int) $item->id,
                    'product_variant_id' => (int) $item->product_variant_id,
                    'product_name' => $item->product_name,
                    'variant_name' => $item->variant_name,
                    'sku' => $item->sku,
                    'unit_code' => $item->unit_code ?: $item->unit_name,
                    'is_batch_tracked' => (bool) $item->is_batch_tracked,
                    'has_batch_drift' => (bool) $item->has_batch_drift,
                    'system_quantity' => $sysQty,
                    'counted_base_quantity' => $countedQty,
                    'variance_base_quantity' => $varQty,
                    'posted_delta_quantity' => $item->posted_delta_quantity !== null ? round((float) $item->posted_delta_quantity, 4) : null,
                    'variance_value' => $canViewCost ? $varVal : null,
                    'net_movement_during_count' => $netMove,
                ];
            }
        }

        return [
            'can_view_cost' => $canViewCost,
            'summary' => [
                'total_items' => $items->count(),
                'matched_items' => $matched,
                'surplus_items' => $surplus,
                'shortage_items' => $shortage,
                'total_surplus_qty' => $totalSurplusQty,
                'total_shortage_qty' => $totalShortageQty,
                'total_surplus_value' => $canViewCost ? $totalSurplusValue : null,
                'total_shortage_value' => $canViewCost ? $totalShortageValue : null,
                'net_variance_value' => $canViewCost ? round($totalSurplusValue - $totalShortageValue, 2) : null,
            ],
            'variance_items' => $varianceRows,
            'movements_during_count_items' => $movementWarnings,
            'scheduled_writeoffs' => $scheduledWriteoffs,
        ];
    }

    public function post(int $id, bool $allowFastTrack = false): array
    {
        $merchantId = $this->requireMerchant();
        $userId = auth()->guard('merchant')->id();
        $hasBatchTables = $this->hasBatchTables();

        return DB::transaction(function () use ($id, $merchantId, $userId, $allowFastTrack, $hasBatchTables): array {
            $opname = $this->lockOpname($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

            $allowedToPost = $opname->status === StockOpnameStatus::InReview
                || ($allowFastTrack && $opname->status === StockOpnameStatus::InProgress);

            if (! $allowedToPost) {
                throw ValidationException::withMessages([
                    'status' => 'Dokumen Stock Opname harus berstatus Menunggu Review sebelum diposting (atau gunakan Fast-Track dari Sedang Dihitung).',
                ]);
            }

            // Urutkan item secara deterministik (DEC-07) untuk mencegah deadlock pada row lock warehouse_stocks
            $items = StockOpnameItem::query()
                ->where('merchant_id', $merchantId)
                ->where('stock_opname_id', $opname->id)
                ->orderBy('product_variant_id', 'asc')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Sesi opname tidak memiliki item untuk diposting.']);
            }

            $uncounted = $items->filter(fn (StockOpnameItem $i) => $i->count_status->value !== 'counted' || $i->counted_base_quantity === null);
            if ($uncounted->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'items' => "Masih ada {$uncounted->count()} item yang belum selesai dihitung.",
                ]);
            }

            $mutatedAt = $this->resolveEffectiveMutatedAt($opname->opname_date?->toDateString() ?? now()->toDateString());
            $isAbsoluteMode = $opname->reconciliation_mode === StockOpnameReconciliationMode::AbsoluteToCurrent;
            $writeoffTargets = [];

            foreach ($items as $item) {
                $countedBase = round((float) $item->counted_base_quantity, 4);
                $systemAtCount = round((float) $item->system_quantity, 4);

                // Pastikan row warehouse_stocks dikunci terlebih dahulu sebelum menyentuh stock_batches (DEC-07)
                DB::table('warehouse_stocks')->insertOrIgnore([
                    'merchant_id' => $merchantId,
                    'warehouse_id' => $opname->warehouse_id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => 0,
                    'avg_cost' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $stockRow = DB::table('warehouse_stocks')
                    ->where('merchant_id', $merchantId)
                    ->where('warehouse_id', $opname->warehouse_id)
                    ->where('product_variant_id', $item->product_variant_id)
                    ->lockForUpdate()
                    ->first();

                $currentLiveQty = round((float) ($stockRow->quantity ?? 0), 4);
                $currentAvgCost = round((float) ($stockRow->avg_cost ?? 0), 4);

                $delta = $isAbsoluteMode
                    ? round($countedBase - $currentLiveQty, 4)
                    : round($countedBase - $systemAtCount, 4);

                $mutationId = null;
                $effectiveUnitCost = $currentAvgCost > 0
                    ? $currentAvgCost
                    : $this->resolveMasterBaseCost($merchantId, (int) $item->product_variant_id);
                $varianceValue = 0.0;

                if ($delta != 0.0) {
                    $mutation = $this->stockService->recordMutation(
                        warehouseId: (int) $opname->warehouse_id,
                        productVariantId: (int) $item->product_variant_id,
                        baseQuantity: $delta,
                        mutationType: MutationType::StockOpname->value,
                        incomingUnitCost: $delta > 0 && $effectiveUnitCost > 0 ? $effectiveUnitCost : null,
                        referenceType: 'stock_opname',
                        referenceId: (int) $opname->id,
                        referenceNumber: $opname->document_number,
                        notes: $item->notes ?: $opname->notes,
                        mutatedAt: $mutatedAt,
                        skipAutoFefo: (bool) $item->is_batch_tracked,
                    );
                    $mutationId = (int) $mutation->id;
                    $effectiveUnitCost = (float) $mutation->unit_cost;
                    $varianceValue = round($delta * $effectiveUnitCost, 4);
                }

                $item->forceFill([
                    'posted_delta_quantity' => $delta,
                    'variance_value' => $varianceValue,
                ])->save();

                if ($item->is_batch_tracked && $hasBatchTables) {
                    $itemBatches = StockOpnameItemBatch::query()
                        ->where('merchant_id', $merchantId)
                        ->where('stock_opname_item_id', $item->id)
                        ->orderBy('expiry_date')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    $liveBatchesByDate = DB::table('stock_batches')
                        ->where('merchant_id', $merchantId)
                        ->where('warehouse_id', $opname->warehouse_id)
                        ->where('product_variant_id', $item->product_variant_id)
                        ->get(['id', 'expiry_date', 'qty_remaining'])
                        ->keyBy(fn ($b) => Carbon::parse((string) $b->expiry_date)->toDateString());

                    $batchDeltas = [];
                    foreach ($itemBatches as $ib) {
                        $expStr = $ib->expiry_date?->toDateString() ?? '';
                        $countedBatchQty = round((float) ($ib->counted_quantity ?? 0), 4);
                        $liveBatchRow = $liveBatchesByDate->get($expStr);
                        $baseBatchSystem = $isAbsoluteMode
                            ? round((float) ($liveBatchRow->qty_remaining ?? 0), 4)
                            : round((float) $ib->system_quantity, 4);

                        $batchDelta = round($countedBatchQty - $baseBatchSystem, 4);
                        if ($batchDelta != 0.0) {
                            $batchDeltas[] = [
                                'stock_batch_id' => $ib->stock_batch_id ?: ($liveBatchRow ? (int) $liveBatchRow->id : null),
                                'batch_number' => $ib->batch_number,
                                'expiry_date' => $expStr,
                                'delta' => $batchDelta,
                            ];
                        }
                    }

                    $resolvedBatchIds = [];
                    if ($batchDeltas !== []) {
                        $resolvedBatchIds = $this->stockBatchService->reconcileOpnameBatches(
                            warehouseId: (int) $opname->warehouse_id,
                            productVariantId: (int) $item->product_variant_id,
                            batchDeltas: $batchDeltas,
                            unitCost: $effectiveUnitCost,
                            opnameId: (int) $opname->id,
                            stockMutationId: $mutationId,
                            notes: $item->notes ?: $opname->notes,
                        );
                    }

                    foreach ($itemBatches as $ib) {
                        $expStr = $ib->expiry_date?->toDateString() ?? '';
                        $resolvedId = $resolvedBatchIds[$expStr]
                            ?? $ib->stock_batch_id
                            ?? ($liveBatchesByDate->get($expStr)?->id ? (int) $liveBatchesByDate->get($expStr)->id : null);

                        if ($resolvedId && $ib->stock_batch_id !== $resolvedId) {
                            $ib->forceFill(['stock_batch_id' => $resolvedId])->save();
                        }

                        if ($ib->expired_action === 'write_off_on_post' && round((float) ($ib->counted_quantity ?? 0), 4) > 0.0) {
                            $writeoffTargets[] = [
                                'opname_item_batch_id' => (int) $ib->id,
                                'product_variant_id' => (int) $item->product_variant_id,
                                'stock_batch_id' => $resolvedId,
                                'expiry_date' => $expStr,
                                'quantity' => round((float) $ib->counted_quantity, 4),
                            ];
                        }
                    }
                }
            }

            if ($writeoffTargets !== [] && $hasBatchTables) {
                $writeoffResult = $this->stockBatchService->writeOffOpnameBatches(
                    warehouseId: (int) $opname->warehouse_id,
                    targets: $writeoffTargets,
                    opnameId: (int) $opname->id,
                    opnameDocumentNumber: $opname->document_number,
                );

                if ($writeoffResult) {
                    StockOpnameItemBatch::query()
                        ->where('merchant_id', $merchantId)
                        ->whereIn('id', $writeoffResult['item_batch_ids'])
                        ->update(['writeoff_id' => $writeoffResult['writeoff_id'], 'updated_at' => now()]);
                }
            }

            $opname->forceFill([
                'status' => StockOpnameStatus::Posted->value,
                'posted_at' => now(),
                'posted_by' => $userId,
                'updated_by' => $userId,
            ])->save();

            return $this->findForCurrentMerchant((int) $opname->id);
        });
    }

    public function cancel(int $id, string $reason): array
    {
        $merchantId = $this->requireMerchant();
        $userId = auth()->guard('merchant')->id();

        return DB::transaction(function () use ($id, $reason, $merchantId, $userId): array {
            $opname = $this->lockOpname($id, $merchantId);
            $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

            if ($opname->status === StockOpnameStatus::Posted) {
                throw ValidationException::withMessages([
                    'status' => 'Dokumen Stock Opname yang sudah diposting bersifat final dan tidak dapat dibatalkan.',
                ]);
            }

            if (! $opname->status->canBeCancelled()) {
                throw ValidationException::withMessages([
                    'status' => 'Dokumen ini sudah dibatalkan.',
                ]);
            }

            $opname->forceFill([
                'status' => StockOpnameStatus::Cancelled->value,
                'cancel_reason' => trim($reason),
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'updated_by' => $userId,
            ])->save();

            return $this->findForCurrentMerchant((int) $opname->id);
        });
    }

    public function streamExportWorksheetCsv(int $id): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $tz = $this->resolveMerchantTimezone();

        $opname = $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

        $isBlindMasked = $opname->count_mode === StockOpnameCountMode::Blind
            && $opname->status === StockOpnameStatus::InProgress;

        $filename = 'lembar-kerja-opname-'.$opname->document_number.'-'.now($tz)->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($opname, $merchantId, $isBlindMasked): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");

            $headers = [
                'SKU',
                'Nama Produk',
                'Varian',
                'Satuan',
                'Lacak Batch',
                'No Batch',
                'Tanggal Expired (YYYY-MM-DD)',
            ];
            if (! $isBlindMasked) {
                $headers[] = 'Stok Sistem';
            }
            $headers[] = 'Jumlah Hitung Fisik';
            $headers[] = 'Aksi Expired (keep_expired/write_off_on_post)';
            $headers[] = 'Catatan';
            fputcsv($out, $headers);

            $rows = DB::table('stock_opname_items as oi')
                ->join('product_variants as pv', 'pv.id', '=', 'oi.product_variant_id')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->join('units as u', 'u.id', '=', 'oi.unit_id')
                ->where('oi.merchant_id', $merchantId)
                ->where('oi.stock_opname_id', $opname->id)
                ->orderBy('p.name')
                ->orderBy('pv.sku')
                ->get([
                    'oi.id', 'pv.sku', 'p.name as product_name', 'pv.name as variant_name',
                    'u.code as unit_code', 'u.name as unit_name', 'oi.conversion_rate',
                    'oi.is_batch_tracked', 'oi.system_quantity', 'oi.counted_unit_quantity', 'oi.notes',
                ]);

            $batchesByItem = DB::table('stock_opname_item_batches')
                ->where('merchant_id', $merchantId)
                ->whereIn('stock_opname_item_id', $rows->pluck('id')->all() ?: [0])
                ->orderBy('expiry_date')
                ->get()
                ->groupBy('stock_opname_item_id');

            foreach ($rows as $r) {
                $unitLabel = $r->unit_code ?: $r->unit_name;
                $conv = (float) $r->conversion_rate > 0 ? (float) $r->conversion_rate : 1.0;

                if ($r->is_batch_tracked) {
                    $itemBatches = $batchesByItem->get($r->id, collect());
                    if ($itemBatches->isNotEmpty()) {
                        foreach ($itemBatches as $b) {
                            $csvRow = [
                                $this->csvSafe((string) $r->sku),
                                $this->csvSafe((string) $r->product_name),
                                $this->csvSafe((string) ($r->variant_name ?? '')),
                                $this->csvSafe((string) $unitLabel),
                                'YA',
                                $this->csvSafe((string) ($b->batch_number ?? '')),
                                $b->expiry_date ? Carbon::parse((string) $b->expiry_date)->toDateString() : '',
                            ];
                            if (! $isBlindMasked) {
                                $csvRow[] = number_format((float) $b->system_quantity, 4, '.', '');
                            }
                            $csvRow[] = $b->counted_quantity !== null ? number_format((float) $b->counted_quantity, 4, '.', '') : '';
                            $csvRow[] = (string) ($b->expired_action ?? 'keep_expired');
                            $csvRow[] = $this->csvSafe((string) ($b->notes ?? ''));
                            fputcsv($out, $csvRow);
                        }

                        continue;
                    }
                }

                $csvRow = [
                    $this->csvSafe((string) $r->sku),
                    $this->csvSafe((string) $r->product_name),
                    $this->csvSafe((string) ($r->variant_name ?? '')),
                    $this->csvSafe((string) $unitLabel),
                    $r->is_batch_tracked ? 'YA' : 'TIDAK',
                    '',
                    '',
                ];
                if (! $isBlindMasked) {
                    $csvRow[] = number_format(round((float) $r->system_quantity / $conv, 4), 4, '.', '');
                }
                $csvRow[] = $r->counted_unit_quantity !== null ? number_format((float) $r->counted_unit_quantity, 4, '.', '') : '';
                $csvRow[] = 'keep_expired';
                $csvRow[] = $this->csvSafe((string) ($r->notes ?? ''));
                fputcsv($out, $csvRow);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function downloadExportWorksheetExcel(int $id): BinaryFileResponse
    {
        $merchantId = $this->requireMerchant();
        $tz = $this->resolveMerchantTimezone();

        $opname = $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

        $isBlindMasked = $opname->count_mode === StockOpnameCountMode::Blind
            && $opname->status === StockOpnameStatus::InProgress;

        $headers = [
            'SKU',
            'Nama Produk',
            'Varian',
            'Satuan',
            'Lacak Batch',
            'No Batch',
            'Tanggal Expired (YYYY-MM-DD)',
        ];
        if (! $isBlindMasked) {
            $headers[] = 'Stok Sistem';
        }
        $headers[] = 'Jumlah Hitung Fisik';
        $headers[] = 'Aksi Expired (keep_expired/write_off_on_post)';
        $headers[] = 'Catatan';

        $dbRows = DB::table('stock_opname_items as oi')
            ->join('product_variants as pv', 'pv.id', '=', 'oi.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('units as u', 'u.id', '=', 'oi.unit_id')
            ->where('oi.merchant_id', $merchantId)
            ->where('oi.stock_opname_id', $opname->id)
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->get([
                'oi.id', 'pv.sku', 'p.name as product_name', 'pv.name as variant_name',
                'u.code as unit_code', 'u.name as unit_name', 'oi.conversion_rate',
                'oi.is_batch_tracked', 'oi.system_quantity', 'oi.counted_unit_quantity', 'oi.notes',
            ]);

        $batchesByItem = DB::table('stock_opname_item_batches')
            ->where('merchant_id', $merchantId)
            ->whereIn('stock_opname_item_id', $dbRows->pluck('id')->all() ?: [0])
            ->orderBy('expiry_date')
            ->get()
            ->groupBy('stock_opname_item_id');

        $excelRows = [];

        foreach ($dbRows as $r) {
            $unitLabel = $r->unit_code ?: $r->unit_name;
            $conv = (float) $r->conversion_rate > 0 ? (float) $r->conversion_rate : 1.0;

            if ($r->is_batch_tracked) {
                $itemBatches = $batchesByItem->get($r->id, collect());
                if ($itemBatches->isNotEmpty()) {
                    foreach ($itemBatches as $b) {
                        $row = [
                            (string) $r->sku,
                            (string) $r->product_name,
                            (string) ($r->variant_name ?? ''),
                            (string) $unitLabel,
                            'YA',
                            (string) ($b->batch_number ?? ''),
                            $b->expiry_date ? Carbon::parse((string) $b->expiry_date)->toDateString() : '',
                        ];
                        if (! $isBlindMasked) {
                            $row[] = round((float) $b->system_quantity, 4);
                        }
                        $row[] = $b->counted_quantity !== null ? round((float) $b->counted_quantity, 4) : '';
                        $row[] = (string) ($b->expired_action ?? 'keep_expired');
                        $row[] = (string) ($b->notes ?? '');
                        $excelRows[] = $row;
                    }

                    continue;
                }
            }

            $row = [
                (string) $r->sku,
                (string) $r->product_name,
                (string) ($r->variant_name ?? ''),
                (string) $unitLabel,
                $r->is_batch_tracked ? 'YA' : 'TIDAK',
                '',
                '',
            ];
            if (! $isBlindMasked) {
                $row[] = round((float) $r->system_quantity / $conv, 4);
            }
            $row[] = $r->counted_unit_quantity !== null ? round((float) $r->counted_unit_quantity, 4) : '';
            $row[] = 'keep_expired';
            $row[] = (string) ($r->notes ?? '');
            $excelRows[] = $row;
        }

        $filename = 'lembar-kerja-opname-'.$opname->document_number.'-'.now($tz)->format('Ymd-His').'.xlsx';

        return Excel::download(
            new StockOpnameWorksheetExport($headers, $excelRows, $isBlindMasked),
            $filename,
        );
    }

    public function importWorksheetCsv(int $id, UploadedFile $file): array
    {
        $merchantId = $this->requireMerchant();
        $opname = $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

        if ($opname->status !== StockOpnameStatus::InProgress) {
            throw ValidationException::withMessages(['status' => 'Import lembar kerja hanya dapat dilakukan saat opname berstatus Sedang Dihitung.']);
        }

        $path = $file->getRealPath();
        if (! $path || ! is_file($path)) {
            throw ValidationException::withMessages(['file' => 'File lembar kerja tidak dapat dibaca.']);
        }

        $extension = strtolower((string) $file->getClientOriginalExtension());
        $rawRows = [];

        if (in_array($extension, ['xlsx', 'xls'], true)) {
            try {
                $collector = new RawSheetRowsCollector;
                Excel::import($collector, $path);
                $rawRows = $collector->rows;
            } catch (\Throwable) {
                throw ValidationException::withMessages(['file' => 'File Excel lembar kerja tidak dapat dibaca atau rusak.']);
            }
        } else {
            $handle = fopen($path, 'r');
            if ($handle === false) {
                throw ValidationException::withMessages(['file' => 'File CSV tidak dapat dibaca.']);
            }
            while (($cols = fgetcsv($handle)) !== false) {
                $rawRows[] = $cols;
            }
            fclose($handle);
        }

        $header = $rawRows[0] ?? null;
        if (! is_array($header) || $header === []) {
            throw ValidationException::withMessages(['file' => 'File lembar kerja kosong atau header tidak valid.']);
        }

        // Bersihkan UTF-8 BOM dari header pertama
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($header[0] ?? ''));
        $normalizedHeaders = array_map(static fn ($h) => strtolower(trim((string) $h)), $header);

        $skuIdx = array_search('sku', $normalizedHeaders, true);
        $qtyIdx = false;
        foreach ($normalizedHeaders as $i => $h) {
            if (str_contains($h, 'hitung') || str_contains($h, 'counted')) {
                $qtyIdx = $i;
                break;
            }
        }
        $expIdx = false;
        foreach ($normalizedHeaders as $i => $h) {
            if (str_contains($h, 'expired') && ! str_contains($h, 'aksi')) {
                $expIdx = $i;
                break;
            }
        }
        $batchIdx = array_search('no batch', $normalizedHeaders, true);
        $actionIdx = false;
        foreach ($normalizedHeaders as $i => $h) {
            if (str_contains($h, 'aksi expired') || str_contains($h, 'expired_action')) {
                $actionIdx = $i;
                break;
            }
        }
        $notesIdx = array_search('catatan', $normalizedHeaders, true);

        if ($skuIdx === false || $qtyIdx === false) {
            throw ValidationException::withMessages([
                'file' => 'Header file wajib memiliki kolom "SKU" dan "Jumlah Hitung Fisik". Gunakan file hasil Export Lembar Kerja.',
            ]);
        }

        $itemsBySku = DB::table('stock_opname_items as oi')
            ->join('product_variants as pv', 'pv.id', '=', 'oi.product_variant_id')
            ->where('oi.merchant_id', $merchantId)
            ->where('oi.stock_opname_id', $opname->id)
            ->get(['oi.id', 'oi.unit_id', 'oi.is_batch_tracked', 'pv.sku'])
            ->keyBy(fn ($r) => strtoupper(trim((string) $r->sku)));

        $groupedPayloads = [];
        $errors = [];

        foreach (array_slice($rawRows, 1) as $offset => $cols) {
            $rowNum = $offset + 2;
            if (! is_array($cols) || $cols === [null] || $cols === []) {
                continue;
            }

            $sku = strtoupper(trim((string) ($cols[$skuIdx] ?? '')));
            $rawQtyVal = $cols[$qtyIdx] ?? null;
            $rawQtyStr = trim((string) ($rawQtyVal ?? ''));
            if ($sku === '' || $rawQtyStr === '') {
                continue;
            }

            $dbItem = $itemsBySku->get($sku);
            if (! $dbItem) {
                $errors[] = "Baris {$rowNum}: SKU \"{$sku}\" tidak ada dalam sesi opname ini.";

                continue;
            }

            $parsedQty = ProductImportSchema::parseNumeric($rawQtyVal);
            if ($parsedQty === null || $parsedQty === 'invalid' || (float) $parsedQty < 0) {
                $errors[] = "Baris {$rowNum}: Jumlah hitung SKU \"{$sku}\" harus angka >= 0.";

                continue;
            }

            $qty = round((float) $parsedQty, 4);
            $note = ($notesIdx !== false && isset($cols[$notesIdx])) ? trim((string) $cols[$notesIdx]) : null;
            $itemId = (int) $dbItem->id;

            if ($dbItem->is_batch_tracked) {
                $rawExpVal = $expIdx !== false ? ($cols[$expIdx] ?? null) : null;
                if ($rawExpVal === null || trim((string) $rawExpVal) === '') {
                    $errors[] = "Baris {$rowNum}: SKU \"{$sku}\" melacak kedaluwarsa, Tanggal Expired (YYYY-MM-DD) wajib diisi.";

                    continue;
                }

                $expDate = ProductImportSchema::parseDate($rawExpVal);
                if ($expDate === null || $expDate === 'invalid') {
                    $errors[] = "Baris {$rowNum}: Format tanggal expired \"".trim((string) $rawExpVal).'" tidak valid.';

                    continue;
                }

                $batchNum = ($batchIdx !== false && isset($cols[$batchIdx])) ? trim((string) $cols[$batchIdx]) : null;
                $actionRaw = ($actionIdx !== false && isset($cols[$actionIdx])) ? trim((string) $cols[$actionIdx]) : 'keep_expired';
                $action = in_array($actionRaw, ['keep_expired', 'write_off_on_post'], true) ? $actionRaw : 'keep_expired';

                if (! isset($groupedPayloads[$itemId])) {
                    $groupedPayloads[$itemId] = [
                        'id' => $itemId,
                        'unit_id' => (int) $dbItem->unit_id,
                        'batches' => [],
                    ];
                }
                $groupedPayloads[$itemId]['batches'][] = [
                    'batch_number' => $batchNum !== '' ? $batchNum : null,
                    'expiry_date' => $expDate,
                    'counted_quantity' => $qty,
                    'expired_action' => $action,
                    'notes' => $note !== '' ? $note : null,
                ];
            } else {
                $groupedPayloads[$itemId] = [
                    'id' => $itemId,
                    'unit_id' => (int) $dbItem->unit_id,
                    'counted_unit_quantity' => $qty,
                    'notes' => $note !== '' ? $note : null,
                ];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['file' => implode(' ', array_slice($errors, 0, 5))]);
        }

        if ($groupedPayloads === []) {
            throw ValidationException::withMessages(['file' => 'Tidak ada baris jumlah hitung yang terisi di file lembar kerja.']);
        }

        $result = $this->saveCounts((int) $opname->id, array_values($groupedPayloads));

        return [
            'imported_items_count' => $result['saved_count'],
            'opname' => $result['opname'],
        ];
    }

    public function streamExportVarianceCsv(int $id): StreamedResponse
    {
        $merchantId = $this->requireMerchant();
        $canViewCost = $this->canViewCost();
        $tz = $this->resolveMerchantTimezone();

        $opname = $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $this->assertCanAccessWarehouse($merchantId, (int) $opname->warehouse_id);

        if (! in_array($opname->status, [StockOpnameStatus::InReview, StockOpnameStatus::Posted], true)) {
            throw ValidationException::withMessages(['status' => 'Laporan selisih hanya tersedia pada status Menunggu Review atau Diposting.']);
        }

        $filename = 'laporan-selisih-opname-'.$opname->document_number.'-'.now($tz)->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($opname, $merchantId, $canViewCost): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");

            $headers = [
                'No. Dokumen',
                'SKU',
                'Nama Produk',
                'Varian',
                'Satuan Dasar',
                'Stok Sistem (Base)',
                'Hitung Fisik (Base)',
                'Selisih (Base)',
                'Delta Terposting',
            ];
            if ($canViewCost) {
                $headers[] = 'HPP Sistem';
                $headers[] = 'Dampak Nilai (IDR)';
            }
            $headers[] = 'Status Hitung';
            $headers[] = 'Catatan';
            fputcsv($out, $headers);

            $rows = DB::table('stock_opname_items as oi')
                ->join('product_variants as pv', 'pv.id', '=', 'oi.product_variant_id')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->join('units as u', 'u.id', '=', 'oi.unit_id')
                ->where('oi.merchant_id', $merchantId)
                ->where('oi.stock_opname_id', $opname->id)
                ->orderBy('p.name')
                ->orderBy('pv.sku')
                ->get([
                    'pv.sku', 'p.name as product_name', 'pv.name as variant_name',
                    'u.code as unit_code', 'u.name as unit_name',
                    'oi.system_quantity', 'oi.counted_base_quantity',
                    'oi.variance_base_quantity', 'oi.posted_delta_quantity',
                    'oi.system_avg_cost', 'oi.variance_value',
                    'oi.count_status', 'oi.notes',
                ]);

            foreach ($rows as $r) {
                $csvRow = [
                    $this->csvSafe((string) $opname->document_number),
                    $this->csvSafe((string) $r->sku),
                    $this->csvSafe((string) $r->product_name),
                    $this->csvSafe((string) ($r->variant_name ?? '')),
                    $this->csvSafe((string) ($r->unit_code ?: $r->unit_name)),
                    number_format((float) $r->system_quantity, 4, '.', ''),
                    $r->counted_base_quantity !== null ? number_format((float) $r->counted_base_quantity, 4, '.', '') : '',
                    $r->variance_base_quantity !== null ? number_format((float) $r->variance_base_quantity, 4, '.', '') : '',
                    $r->posted_delta_quantity !== null ? number_format((float) $r->posted_delta_quantity, 4, '.', '') : '',
                ];
                if ($canViewCost) {
                    $csvRow[] = number_format((float) $r->system_avg_cost, 2, '.', '');
                    $csvRow[] = $r->variance_value !== null ? number_format((float) $r->variance_value, 2, '.', '') : '0.00';
                }
                $csvRow[] = (string) $r->count_status;
                $csvRow[] = $this->csvSafe((string) ($r->notes ?? ''));
                fputcsv($out, $csvRow);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    // =========================================================================
    // Snapshot Builder & Hydration Helpers
    // =========================================================================

    private function startInTransaction(StockOpname $opname, int $merchantId): void
    {
        $filters = is_array($opname->scope_filters) ? $opname->scope_filters : [];
        $type = $opname->opname_type->value;
        $includeZero = filter_var($filters['include_zero_stock'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $includeUnstocked = filter_var($filters['include_unstocked_catalog'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $categoryIds = array_values(array_filter(array_map('intval', (array) ($filters['category_ids'] ?? []))));
        $productTypes = array_values(array_filter(array_map('strval', (array) ($filters['product_types'] ?? []))));
        $variantIds = array_values(array_filter(array_map('intval', (array) ($filters['product_variant_ids'] ?? []))));

        if ($type === 'partial') {
            $selectedIds = $variantIds;
        } else {
            $query = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->leftJoin('warehouse_stocks as ws', function ($join) use ($merchantId, $opname) {
                    $join->on('ws.product_variant_id', '=', 'pv.id')
                        ->where('ws.merchant_id', '=', $merchantId)
                        ->where('ws.warehouse_id', '=', $opname->warehouse_id);
                })
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->whereIn('p.type', $productTypes !== [] ? $productTypes : ['product', 'raw_material', 'semi_finished'])
                ->where('p.track_stock', true)
                ->where('p.is_active', true)
                ->where('pv.is_active', true)
                ->whereNull('p.deleted_at')
                ->whereNull('pv.deleted_at');

            if ($type === 'expiry') {
                $hasTrackExpiry = $this->columnExists('products', 'track_expiry');
                $hasBatchTable = $this->tableExists('stock_batches');
                $query->where(function ($sub) use ($merchantId, $opname, $hasTrackExpiry, $hasBatchTable) {
                    if ($hasTrackExpiry) {
                        $sub->where('p.track_expiry', true);
                    }
                    if ($hasBatchTable) {
                        $method = $hasTrackExpiry ? 'orWhereExists' : 'whereExists';
                        $sub->{$method}(function ($bSub) use ($merchantId, $opname) {
                            $bSub->selectRaw('1')
                                ->from('stock_batches as sb')
                                ->whereColumn('sb.product_variant_id', 'pv.id')
                                ->where('sb.merchant_id', $merchantId)
                                ->where('sb.warehouse_id', $opname->warehouse_id)
                                ->where('sb.qty_remaining', '>', 0);
                        });
                    }
                });
            }

            if (! $includeUnstocked) {
                $query->whereNotNull('ws.id');
                if (! $includeZero) {
                    $query->where('ws.quantity', '<>', 0);
                }
            }

            if ($categoryIds !== [] && $this->tableExists('product_categories')) {
                $query->whereExists(function ($sub) use ($categoryIds) {
                    $sub->selectRaw('1')
                        ->from('product_categories as pc')
                        ->whereColumn('pc.product_id', 'p.id')
                        ->whereIn('pc.category_id', $categoryIds);
                });
            }

            $selectedIds = $query
                ->orderBy('p.name')
                ->orderBy('pv.sku')
                ->pluck('pv.id')
                ->map(fn ($v) => (int) $v)
                ->unique()
                ->values()
                ->all();
        }

        if ($selectedIds === [] && $type !== 'partial') {
            throw ValidationException::withMessages([
                'scope_filters' => 'Tidak ada produk berstok yang cocok dengan kriteria opname pada lokasi ini. Aktifkan "Sertakan Stok Kosong / Katalog" atau gunakan tipe Spot Check.',
            ]);
        }

        if ($selectedIds !== []) {
            $this->insertSnapshotItemsForVariants($opname, $merchantId, $selectedIds);
        }

        $opname->forceFill([
            'status' => StockOpnameStatus::InProgress->value,
            'started_at' => now(),
            'updated_by' => auth()->guard('merchant')->id(),
        ])->save();
    }

    private function insertSnapshotItemsForVariants(StockOpname $opname, int $merchantId, array $variantIds): void
    {
        if ($variantIds === []) {
            return;
        }

        $hasTrackExpiry = $this->columnExists('products', 'track_expiry');
        $hasBatchTables = $this->hasBatchTables();
        $now = now();

        foreach (array_chunk($variantIds, 300) as $chunkIds) {
            $variantSelects = ['pv.id as product_variant_id'];
            if ($hasTrackExpiry) {
                $variantSelects[] = 'p.track_expiry';
            }

            $variantsMeta = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->whereIn('pv.id', $chunkIds)
                ->get($variantSelects)
                ->keyBy('product_variant_id');

            $baseUnits = DB::table('product_variant_units as pvu')
                ->where('pvu.merchant_id', $merchantId)
                ->whereIn('pvu.product_variant_id', $chunkIds)
                ->where('pvu.is_active', true)
                ->whereNull('pvu.deleted_at')
                ->orderByDesc('pvu.is_base')
                ->orderBy('pvu.conversion_value')
                ->get(['pvu.product_variant_id', 'pvu.unit_id', 'pvu.conversion_value'])
                ->groupBy('product_variant_id');

            $stocks = DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $opname->warehouse_id)
                ->whereIn('product_variant_id', $chunkIds)
                ->get(['product_variant_id', 'quantity', 'avg_cost'])
                ->keyBy('product_variant_id');

            $activeBatches = $hasBatchTables
                ? DB::table('stock_batches')
                    ->where('merchant_id', $merchantId)
                    ->where('warehouse_id', $opname->warehouse_id)
                    ->whereIn('product_variant_id', $chunkIds)
                    ->where('qty_remaining', '>', 0)
                    ->orderBy('expiry_date')
                    ->orderBy('id')
                    ->get(['id', 'product_variant_id', 'batch_number', 'expiry_date', 'qty_remaining'])
                    ->groupBy('product_variant_id')
                : collect();

            $itemRows = [];
            $batchPayloadByVariant = [];

            foreach ($chunkIds as $vId) {
                $unitRow = ($baseUnits->get($vId) ?? collect())->first();
                if (! $unitRow) {
                    continue;
                }

                $meta = $variantsMeta->get($vId);
                $stock = $stocks->get($vId);
                $sysQty = round((float) ($stock->quantity ?? 0), 4);
                $sysCost = round((float) ($stock->avg_cost ?? 0), 4);
                $batches = $activeBatches->get($vId, collect());
                $isBatchTracked = ($hasTrackExpiry && (bool) ($meta->track_expiry ?? false)) || $batches->isNotEmpty();

                $sumBatches = round((float) $batches->sum('qty_remaining'), 4);
                $unbatched = $isBatchTracked ? round($sysQty - $sumBatches, 4) : 0.0;
                $hasDrift = $isBatchTracked && abs($unbatched) > 0.0001;

                $itemRows[] = [
                    'merchant_id' => $merchantId,
                    'stock_opname_id' => $opname->id,
                    'product_variant_id' => $vId,
                    'unit_id' => (int) $unitRow->unit_id,
                    'conversion_rate' => (float) $unitRow->conversion_value > 0 ? (float) $unitRow->conversion_value : 1.0,
                    'is_batch_tracked' => $isBatchTracked,
                    'system_quantity' => $sysQty,
                    'system_avg_cost' => $sysCost,
                    'has_batch_drift' => $hasDrift,
                    'unbatched_system_quantity' => $unbatched,
                    'count_status' => 'pending',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if ($isBatchTracked && $batches->isNotEmpty()) {
                    $batchPayloadByVariant[$vId] = $batches;
                }
            }

            if ($itemRows !== []) {
                DB::table('stock_opname_items')->insert($itemRows);

                if ($batchPayloadByVariant !== []) {
                    $insertedItems = DB::table('stock_opname_items')
                        ->where('merchant_id', $merchantId)
                        ->where('stock_opname_id', $opname->id)
                        ->whereIn('product_variant_id', array_keys($batchPayloadByVariant))
                        ->pluck('id', 'product_variant_id');

                    $batchRows = [];
                    foreach ($batchPayloadByVariant as $vId => $batches) {
                        $opItemId = $insertedItems->get($vId);
                        if (! $opItemId) {
                            continue;
                        }
                        foreach ($batches as $b) {
                            $batchRows[] = [
                                'merchant_id' => $merchantId,
                                'stock_opname_item_id' => (int) $opItemId,
                                'stock_batch_id' => (int) $b->id,
                                'batch_number' => $b->batch_number,
                                'expiry_date' => Carbon::parse((string) $b->expiry_date)->toDateString(),
                                'system_quantity' => round((float) $b->qty_remaining, 4),
                                'counted_quantity' => null,
                                'variance_quantity' => null,
                                'is_new_batch' => false,
                                'expired_action' => 'keep_expired',
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }

                    if ($batchRows !== []) {
                        DB::table('stock_opname_item_batches')->insert($batchRows);
                    }
                }
            }
        }
    }

    private function fetchSingleHydratedItem(StockOpname $opname, int $variantId, int $merchantId, bool $canViewCost): array
    {
        $row = DB::table('stock_opname_items as item')
            ->join('product_variants as pv', 'pv.id', '=', 'item.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('units as u', 'u.id', '=', 'item.unit_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'item.counted_by')
            ->where('item.merchant_id', $merchantId)
            ->where('item.stock_opname_id', $opname->id)
            ->where('item.product_variant_id', $variantId)
            ->select([
                'item.id', 'item.stock_opname_id', 'item.product_variant_id',
                'p.id as product_id', 'p.name as product_name', 'p.type as product_type',
                'pv.name as variant_name', 'pv.sku',
                'item.unit_id', 'u.name as unit_name', 'u.code as unit_code',
                'item.conversion_rate', 'item.is_batch_tracked',
                'item.system_quantity', 'item.system_avg_cost',
                'item.counted_unit_quantity', 'item.counted_base_quantity',
                'item.variance_base_quantity', 'item.posted_delta_quantity', 'item.variance_value',
                'item.has_batch_drift', 'item.unbatched_system_quantity',
                'item.count_status', 'item.counted_at', 'item.counted_by', 'cu.name as counted_by_name',
                'item.recount_note', 'item.notes',
            ])
            ->first();

        abort_if(! $row, 404, 'Item opname tidak ditemukan.');
        $isBlindMasked = $opname->count_mode === StockOpnameCountMode::Blind
            && $opname->status === StockOpnameStatus::InProgress;

        return $this->hydrateOpnameItems(collect([$row]), $opname, $merchantId, $canViewCost, $isBlindMasked)[0];
    }

    private function hydrateOpnameItems(
        Collection $rows,
        StockOpname $opname,
        int $merchantId,
        bool $canViewCost,
        bool $isBlindMasked,
    ): array {
        if ($rows->isEmpty()) {
            return [];
        }

        $itemIds = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();
        $variantIds = $rows->pluck('product_variant_id')->map(fn ($v) => (int) $v)->unique()->values()->all();

        $unitsByVariant = $this->loadUnitsByVariantIds($merchantId, $variantIds, $canViewCost && ! $isBlindMasked);
        $batchesByItem = DB::table('stock_opname_item_batches')
            ->where('merchant_id', $merchantId)
            ->whereIn('stock_opname_item_id', $itemIds)
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->get()
            ->groupBy('stock_opname_item_id');

        $opnameDate = $opname->opname_date?->copy()->startOfDay() ?? Carbon::today();
        [$criticalDays, $warningDays] = $this->expiryThresholds();

        return $rows->map(function ($row) use ($unitsByVariant, $batchesByItem, $canViewCost, $isBlindMasked, $opnameDate, $criticalDays, $warningDays): array {
            $itemBatches = ($batchesByItem->get($row->id) ?? collect())->map(function ($b) use ($isBlindMasked, $opnameDate, $criticalDays, $warningDays): array {
                $expStr = Carbon::parse((string) $b->expiry_date)->toDateString();
                $expDate = Carbon::parse($expStr)->startOfDay();
                $daysUntil = (int) $opnameDate->diffInDays($expDate, false);
                $expiryStatus = match (true) {
                    $daysUntil < 0 => 'expired',
                    $daysUntil <= $criticalDays => 'critical',
                    $daysUntil <= $warningDays => 'warning',
                    default => 'safe',
                };

                return [
                    'id' => (int) $b->id,
                    'stock_batch_id' => $b->stock_batch_id ? (int) $b->stock_batch_id : null,
                    'batch_number' => $b->batch_number,
                    'expiry_date' => $expStr,
                    'days_until_expiry' => $daysUntil,
                    'expiry_status' => $expiryStatus,
                    'system_quantity' => $isBlindMasked ? null : round((float) $b->system_quantity, 4),
                    'counted_quantity' => $b->counted_quantity !== null ? round((float) $b->counted_quantity, 4) : null,
                    'variance_quantity' => $isBlindMasked
                        ? null
                        : ($b->variance_quantity !== null ? round((float) $b->variance_quantity, 4) : null),
                    'is_new_batch' => (bool) $b->is_new_batch,
                    'expired_action' => (string) ($b->expired_action ?? 'keep_expired'),
                    'writeoff_id' => $b->writeoff_id ? (int) $b->writeoff_id : null,
                    'notes' => $b->notes,
                ];
            })->values()->all();

            return [
                'id' => (int) $row->id,
                'stock_opname_id' => (int) $row->stock_opname_id,
                'product_variant_id' => (int) $row->product_variant_id,
                'product_id' => (int) $row->product_id,
                'product_name' => $row->product_name,
                'product_type' => $row->product_type ?? 'product',
                'variant_name' => $row->variant_name,
                'sku' => $row->sku,
                'unit_id' => (int) $row->unit_id,
                'unit_name' => $row->unit_name,
                'unit_code' => $row->unit_code,
                'conversion_rate' => round((float) $row->conversion_rate, 4),
                'is_batch_tracked' => (bool) $row->is_batch_tracked,
                'system_quantity' => $isBlindMasked ? null : round((float) $row->system_quantity, 4),
                'system_avg_cost' => ($canViewCost && ! $isBlindMasked) ? round((float) $row->system_avg_cost, 4) : null,
                'counted_unit_quantity' => $row->counted_unit_quantity !== null ? round((float) $row->counted_unit_quantity, 4) : null,
                'counted_base_quantity' => $row->counted_base_quantity !== null ? round((float) $row->counted_base_quantity, 4) : null,
                'variance_base_quantity' => $isBlindMasked
                    ? null
                    : ($row->variance_base_quantity !== null ? round((float) $row->variance_base_quantity, 4) : null),
                'posted_delta_quantity' => $row->posted_delta_quantity !== null ? round((float) $row->posted_delta_quantity, 4) : null,
                'variance_value' => ($canViewCost && ! $isBlindMasked && $row->variance_value !== null)
                    ? round((float) $row->variance_value, 2)
                    : null,
                'has_batch_drift' => $isBlindMasked ? false : (bool) $row->has_batch_drift,
                'unbatched_system_quantity' => $isBlindMasked ? null : round((float) $row->unbatched_system_quantity, 4),
                'count_status' => (string) $row->count_status,
                'counted_at' => $row->counted_at ? Carbon::parse((string) $row->counted_at)->toIso8601String() : null,
                'counted_by' => $row->counted_by ? (int) $row->counted_by : null,
                'counted_by_name' => $row->counted_by_name,
                'recount_note' => $row->recount_note,
                'notes' => $row->notes,
                'units' => $unitsByVariant->get((int) $row->product_variant_id, []),
                'batches' => $itemBatches,
            ];
        })->values()->all();
    }

    // =========================================================================
    // Query Builders, Filters & Security Helpers
    // =========================================================================

    private function buildBaseQuery(int $merchantId, ?array $accessibleBranchIds): Builder
    {
        $hasWarehouseCode = $this->columnExists('warehouses', 'code');
        $hasWarehouseType = $this->columnExists('warehouses', 'type');
        $hasSystemOutlet = $this->columnExists('warehouses', 'is_system_outlet');
        $hasUsers = $this->tableExists('users');

        $selects = [
            'stock_opnames.id',
            'stock_opnames.document_number',
            'stock_opnames.session_group_code',
            'stock_opnames.warehouse_id',
            'warehouses.name as warehouse_name',
            'stock_opnames.opname_date',
            'stock_opnames.opname_type',
            'stock_opnames.count_mode',
            'stock_opnames.reconciliation_mode',
            'stock_opnames.status',
            'stock_opnames.notes',
            'stock_opnames.assigned_to',
            'stock_opnames.started_at',
            'stock_opnames.submitted_at',
            'stock_opnames.posted_at',
            'stock_opnames.created_at',
        ];

        if ($hasWarehouseCode) {
            $selects[] = 'warehouses.code as warehouse_code';
        }
        if ($hasWarehouseType) {
            $selects[] = 'warehouses.type as warehouse_type';
        }
        if ($hasSystemOutlet) {
            $selects[] = 'warehouses.is_system_outlet';
        }

        $query = $this->model->newQuery()
            ->join('warehouses', function ($join) use ($merchantId) {
                $join->on('warehouses.id', '=', 'stock_opnames.warehouse_id')
                    ->where('warehouses.merchant_id', '=', $merchantId);
            })
            ->where('stock_opnames.merchant_id', $merchantId)
            ->whereNull('warehouses.deleted_at');

        if ($hasUsers) {
            $query->leftJoin('users as creator', 'creator.id', '=', 'stock_opnames.created_by')
                ->leftJoin('users as assignee', 'assignee.id', '=', 'stock_opnames.assigned_to')
                ->leftJoin('users as poster', 'poster.id', '=', 'stock_opnames.posted_by');
            $selects[] = 'creator.name as created_by_name';
            $selects[] = 'assignee.name as assigned_to_name';
            $selects[] = 'poster.name as posted_by_name';
        }

        $query->select($selects);

        if ($accessibleBranchIds !== null) {
            if ($accessibleBranchIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereExists(function ($sub) use ($merchantId, $accessibleBranchIds) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as ubw')
                        ->join('branches as ub', 'ub.id', '=', 'ubw.branch_id')
                        ->whereColumn('ubw.warehouse_id', 'stock_opnames.warehouse_id')
                        ->where('ubw.merchant_id', $merchantId)
                        ->where('ubw.is_active', true)
                        ->where('ub.merchant_id', $merchantId)
                        ->whereNull('ub.deleted_at')
                        ->whereIn('ub.id', $accessibleBranchIds);
                });
            }
        }

        return $query;
    }

    /**
     * @return array<int, AllowedFilter>
     */
    private function buildAllowedFilters(int $merchantId): array
    {
        return [
            AllowedFilter::callback('branch_id', function (Builder $query, mixed $value) use ($merchantId) {
                if (! is_numeric($value)) {
                    return;
                }
                $branchId = (int) $value;
                $query->whereExists(function ($sub) use ($merchantId, $branchId) {
                    $sub->selectRaw('1')
                        ->from('branch_warehouses as filter_bw')
                        ->join('branches as filter_branch', 'filter_branch.id', '=', 'filter_bw.branch_id')
                        ->whereColumn('filter_bw.warehouse_id', 'stock_opnames.warehouse_id')
                        ->where('filter_bw.merchant_id', $merchantId)
                        ->where('filter_bw.is_active', true)
                        ->where('filter_branch.merchant_id', $merchantId)
                        ->whereNull('filter_branch.deleted_at')
                        ->where('filter_branch.id', $branchId);
                });
            }),
            AllowedFilter::exact('warehouse_id', 'stock_opnames.warehouse_id'),
            AllowedFilter::callback('warehouse_role', function (Builder $query, mixed $value) use ($merchantId) {
                $role = is_string($value) ? trim($value) : '';
                $hasIsPrimary = $this->columnExists('branch_warehouses', 'is_primary');
                if ($role === 'pos_primary' && $hasIsPrimary) {
                    $query->whereExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as rbw')
                            ->join('branches as rb', 'rb.id', '=', 'rbw.branch_id')
                            ->whereColumn('rbw.warehouse_id', 'stock_opnames.warehouse_id')
                            ->where('rbw.merchant_id', $merchantId)
                            ->where('rbw.is_active', true)
                            ->where('rbw.is_primary', true)
                            ->where('rb.merchant_id', $merchantId)
                            ->whereNull('rb.deleted_at');
                    });
                } elseif ($role === 'distribution_center') {
                    $query->whereNotExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as rbw')
                            ->join('branches as rb', 'rb.id', '=', 'rbw.branch_id')
                            ->whereColumn('rbw.warehouse_id', 'stock_opnames.warehouse_id')
                            ->where('rbw.merchant_id', $merchantId)
                            ->where('rbw.is_active', true)
                            ->where('rb.merchant_id', $merchantId)
                            ->whereNull('rb.deleted_at');
                    });
                } elseif ($role === 'backroom') {
                    $query->whereExists(function ($sub) use ($merchantId) {
                        $sub->selectRaw('1')
                            ->from('branch_warehouses as rbw')
                            ->join('branches as rb', 'rb.id', '=', 'rbw.branch_id')
                            ->whereColumn('rbw.warehouse_id', 'stock_opnames.warehouse_id')
                            ->where('rbw.merchant_id', $merchantId)
                            ->where('rbw.is_active', true)
                            ->where('rb.merchant_id', $merchantId)
                            ->whereNull('rb.deleted_at');
                    });
                    if ($hasIsPrimary) {
                        $query->whereNotExists(function ($sub) use ($merchantId) {
                            $sub->selectRaw('1')
                                ->from('branch_warehouses as rbw2')
                                ->join('branches as rb2', 'rb2.id', '=', 'rbw2.branch_id')
                                ->whereColumn('rbw2.warehouse_id', 'stock_opnames.warehouse_id')
                                ->where('rbw2.merchant_id', $merchantId)
                                ->where('rbw2.is_active', true)
                                ->where('rbw2.is_primary', true)
                                ->where('rb2.merchant_id', $merchantId)
                                ->whereNull('rb2.deleted_at');
                        });
                    }
                }
            }),
            AllowedFilter::exact('status', 'stock_opnames.status'),
            AllowedFilter::exact('opname_type', 'stock_opnames.opname_type'),
            AllowedFilter::exact('count_mode', 'stock_opnames.count_mode'),
            AllowedFilter::exact('session_group_code', 'stock_opnames.session_group_code'),
            AllowedFilter::callback('date_from', function (Builder $query, mixed $value) {
                if (is_string($value) && trim($value) !== '') {
                    $query->whereDate('stock_opnames.opname_date', '>=', trim($value));
                }
            }),
            AllowedFilter::callback('date_to', function (Builder $query, mixed $value) {
                if (is_string($value) && trim($value) !== '') {
                    $query->whereDate('stock_opnames.opname_date', '<=', trim($value));
                }
            }),
            AllowedFilter::callback('search', function (Builder $query, mixed $value) {
                $term = is_string($value) ? trim($value) : '';
                if ($term === '') {
                    return;
                }
                $likeOp = $this->likeOperator();
                $pattern = '%'.$this->escapeLike($term).'%';
                $query->where(function ($sub) use ($likeOp, $pattern) {
                    $sub->whereRaw("stock_opnames.document_number {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("stock_opnames.session_group_code {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("stock_opnames.notes {$likeOp} ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("warehouses.name {$likeOp} ? ESCAPE '\\'", [$pattern]);
                });
            }),
        ];
    }

    /**
     * @return array<int, AllowedSort>
     */
    private function buildAllowedSorts(): array
    {
        return [
            AllowedSort::field('document_number', 'stock_opnames.document_number'),
            AllowedSort::callback('opname_date', function (Builder $query, bool $descending) {
                $dir = $descending ? 'desc' : 'asc';
                $query->orderBy('stock_opnames.opname_date', $dir)
                    ->orderBy('stock_opnames.id', $dir);
            }),
            AllowedSort::field('warehouse_name', 'warehouses.name'),
            AllowedSort::field('opname_type', 'stock_opnames.opname_type'),
            AllowedSort::field('status', 'stock_opnames.status'),
            AllowedSort::field('created_at', 'stock_opnames.created_at'),
        ];
    }

    private function hydrateListRows(
        Collection $rows,
        int $merchantId,
        bool $canViewCost,
        bool $canApprove,
        ?int $selectedBranchId,
    ): void {
        if ($rows->isEmpty()) {
            return;
        }

        $warehouseIds = $rows->pluck('warehouse_id')->unique()->values()->all();
        $opnameIds = $rows->pluck('id')->unique()->values()->all();

        $branchesByWarehouse = $this->loadBranchesByWarehouseIds($merchantId, $warehouseIds);

        $itemStats = DB::table('stock_opname_items')
            ->where('merchant_id', $merchantId)
            ->whereIn('stock_opname_id', $opnameIds)
            ->groupBy('stock_opname_id')
            ->selectRaw("
                stock_opname_id,
                COUNT(*) as total_items,
                COALESCE(SUM(CASE WHEN count_status = 'counted' THEN 1 ELSE 0 END), 0) as counted_items,
                COALESCE(SUM(CASE WHEN count_status = 'needs_recount' THEN 1 ELSE 0 END), 0) as recount_items,
                COALESCE(SUM(CASE WHEN count_status = 'counted' AND COALESCE(variance_base_quantity, 0) <> 0 THEN 1 ELSE 0 END), 0) as variance_items,
                COALESCE(SUM(COALESCE(variance_value, 0)), 0) as net_variance_value
            ")
            ->get()
            ->keyBy('stock_opname_id');

        foreach ($rows as $row) {
            $whId = (int) $row->warehouse_id;
            $branches = $branchesByWarehouse->get($whId, []);
            $primaryBranch = null;
            if ($selectedBranchId !== null) {
                $primaryBranch = collect($branches)->firstWhere('id', $selectedBranchId);
            }
            if ($primaryBranch === null) {
                $primaryBranch = collect($branches)->firstWhere('is_primary', true) ?? ($branches[0] ?? null);
            }

            $stat = $itemStats->get($row->id);
            $statusVal = $row->status instanceof StockOpnameStatus ? $row->status->value : (string) $row->status;
            $countModeVal = $row->count_mode instanceof StockOpnameCountMode ? $row->count_mode->value : (string) $row->count_mode;
            $isBlindInProgress = $countModeVal === 'blind' && $statusVal === 'in_progress';

            $row->branches = $branches;
            $row->branch_id = $primaryBranch['id'] ?? null;
            $row->branch_name = $primaryBranch['name'] ?? null;
            $row->warehouse_role = $this->resolveWarehouseRole($branches, (string) ($row->warehouse_type ?? 'storage'));
            $row->total_items_count = (int) ($stat->total_items ?? 0);
            $row->counted_items_count = (int) ($stat->counted_items ?? 0);
            $row->recount_items_count = (int) ($stat->recount_items ?? 0);
            $row->variance_items_count = $isBlindInProgress ? null : (int) ($stat->variance_items ?? 0);
            $row->can_view_cost = $canViewCost;
            $row->can_approve = $canApprove;
            $row->net_variance_value = ($canViewCost && ! $isBlindInProgress)
                ? round((float) ($stat->net_variance_value ?? 0), 2)
                : null;
        }
    }

    private function loadUnitsByVariantIds(int $merchantId, array $variantIds, bool $includeCost): Collection
    {
        if ($variantIds === []) {
            return collect();
        }

        $hasPucTable = $this->tableExists('product_unit_conversions');
        $hasBarcode = $this->columnExists('product_variant_units', 'barcode');

        $selects = [
            'pvu.product_variant_id',
            'pvu.unit_id',
            'u.name as unit_name',
            'u.code as unit_code',
            'pvu.is_base',
            $hasPucTable
                ? DB::raw('COALESCE(puc.conversion_value, pvu.conversion_value) as conversion_value')
                : 'pvu.conversion_value as conversion_value',
            'pvu.cost',
        ];
        if ($hasBarcode) {
            $selects[] = 'pvu.barcode';
        }

        $query = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('product_variant_units as pvu', 'pvu.product_variant_id', '=', 'pv.id')
            ->join('units as u', 'u.id', '=', 'pvu.unit_id');

        if ($hasPucTable) {
            $query->leftJoin('product_unit_conversions as puc', function ($join) use ($merchantId) {
                $join->on('puc.product_id', '=', 'p.id')
                    ->on('puc.unit_id', '=', 'pvu.unit_id')
                    ->where('puc.merchant_id', '=', $merchantId);
            });
        }

        return $query
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->where('pvu.merchant_id', $merchantId)
            ->whereIn('pv.id', $variantIds)
            ->where('pvu.is_active', true)
            ->where('u.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('u.deleted_at')
            ->orderByDesc('pvu.is_base')
            ->orderBy('conversion_value')
            ->get($selects)
            ->groupBy('product_variant_id')
            ->map(fn (Collection $items) => $items->map(fn ($u) => [
                'unit_id' => (int) $u->unit_id,
                'unit_name' => $u->unit_name,
                'unit_code' => $u->unit_code,
                'conversion_value' => (float) $u->conversion_value > 0 ? (float) $u->conversion_value : 1.0,
                'is_base' => (bool) $u->is_base,
                'barcode' => $hasBarcode ? ($u->barcode ?? null) : null,
                'cost' => $includeCost ? round((float) ($u->cost ?? 0), 2) : null,
            ])->values()->all());
    }

    private function findVariantIdByCode(int $merchantId, string $code): ?int
    {
        $likeOp = $this->likeOperator();
        $escaped = $this->escapeLike($code);

        $bySku = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->whereNull('pv.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereRaw("pv.sku {$likeOp} ? ESCAPE '\\'", [$escaped])
            ->value('pv.id');

        if ($bySku) {
            return (int) $bySku;
        }

        if ($this->columnExists('product_variant_units', 'barcode')) {
            $byBarcode = DB::table('product_variant_units as pvu')
                ->join('product_variants as pv', 'pv.id', '=', 'pvu.product_variant_id')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('pvu.merchant_id', $merchantId)
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
                ->where('p.track_stock', true)
                ->whereNull('pvu.deleted_at')
                ->whereNull('pv.deleted_at')
                ->whereNull('p.deleted_at')
                ->whereRaw("pvu.barcode {$likeOp} ? ESCAPE '\\'", [$escaped])
                ->value('pv.id');

            if ($byBarcode) {
                return (int) $byBarcode;
            }
        }

        return null;
    }

    private function resolveMasterBaseCost(int $merchantId, int $variantId): float
    {
        $baseCost = DB::table('product_variant_units')
            ->where('merchant_id', $merchantId)
            ->where('product_variant_id', $variantId)
            ->where('is_base', true)
            ->whereNull('deleted_at')
            ->value('cost');

        if ($baseCost !== null && (float) $baseCost > 0) {
            return round((float) $baseCost, 4);
        }

        return 0.0;
    }

    private function sanitizeScopeFilters(?array $filters): ?array
    {
        if (! is_array($filters)) {
            return null;
        }

        $clean = [];
        if (! empty($filters['category_ids'])) {
            $clean['category_ids'] = array_values(array_unique(array_map('intval', (array) $filters['category_ids'])));
        }
        if (! empty($filters['product_types'])) {
            $clean['product_types'] = array_values(array_unique(array_intersect(
                ['product', 'raw_material', 'semi_finished'],
                array_map('strval', (array) $filters['product_types'])
            )));
        }
        if (! empty($filters['product_variant_ids'])) {
            $clean['product_variant_ids'] = array_values(array_unique(array_map('intval', (array) $filters['product_variant_ids'])));
        }
        $clean['include_zero_stock'] = filter_var($filters['include_zero_stock'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $clean['include_unstocked_catalog'] = filter_var($filters['include_unstocked_catalog'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $clean;
    }

    private function loadBranchesByWarehouseIds(int $merchantId, array $warehouseIds): Collection
    {
        if ($warehouseIds === []) {
            return collect();
        }

        $hasCode = $this->columnExists('branches', 'code');
        $hasPrimary = $this->columnExists('branch_warehouses', 'is_primary');

        $selects = ['bw.warehouse_id', 'b.id', 'b.name'];
        if ($hasCode) {
            $selects[] = 'b.code';
        }
        if ($hasPrimary) {
            $selects[] = 'bw.is_primary';
        }

        $query = DB::table('branch_warehouses as bw')
            ->join('branches as b', 'b.id', '=', 'bw.branch_id')
            ->where('bw.merchant_id', $merchantId)
            ->where('bw.is_active', true)
            ->where('b.merchant_id', $merchantId)
            ->whereNull('b.deleted_at')
            ->whereIn('bw.warehouse_id', $warehouseIds);

        if ($hasPrimary) {
            $query->orderByDesc('bw.is_primary');
        }

        return $query
            ->orderBy('b.name')
            ->get($selects)
            ->groupBy('warehouse_id')
            ->map(fn (Collection $items) => $items->map(fn ($b) => [
                'id' => (int) $b->id,
                'name' => $b->name,
                'code' => $hasCode ? (string) ($b->code ?? '') : '',
                'is_primary' => $hasPrimary ? (bool) $b->is_primary : false,
            ])->values()->all());
    }

    private function resolveWarehouseRole(array $branches, string $warehouseType = 'storage'): string
    {
        if ($branches === [] || $warehouseType === 'distribution_center') {
            return 'distribution_center';
        }

        foreach ($branches as $branch) {
            if (! empty($branch['is_primary'])) {
                return 'pos_primary';
            }
        }

        return 'backroom';
    }

    private function lockOpname(int $id, int $merchantId): StockOpname
    {
        return $this->model->newQuery()
            ->where('merchant_id', $merchantId)
            ->lockForUpdate()
            ->findOrFail($id);
    }

    private function assertWarehouse(int|string $warehouseId, int $merchantId): void
    {
        $exists = DB::table('warehouses')
            ->where('id', $warehouseId)
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages(['warehouse_id' => 'Lokasi stok tidak aktif atau bukan bagian dari merchant ini.']);
        }

        $this->assertCanAccessWarehouse($merchantId, (int) $warehouseId);
    }

    private function assertAssignee(mixed $assigneeId, int $merchantId): void
    {
        if ($assigneeId === null || $assigneeId === '') {
            return;
        }
        if (! $this->tableExists('users')) {
            return;
        }

        $exists = DB::table('users')
            ->where('id', (int) $assigneeId)
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages(['assigned_to' => 'Petugas hitung tidak ditemukan pada merchant ini.']);
        }
    }

    private function assertCanAccessBranch(int $merchantId, int $branchId): void
    {
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        if ($accessibleBranchIds === null) {
            return;
        }
        abort_unless(in_array($branchId, $accessibleBranchIds, true), 403, 'Anda tidak memiliki akses ke cabang ini.');
    }

    private function assertCanAccessWarehouse(int $merchantId, int $warehouseId): void
    {
        $accessibleBranchIds = $this->accessibleBranchIds($merchantId);
        if ($accessibleBranchIds === null) {
            return;
        }

        if ($accessibleBranchIds === []) {
            abort(403, 'Anda tidak memiliki akses ke lokasi stok ini.');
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

        abort_unless($allowed, 403, 'Anda tidak memiliki akses ke lokasi stok ini.');
    }

    private function accessibleBranchIds(int $merchantId): ?array
    {
        $user = auth()->guard('merchant')->user() ?? auth()->user();
        if (! $user) {
            return null;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
            return null;
        }

        if ((bool) ($user->is_all_branches ?? false)) {
            return null;
        }

        if (! $this->tableExists('user_branches')) {
            return [];
        }

        return DB::table('user_branches')
            ->where('merchant_id', $merchantId)
            ->where('user_id', $user->id)
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function canViewCost(): bool
    {
        $user = auth()->guard('merchant')->user() ?? auth()->user();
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

    private function canApproveOpname(): bool
    {
        $user = auth()->guard('merchant')->user() ?? auth()->user();
        if (! $user) {
            return false;
        }

        if (method_exists($user, 'hasRole') && $user->hasRole('owner')) {
            return true;
        }

        if (method_exists($user, 'can') && $user->can('inventory.opname.approve')) {
            return true;
        }

        return false;
    }

    /** @return array{0:int,1:int} */
    private function expiryThresholds(): array
    {
        $metadata = MerchantContext::get()?->metadata ?? [];
        $critical = max(1, (int) data_get($metadata, 'inventory.expiry_critical_days', 30));
        $warning = max($critical, (int) data_get($metadata, 'inventory.expiry_warning_days', 90));

        return [$critical, $warning];
    }

    private function resolveEffectiveMutatedAt(string $opnameDate): Carbon
    {
        $tz = $this->resolveMerchantTimezone();
        $docDate = Carbon::parse($opnameDate)->toDateString();
        $todayLocal = now($tz)->toDateString();

        if ($docDate === $todayLocal) {
            return now();
        }

        return Carbon::createFromFormat('Y-m-d', $docDate, $tz)->endOfDay()->utc();
    }

    private function resolveMerchantTimezone(): string
    {
        $tz = MerchantContext::get()?->timezone;
        if (is_string($tz) && $tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
            return $tz;
        }

        return 'Asia/Jakarta';
    }

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }

    private function tableExists(string $table): bool
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            return true;
        }

        $key = "{$driver}:{$table}";
        if (! array_key_exists($key, self::$tableExistsCache)) {
            self::$tableExistsCache[$key] = Schema::hasTable($table);
        }

        return self::$tableExistsCache[$key];
    }

    private function columnExists(string $table, string $column): bool
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            return true;
        }

        $key = "{$driver}:{$table}.{$column}";
        if (! array_key_exists($key, self::$columnExistsCache)) {
            self::$columnExistsCache[$key] = $this->tableExists($table) && Schema::hasColumn($table, $column);
        }

        return self::$columnExistsCache[$key];
    }

    private function hasBatchTables(): bool
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            return true;
        }

        return $this->tableExists('stock_batches') && $this->tableExists('stock_mutation_batches');
    }

    private function likeOperator(): string
    {
        return DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function csvSafe(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
