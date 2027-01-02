<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\InventoryReportController;
use Modules\Inventory\Http\Controllers\InventorySettingsController;
use Modules\Inventory\Http\Controllers\StockAdjustmentController;
use Modules\Inventory\Http\Controllers\StockBatchController;
use Modules\Inventory\Http\Controllers\StockMutationController;
use Modules\Inventory\Http\Controllers\StockOpnameController;
use Modules\Inventory\Http\Controllers\StockRequestController;
use Modules\Inventory\Http\Controllers\StockTransferController;
use Modules\Inventory\Http\Controllers\WarehouseStockController;

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
    'module:inventory',
])->group(function () {
    Route::get('inventory/settings', [InventorySettingsController::class, 'show'])
        ->middleware('role_or_permission:owner|inventory.view|inventory.adjustment.approve|inventory.request.approve|inventory.transfer.approve');
    Route::put('inventory/settings', [InventorySettingsController::class, 'update'])
        ->middleware('role_or_permission:owner|core.setting.update|inventory.adjustment.approve');

    Route::get('warehouse-stocks', [WarehouseStockController::class, 'index'])
        ->middleware('role_or_permission:owner|inventory.view');
    Route::get('warehouse-stocks/options', [WarehouseStockController::class, 'options'])
        ->middleware('role_or_permission:owner|inventory.view');
    Route::get('warehouse-stocks/summary', [WarehouseStockController::class, 'summary'])
        ->middleware('role_or_permission:owner|inventory.view');
    Route::get('warehouse-stocks/consolidated', [WarehouseStockController::class, 'consolidated'])
        ->middleware('role_or_permission:owner|inventory.view');
    Route::get('warehouse-stocks/export', [WarehouseStockController::class, 'export'])
        ->middleware('role_or_permission:owner|inventory.report|inventory.view');
    Route::post('warehouse-stocks/quick-restock', [WarehouseStockController::class, 'quickRestock'])
        ->middleware('role_or_permission:owner|inventory.transfer.create');
    Route::put('warehouse-stocks/thresholds', [WarehouseStockController::class, 'upsertThreshold'])
        ->middleware('role_or_permission:owner|inventory.threshold.update');
    Route::delete('warehouse-stocks/thresholds/{threshold}', [WarehouseStockController::class, 'destroyThreshold'])
        ->whereNumber('threshold')
        ->middleware('role_or_permission:owner|inventory.threshold.update');
    Route::get('warehouse-stocks/{warehouseStock}', [WarehouseStockController::class, 'show'])
        ->whereNumber('warehouseStock')
        ->middleware('role_or_permission:owner|inventory.view');

    Route::get('stock-batches', [StockBatchController::class, 'index'])
        ->middleware('role_or_permission:owner|inventory.view');
    Route::get('stock-batches/options', [StockBatchController::class, 'options'])
        ->middleware('role_or_permission:owner|inventory.view');
    Route::get('stock-batches/export', [StockBatchController::class, 'export'])
        ->middleware('role_or_permission:owner|inventory.report|inventory.view');
    Route::get('stock-batches/{stockBatch}', [StockBatchController::class, 'show'])
        ->whereNumber('stockBatch')
        ->middleware('role_or_permission:owner|inventory.view');
    Route::post('stock-batches/{stockBatch}/write-off', [StockBatchController::class, 'writeOff'])
        ->whereNumber('stockBatch')
        ->middleware('role_or_permission:owner|inventory.adjustment.approve');

    Route::get('stock-mutations', [StockMutationController::class, 'index'])
        ->middleware('role_or_permission:owner|inventory.movement.view');
    Route::get('stock-mutations/summary', [StockMutationController::class, 'summary'])
        ->middleware('role_or_permission:owner|inventory.movement.view');
    Route::get('stock-mutations/options', [StockMutationController::class, 'options'])
        ->middleware('role_or_permission:owner|inventory.movement.view');
    Route::get('stock-mutations/variant-options', [StockMutationController::class, 'variantOptions'])
        ->middleware('role_or_permission:owner|inventory.movement.view');
    Route::get('stock-mutations/stock-card', [StockMutationController::class, 'stockCard'])
        ->middleware('role_or_permission:owner|inventory.movement.view');
    Route::get('stock-mutations/stock-card/export', [StockMutationController::class, 'exportStockCard'])
        ->middleware('role_or_permission:owner|inventory.report|inventory.movement.view');
    Route::get('stock-mutations/export', [StockMutationController::class, 'export'])
        ->middleware('role_or_permission:owner|inventory.report|inventory.movement.view');
    Route::get('stock-mutations/{stockMutation}', [StockMutationController::class, 'show'])
        ->whereNumber('stockMutation')
        ->middleware('role_or_permission:owner|inventory.movement.view');

    Route::prefix('stock-opnames')->name('stock-opnames.')->group(function () {
        Route::get('/options', [StockOpnameController::class, 'options'])
            ->middleware('role_or_permission:owner|inventory.opname.view|inventory.opname.create|inventory.opname.count');
        Route::get('/summary', [StockOpnameController::class, 'summary'])
            ->middleware('role_or_permission:owner|inventory.opname.view');
        Route::get('/product-options', [StockOpnameController::class, 'productOptions'])
            ->middleware('role_or_permission:owner|inventory.opname.view|inventory.opname.create|inventory.opname.count');
        Route::get('/', [StockOpnameController::class, 'index'])
            ->middleware('role_or_permission:owner|inventory.opname.view');
        Route::post('/', [StockOpnameController::class, 'store'])
            ->middleware('role_or_permission:owner|inventory.opname.create');
        Route::get('/{stockOpname}', [StockOpnameController::class, 'show'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.view|inventory.opname.count');
        Route::patch('/{stockOpname}', [StockOpnameController::class, 'update'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.create');
        Route::delete('/{stockOpname}', [StockOpnameController::class, 'destroy'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.create');
        Route::post('/{stockOpname}/start', [StockOpnameController::class, 'start'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.create|inventory.opname.count');
        Route::get('/{stockOpname}/items', [StockOpnameController::class, 'items'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.view|inventory.opname.count');
        Route::get('/{stockOpname}/barcode-lookup', [StockOpnameController::class, 'barcodeLookup'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.count|inventory.opname.create');
        Route::post('/{stockOpname}/items', [StockOpnameController::class, 'addItems'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.count|inventory.opname.create');
        Route::post('/{stockOpname}/counts', [StockOpnameController::class, 'saveCounts'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.count|inventory.opname.create');
        Route::post('/{stockOpname}/submit', [StockOpnameController::class, 'submit'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.count|inventory.opname.create');
        Route::get('/{stockOpname}/variance-review', [StockOpnameController::class, 'varianceReview'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.approve');
        Route::post('/{stockOpname}/recount', [StockOpnameController::class, 'recount'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.approve');
        Route::post('/{stockOpname}/post', [StockOpnameController::class, 'post'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.approve');
        Route::post('/{stockOpname}/cancel', [StockOpnameController::class, 'cancel'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.cancel|inventory.opname.approve');
        Route::get('/{stockOpname}/export-worksheet', [StockOpnameController::class, 'exportWorksheet'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.view|inventory.opname.count');
        Route::post('/{stockOpname}/import-csv', [StockOpnameController::class, 'importWorksheet'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.count|inventory.opname.create');
        Route::post('/{stockOpname}/import-worksheet', [StockOpnameController::class, 'importWorksheet'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.count|inventory.opname.create');
        Route::get('/{stockOpname}/export-variance', [StockOpnameController::class, 'exportVariance'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.view|inventory.opname.approve|inventory.report');
        Route::get('/{stockOpname}/pdf', [StockOpnameController::class, 'pdf'])
            ->whereNumber('stockOpname')
            ->middleware('role_or_permission:owner|inventory.opname.view|inventory.opname.approve');
    });

    Route::prefix('stock-adjustments')->name('stock-adjustments.')->group(function () {
        Route::get('/options', [StockAdjustmentController::class, 'options'])
            ->middleware('role_or_permission:owner|inventory.adjustment.view');
        Route::get('/summary', [StockAdjustmentController::class, 'summary'])
            ->middleware('role_or_permission:owner|inventory.adjustment.view');
        Route::get('/product-options', [StockAdjustmentController::class, 'productOptions'])
            ->middleware('role_or_permission:owner|inventory.adjustment.view|inventory.adjustment.create');
        Route::get('/warehouse-snapshot', [StockAdjustmentController::class, 'warehouseSnapshot'])
            ->middleware('role_or_permission:owner|inventory.adjustment.create|inventory.adjustment.view');
        Route::get('/export', [StockAdjustmentController::class, 'export'])
            ->middleware('role_or_permission:owner|inventory.report|inventory.adjustment.view');
        Route::get('/import/template', [StockAdjustmentController::class, 'importTemplate'])
            ->middleware('role_or_permission:owner|inventory.adjustment.create');
        Route::post('/import/preview', [StockAdjustmentController::class, 'importPreview'])
            ->middleware(['role_or_permission:owner|inventory.adjustment.create', 'throttle:15,1']);
        Route::post('/import', [StockAdjustmentController::class, 'importCommit'])
            ->middleware(['role_or_permission:owner|inventory.adjustment.create', 'throttle:15,1']);
        Route::get('/', [StockAdjustmentController::class, 'index'])
            ->middleware('role_or_permission:owner|inventory.adjustment.view');
        Route::get('/{stockAdjustment}', [StockAdjustmentController::class, 'show'])
            ->whereNumber('stockAdjustment')
            ->middleware('role_or_permission:owner|inventory.adjustment.view');
        Route::post('/', [StockAdjustmentController::class, 'store'])
            ->middleware('role_or_permission:owner|inventory.adjustment.create');
        Route::patch('/{stockAdjustment}', [StockAdjustmentController::class, 'update'])
            ->whereNumber('stockAdjustment')
            ->middleware('role_or_permission:owner|inventory.adjustment.create');
        Route::delete('/{stockAdjustment}', [StockAdjustmentController::class, 'destroy'])
            ->whereNumber('stockAdjustment')
            ->middleware('role_or_permission:owner|inventory.adjustment.create');
        Route::post('/{stockAdjustment}/post', [StockAdjustmentController::class, 'post'])
            ->whereNumber('stockAdjustment')
            ->middleware('role_or_permission:owner|inventory.adjustment.approve');
        Route::post('/{stockAdjustment}/void', [StockAdjustmentController::class, 'void'])
            ->whereNumber('stockAdjustment')
            ->middleware('role_or_permission:owner|inventory.adjustment.approve');
    });

    Route::prefix('stock-transfers')->name('stock-transfers.')->group(function () {
        Route::get('/options', [StockTransferController::class, 'options'])
            ->middleware('role_or_permission:owner|inventory.transfer.view');
        Route::get('/approved-requests', [StockTransferController::class, 'approvedRequests'])
            ->middleware('role_or_permission:owner|inventory.transfer.view|inventory.transfer.create|inventory.request.view');
        Route::get('/summary', [StockTransferController::class, 'summary'])
            ->middleware('role_or_permission:owner|inventory.transfer.view');
        Route::get('/export', [StockTransferController::class, 'export'])
            ->middleware('role_or_permission:owner|inventory.transfer.view');
        Route::get('/product-options', [StockTransferController::class, 'productOptions'])
            ->middleware('role_or_permission:owner|inventory.transfer.view|inventory.transfer.create');
        Route::get('/in-transit', [StockTransferController::class, 'inTransit'])
            ->middleware('role_or_permission:owner|inventory.transfer.view|inventory.transfer.receive');
        Route::get('/', [StockTransferController::class, 'index'])
            ->middleware('role_or_permission:owner|inventory.transfer.view');
        Route::get('/{stockTransfer}', [StockTransferController::class, 'show'])
            ->whereNumber('stockTransfer')
            ->middleware('role_or_permission:owner|inventory.transfer.view');
        Route::post('/', [StockTransferController::class, 'store'])
            ->middleware('role_or_permission:owner|inventory.transfer.create');
        Route::patch('/{stockTransfer}', [StockTransferController::class, 'update'])
            ->whereNumber('stockTransfer')
            ->middleware('role_or_permission:owner|inventory.transfer.create');
        Route::delete('/{stockTransfer}', [StockTransferController::class, 'destroy'])
            ->whereNumber('stockTransfer')
            ->middleware('role_or_permission:owner|inventory.transfer.create');
        Route::post('/{stockTransfer}/ship', [StockTransferController::class, 'ship'])
            ->whereNumber('stockTransfer')
            ->middleware('role_or_permission:owner|inventory.transfer.ship');
        Route::post('/{stockTransfer}/receive', [StockTransferController::class, 'receive'])
            ->whereNumber('stockTransfer')
            ->middleware('role_or_permission:owner|inventory.transfer.receive');
        Route::post('/{stockTransfer}/cancel', [StockTransferController::class, 'cancel'])
            ->whereNumber('stockTransfer')
            ->middleware('role_or_permission:owner|inventory.transfer.cancel');
        Route::get('/{stockTransfer}/pdf', [StockTransferController::class, 'pdf'])
            ->whereNumber('stockTransfer')
            ->middleware('role_or_permission:owner|inventory.transfer.view');
    });

    Route::prefix('stock-requests')->name('stock-requests.')->group(function () {
        Route::get('/summary', [StockRequestController::class, 'summary'])
            ->middleware('role_or_permission:owner|inventory.request.view|inventory.transfer.view|inventory.view');
        Route::get('/export', [StockRequestController::class, 'export'])
            ->middleware('role_or_permission:owner|inventory.request.view|inventory.transfer.view|inventory.view');
        Route::get('/options', [StockRequestController::class, 'options'])
            ->middleware('role_or_permission:owner|inventory.request.view|inventory.transfer.view|inventory.view');
        Route::get('/product-options', [StockRequestController::class, 'productOptions'])
            ->middleware('role_or_permission:owner|inventory.request.view|inventory.request.create|inventory.transfer.view');
        Route::get('/low-stock-suggestions', [StockRequestController::class, 'lowStockSuggestions'])
            ->middleware('role_or_permission:owner|inventory.request.view|inventory.request.create|inventory.transfer.view');
        Route::get('/', [StockRequestController::class, 'index'])
            ->middleware('role_or_permission:owner|inventory.request.view|inventory.transfer.view|inventory.view');
        Route::get('/{stockRequest}', [StockRequestController::class, 'show'])
            ->whereNumber('stockRequest')
            ->middleware('role_or_permission:owner|inventory.request.view|inventory.transfer.view|inventory.view');
        Route::post('/', [StockRequestController::class, 'store'])
            ->middleware('role_or_permission:owner|inventory.request.create|inventory.transfer.create');
        Route::patch('/{stockRequest}', [StockRequestController::class, 'update'])
            ->whereNumber('stockRequest')
            ->middleware('role_or_permission:owner|inventory.request.create|inventory.request.update|inventory.transfer.create');
        Route::delete('/{stockRequest}', [StockRequestController::class, 'destroy'])
            ->whereNumber('stockRequest')
            ->middleware('role_or_permission:owner|inventory.request.delete|inventory.transfer.delete|inventory.request.create');
        Route::post('/{stockRequest}/submit', [StockRequestController::class, 'submit'])
            ->whereNumber('stockRequest')
            ->middleware('role_or_permission:owner|inventory.request.create|inventory.request.update|inventory.transfer.create');
        Route::post('/{stockRequest}/approve', [StockRequestController::class, 'approve'])
            ->whereNumber('stockRequest')
            ->middleware('role_or_permission:owner|inventory.request.approve|inventory.transfer.approve');
        Route::post('/{stockRequest}/reject', [StockRequestController::class, 'reject'])
            ->whereNumber('stockRequest')
            ->middleware('role_or_permission:owner|inventory.request.approve|inventory.transfer.approve');
        Route::post('/{stockRequest}/cancel', [StockRequestController::class, 'cancel'])
            ->whereNumber('stockRequest')
            ->middleware('role_or_permission:owner|inventory.request.cancel|inventory.transfer.cancel|inventory.request.create');
        Route::post('/{stockRequest}/convert-to-transfer', [StockRequestController::class, 'convertToTransfer'])
            ->whereNumber('stockRequest')
            ->middleware('role_or_permission:owner|inventory.request.approve|inventory.transfer.create|inventory.transfer.ship');
        Route::post('/{stockRequest}/convert-to-purchase-request', [StockRequestController::class, 'convertToPurchaseRequest'])
            ->whereNumber('stockRequest')
            ->middleware('role_or_permission:owner|inventory.request.approve|purchase.request.create');
        Route::get('/{stockRequest}/pdf', [StockRequestController::class, 'pdf'])
            ->whereNumber('stockRequest')
            ->middleware('role_or_permission:owner|inventory.request.view|inventory.transfer.view|inventory.view');
    });

    // Inventory Reports (Valuasi Persediaan, Stok Mati & Stock Loss)
    Route::prefix('inventory/reports')->middleware('role_or_permission:owner|inventory.view|inventory.report')->group(function () {
        Route::get('valuation', [InventoryReportController::class, 'valuation']);
        Route::get('valuation/export', [InventoryReportController::class, 'exportValuation']);
    });
});
