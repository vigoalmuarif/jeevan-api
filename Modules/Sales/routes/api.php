<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Sales\Http\Controllers\CashierShiftController;
use Modules\Sales\Http\Controllers\KitchenDisplayController;
use Modules\Sales\Http\Controllers\KitchenVoidReportController;
use Modules\Sales\Http\Controllers\PosCatalogController;
use Modules\Sales\Http\Controllers\PosCustomerDisplayController;
use Modules\Sales\Http\Controllers\PosDeviceController;
use Modules\Sales\Http\Controllers\PosPinController;
use Modules\Sales\Http\Controllers\PosSettingsController;
use Modules\Sales\Http\Controllers\PricingEvaluateController;
use Modules\Sales\Http\Controllers\PromotionController;
use Modules\Sales\Http\Controllers\PublicCustomerDisplayController;
use Modules\Sales\Http\Controllers\PublicQrOrderController;
use Modules\Sales\Http\Controllers\QrOrderController;
use Modules\Sales\Http\Controllers\SalesDiscountController;
use Modules\Sales\Http\Controllers\SalesReportController;
use Modules\Sales\Http\Controllers\SalesReturnController;
use Modules\Sales\Http\Controllers\SalesTransactionController;
use Modules\Sales\Http\Controllers\TableManagementController;
use Modules\Sales\Http\Controllers\TableReservationController;
use Modules\Sales\Http\Controllers\TableWaitlistController;
use Modules\Sales\Http\Controllers\VoucherController;

Route::middleware([
    'resolve.merchant',
    'merchant.active',
    'auth:merchant',
    'module:sales',
])->prefix('sales')->name('sales.')->group(function () {
    // POS Device Management & Activation (Kuota max_pos_devices + Add-on extra_pos_device)
    Route::prefix('pos/devices')->group(function () {
        Route::get('current', [PosDeviceController::class, 'current'])
            ->middleware('role_or_permission:owner|sales.pos.access|sales.device.view|sales.device.manage');
        Route::post('activate', [PosDeviceController::class, 'activate'])
            ->middleware(['role_or_permission:owner|sales.pos.access|sales.device.manage', 'throttle:5,1']);
        Route::post('quick-register', [PosDeviceController::class, 'quickRegister'])
            ->middleware(['role_or_permission:owner|sales.device.manage', 'throttle:10,1']);
        Route::post('deactivate-current', [PosDeviceController::class, 'deactivateCurrent'])
            ->middleware('role_or_permission:owner|sales.pos.access|sales.device.manage');
        Route::get('/', [PosDeviceController::class, 'index'])
            ->middleware('role_or_permission:owner|sales.device.view|sales.device.manage');
        Route::post('/', [PosDeviceController::class, 'store'])
            ->middleware('role_or_permission:owner|sales.device.manage');
        Route::get('{device}', [PosDeviceController::class, 'show'])
            ->whereNumber('device')
            ->middleware('role_or_permission:owner|sales.device.view|sales.device.manage');
        Route::patch('{device}', [PosDeviceController::class, 'update'])
            ->whereNumber('device')
            ->middleware('role_or_permission:owner|sales.device.manage');
        Route::post('{device}/pairing-code', [PosDeviceController::class, 'regeneratePairingCode'])
            ->whereNumber('device')
            ->middleware('role_or_permission:owner|sales.device.manage');
        Route::post('{device}/unbind', [PosDeviceController::class, 'unbind'])
            ->whereNumber('device')
            ->middleware('role_or_permission:owner|sales.device.manage');
        Route::post('{device}/suspend', [PosDeviceController::class, 'suspend'])
            ->whereNumber('device')
            ->middleware('role_or_permission:owner|sales.device.manage');
        Route::post('{device}/resume', [PosDeviceController::class, 'resume'])
            ->whereNumber('device')
            ->middleware('role_or_permission:owner|sales.device.manage');
        Route::post('{device}/revoke', [PosDeviceController::class, 'revoke'])
            ->whereNumber('device')
            ->middleware('role_or_permission:owner|sales.device.manage');
        Route::post('{device}/customer-display/unbind', [PosDeviceController::class, 'unbindCustomerDisplay'])
            ->whereNumber('device')
            ->middleware('role_or_permission:owner|sales.device.manage');
    });

    // Customer Facing Display (CFD) — 1-to-1 Companion Pairing ke PosDevice aktif
    Route::prefix('pos/customer-display')->middleware('pos.device.registered')->group(function () {
        Route::get('status', [PosCustomerDisplayController::class, 'status'])
            ->middleware('role_or_permission:owner|sales.pos.access|sales.device.view|sales.device.manage');
        Route::post('pairing-code', [PosCustomerDisplayController::class, 'generatePairingCode'])
            ->middleware(['role_or_permission:owner|sales.pos.access|sales.device.manage', 'throttle:10,1']);
        Route::post('push', [PosCustomerDisplayController::class, 'push'])
            ->middleware(['role_or_permission:owner|sales.pos.access', 'throttle:180,1']);
        Route::post('unbind', [PosCustomerDisplayController::class, 'unbind'])
            ->middleware('role_or_permission:owner|sales.pos.access|sales.device.manage');
    });

    // POS Catalog & Options
    Route::get('pos/options', [PosCatalogController::class, 'options'])
        ->middleware('role_or_permission:owner|sales.pos.access|sales.view|sales.shift.manage|sales.device.view|sales.device.manage');
    Route::get('pos/catalog', [PosCatalogController::class, 'catalog'])
        ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
    Route::get('pos/stocks', [PosCatalogController::class, 'stocks'])
        ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
    Route::get('pos/customers', [PosCatalogController::class, 'customers'])
        ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
    Route::post('pos/resolve-price', [PosCatalogController::class, 'resolvePrice'])
        ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
    Route::post('pos/resolve-prices', [PosCatalogController::class, 'resolvePrices'])
        ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
    Route::get('pos/sold-out', [PosCatalogController::class, 'soldOutMenu'])
        ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.kds.access');
    Route::post('pos/sold-out/toggle', [PosCatalogController::class, 'toggleSoldOut'])
        ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.kds.access');

    // POS Branch Settings (Per-Branch Multi-Industry Capabilities Override)
    Route::put('pos/settings/{branch}', [PosSettingsController::class, 'update'])
        ->whereNumber('branch')
        ->middleware('role_or_permission:owner|sales.shift.manage');

    // Master Diskon & Pricing Pipeline Evaluation (Fase 1)
    Route::get('discounts/pos-options', [SalesDiscountController::class, 'posOptions'])
        ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.discount.manage');
    Route::get('discounts', [SalesDiscountController::class, 'index'])
        ->middleware('role_or_permission:owner|sales.discount.manage|sales.view|sales.pos.access');
    Route::post('discounts', [SalesDiscountController::class, 'store'])
        ->middleware('role_or_permission:owner|sales.discount.manage');
    Route::get('discounts/{discount}', [SalesDiscountController::class, 'show'])
        ->whereNumber('discount')
        ->middleware('role_or_permission:owner|sales.discount.manage|sales.view');
    Route::patch('discounts/{discount}', [SalesDiscountController::class, 'update'])
        ->whereNumber('discount')
        ->middleware('role_or_permission:owner|sales.discount.manage');
    Route::delete('discounts/{discount}', [SalesDiscountController::class, 'destroy'])
        ->whereNumber('discount')
        ->middleware('role_or_permission:owner|sales.discount.manage');

    Route::post('pricing/evaluate', [PricingEvaluateController::class, 'evaluate'])
        ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);

    // Promo Engine Otomatis (Fase 2)
    Route::get('promotions/options', [PromotionController::class, 'options'])
        ->middleware('role_or_permission:owner|sales.promotion.view|sales.promotion.manage|sales.voucher.view|sales.voucher.manage');
    Route::get('promotions/targets/search', [PromotionController::class, 'searchTargets'])
        ->middleware('role_or_permission:owner|sales.promotion.view|sales.promotion.manage|sales.voucher.view|sales.voucher.manage');
    Route::get('promotions', [PromotionController::class, 'index'])
        ->middleware('role_or_permission:owner|sales.promotion.view|sales.promotion.manage|sales.view');
    Route::post('promotions', [PromotionController::class, 'store'])
        ->middleware('role_or_permission:owner|sales.promotion.manage');
    Route::get('promotions/{promotion}', [PromotionController::class, 'show'])
        ->whereNumber('promotion')
        ->middleware('role_or_permission:owner|sales.promotion.view|sales.promotion.manage');
    Route::patch('promotions/{promotion}', [PromotionController::class, 'update'])
        ->whereNumber('promotion')
        ->middleware('role_or_permission:owner|sales.promotion.manage');
    Route::delete('promotions/{promotion}', [PromotionController::class, 'destroy'])
        ->whereNumber('promotion')
        ->middleware('role_or_permission:owner|sales.promotion.manage');

    // Voucher / Kupon (Fase 3)
    Route::get('vouchers', [VoucherController::class, 'index'])
        ->middleware('role_or_permission:owner|sales.voucher.view|sales.voucher.manage|sales.view');
    Route::post('vouchers', [VoucherController::class, 'store'])
        ->middleware('role_or_permission:owner|sales.voucher.manage');
    Route::get('vouchers/{voucher}', [VoucherController::class, 'show'])
        ->whereNumber('voucher')
        ->middleware('role_or_permission:owner|sales.voucher.view|sales.voucher.manage');
    Route::patch('vouchers/{voucher}', [VoucherController::class, 'update'])
        ->whereNumber('voucher')
        ->middleware('role_or_permission:owner|sales.voucher.manage');
    Route::delete('vouchers/{voucher}', [VoucherController::class, 'destroy'])
        ->whereNumber('voucher')
        ->middleware('role_or_permission:owner|sales.voucher.manage');
    Route::get('vouchers/{voucher}/codes', [VoucherController::class, 'codes'])
        ->whereNumber('voucher')
        ->middleware('role_or_permission:owner|sales.voucher.view|sales.voucher.manage');
    Route::post('vouchers/{voucher}/codes/generate', [VoucherController::class, 'generateCodes'])
        ->whereNumber('voucher')
        ->middleware('role_or_permission:owner|sales.voucher.manage');
    Route::patch('vouchers/{voucher}/codes/{code}/void', [VoucherController::class, 'voidCode'])
        ->whereNumber(['voucher', 'code'])
        ->middleware('role_or_permission:owner|sales.voucher.manage');
    Route::get('vouchers/{voucher}/codes/export', [VoucherController::class, 'exportCodes'])
        ->whereNumber('voucher')
        ->middleware('role_or_permission:owner|sales.voucher.view|sales.voucher.manage');

    // POS Security PIN (Per-User Cashier Lock)
    Route::put('pos/pin', [PosPinController::class, 'update'])
        ->middleware('role_or_permission:owner|sales.pos.access');
    Route::post('pos/pin/lock', [PosPinController::class, 'lock'])
        ->middleware('role_or_permission:owner|sales.pos.access');
    Route::post('pos/pin/verify', [PosPinController::class, 'verify'])
        ->middleware(['role_or_permission:owner|sales.pos.access', 'throttle:5,1']);
    Route::post('pos/pin/unlock-with-password', [PosPinController::class, 'unlockWithPassword'])
        ->middleware(['role_or_permission:owner|sales.pos.access', 'throttle:5,1']);

    // Cashier Shifts
    Route::get('shifts/active', [CashierShiftController::class, 'active'])
        ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
    Route::get('shifts', [CashierShiftController::class, 'index'])
        ->middleware('role_or_permission:owner|sales.shift.manage|sales.view');
    Route::post('shifts/open', [CashierShiftController::class, 'open'])
        ->middleware(['role_or_permission:owner|sales.pos.access|sales.shift.manage', 'pos.device.registered', 'pos.pin.unlocked']);
    Route::get('shifts/{shift}', [CashierShiftController::class, 'show'])
        ->whereNumber('shift')
        ->middleware('role_or_permission:owner|sales.shift.manage|sales.view');
    Route::post('shifts/{shift}/movements', [CashierShiftController::class, 'addMovement'])
        ->whereNumber('shift')
        ->middleware(['role_or_permission:owner|sales.pos.access|sales.shift.manage', 'pos.device.registered:allow_shift_manager', 'pos.pin.unlocked']);
    Route::post('shifts/{shift}/close', [CashierShiftController::class, 'close'])
        ->whereNumber('shift')
        ->middleware(['role_or_permission:owner|sales.pos.access|sales.shift.manage', 'pos.device.registered:allow_shift_manager', 'pos.pin.unlocked']);

    // Sales Transactions (Checkout, Hold, History, Void)
    Route::get('transactions/held', [SalesTransactionController::class, 'held'])
        ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
    Route::get('transactions', [SalesTransactionController::class, 'index'])
        ->middleware('role_or_permission:owner|sales.view|sales.pos.access');
    Route::post('transactions', [SalesTransactionController::class, 'store'])
        ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
    Route::get('transactions/{transaction}', [SalesTransactionController::class, 'show'])
        ->whereNumber('transaction')
        ->middleware('role_or_permission:owner|sales.view|sales.pos.access');
    Route::post('transactions/{transaction}/complete', [SalesTransactionController::class, 'completeHeld'])
        ->whereNumber('transaction')
        ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
    Route::delete('transactions/{transaction}', [SalesTransactionController::class, 'destroyHeld'])
        ->whereNumber('transaction')
        ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
    Route::post('transactions/{transaction}/void', [SalesTransactionController::class, 'void'])
        ->whereNumber('transaction')
        ->middleware('role_or_permission:owner|sales.void');

    // Sales Returns (Retur Penjualan & Refund)
    Route::get('returns/returnable-transactions', [SalesReturnController::class, 'returnableTransactions'])
        ->middleware('role_or_permission:owner|sales.view|sales.pos.access');
    Route::get('returns/exchange-products', [SalesReturnController::class, 'exchangeProducts'])
        ->middleware('role_or_permission:owner|sales.view|sales.pos.access|sales.void');
    Route::get('returns', [SalesReturnController::class, 'index'])
        ->middleware('role_or_permission:owner|sales.view|sales.pos.access');
    Route::post('returns', [SalesReturnController::class, 'store'])
        ->middleware('role_or_permission:owner|sales.pos.access|sales.void');
    Route::get('returns/{salesReturn}', [SalesReturnController::class, 'show'])
        ->whereNumber('salesReturn')
        ->middleware('role_or_permission:owner|sales.view|sales.pos.access');
    Route::post('returns/{salesReturn}/void', [SalesReturnController::class, 'void'])
        ->whereNumber('salesReturn')
        ->middleware('role_or_permission:owner|sales.void');

    // Table Management & Open Bill (Gated by business module: table_management)
    Route::middleware('module:table_management')->group(function () {
        Route::get('tables', [TableManagementController::class, 'index'])
            ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.view');
        Route::post('table-areas', [TableManagementController::class, 'storeArea'])
            ->middleware('role_or_permission:owner|sales.shift.manage');
        Route::patch('table-areas/{area}', [TableManagementController::class, 'updateArea'])
            ->whereNumber('area')
            ->middleware('role_or_permission:owner|sales.shift.manage');
        Route::delete('table-areas/{area}', [TableManagementController::class, 'destroyArea'])
            ->whereNumber('area')
            ->middleware('role_or_permission:owner|sales.shift.manage');
        Route::post('tables', [TableManagementController::class, 'storeTable'])
            ->middleware('role_or_permission:owner|sales.shift.manage');
        Route::patch('tables/{table}', [TableManagementController::class, 'updateTable'])
            ->whereNumber('table')
            ->middleware('role_or_permission:owner|sales.shift.manage');
        Route::patch('tables/{table}/status', [TableManagementController::class, 'updateStatus'])
            ->whereNumber('table')
            ->middleware(['role_or_permission:owner|sales.pos.access|sales.shift.manage', 'pos.device.registered', 'pos.pin.unlocked']);
        Route::delete('tables/{table}', [TableManagementController::class, 'destroyTable'])
            ->whereNumber('table')
            ->middleware('role_or_permission:owner|sales.shift.manage');
        Route::post('tables/{table}/order', [TableManagementController::class, 'saveOrder'])
            ->whereNumber('table')
            ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
        Route::post('tables/{table}/fire-course', [TableManagementController::class, 'fireCourse'])
            ->whereNumber('table')
            ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
        Route::post('tables/{table}/move', [TableManagementController::class, 'moveTable'])
            ->whereNumber('table')
            ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
        Route::post('tables/{table}/merge', [TableManagementController::class, 'mergeTables'])
            ->whereNumber('table')
            ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);
        Route::post('tables/{table}/split', [TableManagementController::class, 'splitBill'])
            ->whereNumber('table')
            ->middleware(['role_or_permission:owner|sales.pos.access', 'pos.device.registered', 'pos.pin.unlocked']);

        // QR Table Ordering — Staff Management & Order Approval
        Route::get('tables/{table}/qr', [QrOrderController::class, 'showTableQr'])
            ->whereNumber('table')
            ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.view');
        Route::post('tables/{table}/qr/regenerate', [QrOrderController::class, 'regenerateTableQr'])
            ->whereNumber('table')
            ->middleware('role_or_permission:owner|sales.shift.manage');
        Route::patch('tables/{table}/qr/toggle', [QrOrderController::class, 'toggleTableQr'])
            ->whereNumber('table')
            ->middleware('role_or_permission:owner|sales.shift.manage');

        Route::prefix('qr-orders')->group(function () {
            Route::get('/', [QrOrderController::class, 'index'])
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.view');
            Route::post('{qrOrder}/approve', [QrOrderController::class, 'approve'])
                ->whereNumber('qrOrder')
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
            Route::post('{qrOrder}/reject', [QrOrderController::class, 'reject'])
                ->whereNumber('qrOrder')
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
        });

        // Table Reservations & Waiting List
        Route::prefix('reservations')->group(function () {
            Route::get('/', [TableReservationController::class, 'index'])
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.view');
            Route::post('/', [TableReservationController::class, 'store'])
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
            Route::patch('{reservation}', [TableReservationController::class, 'update'])
                ->whereNumber('reservation')
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
            Route::patch('{reservation}/status', [TableReservationController::class, 'updateStatus'])
                ->whereNumber('reservation')
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
            Route::post('{reservation}/check-in', [TableReservationController::class, 'checkIn'])
                ->whereNumber('reservation')
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
        });

        Route::prefix('waitlists')->group(function () {
            Route::get('/', [TableWaitlistController::class, 'index'])
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.view');
            Route::post('/', [TableWaitlistController::class, 'store'])
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
            Route::patch('{waitlist}', [TableWaitlistController::class, 'update'])
                ->whereNumber('waitlist')
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
            Route::patch('{waitlist}/status', [TableWaitlistController::class, 'updateStatus'])
                ->whereNumber('waitlist')
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
            Route::post('{waitlist}/seat', [TableWaitlistController::class, 'seat'])
                ->whereNumber('waitlist')
                ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
        });
    });

    // Sales Core Reports (Ringkasan Penjualan, Produk/Kategori, Metode Pembayaran & Channel, Pajak)
    Route::prefix('reports')->middleware('role_or_permission:owner|sales.view|sales.report')->group(function () {
        Route::get('options', [SalesReportController::class, 'options']);
        Route::get('summary', [SalesReportController::class, 'summary']);
        Route::get('summary/export', [SalesReportController::class, 'exportSummary']);
        Route::get('items', [SalesReportController::class, 'items']);
        Route::get('items/export', [SalesReportController::class, 'exportItems']);
        Route::get('payments', [SalesReportController::class, 'payments']);
        Route::get('payments/export', [SalesReportController::class, 'exportPayments']);
        Route::get('taxes', [SalesReportController::class, 'taxes']);
        Route::get('taxes/export', [SalesReportController::class, 'exportTaxes']);
        Route::get('discounts', [SalesReportController::class, 'discounts']);
        Route::get('discounts/export', [SalesReportController::class, 'exportDiscounts']);
        Route::get('shifts', [SalesReportController::class, 'shifts']);
        Route::get('shifts/export', [SalesReportController::class, 'exportShifts']);
        Route::get('fnb-analytics', [SalesReportController::class, 'fnbAnalytics']);
        Route::get('fnb-analytics/export', [SalesReportController::class, 'exportFnbAnalytics']);
    });

    // Kitchen Void Audit Report (Anti-Fraud Laporan Pembatalan Item Dapur)
    Route::prefix('reports/kitchen-voids')->group(function () {
        Route::get('/', [KitchenVoidReportController::class, 'index'])
            ->middleware('role_or_permission:owner|sales.view|sales.void|sales.shift.manage');
        Route::get('options', [KitchenVoidReportController::class, 'options'])
            ->middleware('role_or_permission:owner|sales.view|sales.void|sales.shift.manage');
        Route::get('export', [KitchenVoidReportController::class, 'export'])
            ->middleware('role_or_permission:owner|sales.view|sales.void|sales.shift.manage');
    });

    // Kitchen Display System (KDS) & Incremental KOT (Gated by business module: kitchen_display)
    Route::middleware('module:kitchen_display')->prefix('kds')->group(function () {
        Route::get('stations', [KitchenDisplayController::class, 'stations'])
            ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.view');
        Route::post('stations', [KitchenDisplayController::class, 'storeStation'])
            ->middleware('role_or_permission:owner|sales.shift.manage');
        Route::patch('stations/{station}', [KitchenDisplayController::class, 'updateStation'])
            ->whereNumber('station')
            ->middleware('role_or_permission:owner|sales.shift.manage');
        Route::delete('stations/{station}', [KitchenDisplayController::class, 'destroyStation'])
            ->whereNumber('station')
            ->middleware('role_or_permission:owner|sales.shift.manage');
        Route::get('tickets', [KitchenDisplayController::class, 'tickets'])
            ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.view');
        Route::get('history', [KitchenDisplayController::class, 'history'])
            ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.view');
        Route::get('queue-board', [KitchenDisplayController::class, 'queueBoard'])
            ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage|sales.view');
        Route::patch('tickets/{ticket}/status', [KitchenDisplayController::class, 'updateTicketStatus'])
            ->whereNumber('ticket')
            ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
        Route::post('tickets/{ticket}/recall', [KitchenDisplayController::class, 'recallTicket'])
            ->whereNumber('ticket')
            ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
        Route::post('transactions/{transaction}/dispatch', [KitchenDisplayController::class, 'dispatchTransaction'])
            ->whereNumber('transaction')
            ->middleware('role_or_permission:owner|sales.pos.access|sales.shift.manage');
    });
});

// Public Guest QR Table Ordering (Tanpa auth:merchant — resolusi fail-closed ketat via opaque qr_token)
Route::prefix('public/qr/{token}')->group(function () {
    Route::get('menu', [PublicQrOrderController::class, 'menu'])
        ->middleware('throttle:60,1');
    Route::post('orders', [PublicQrOrderController::class, 'storeOrder'])
        ->middleware('throttle:10,1');
    Route::get('orders/{orderCode}', [PublicQrOrderController::class, 'orderStatus'])
        ->middleware('throttle:60,1');
});

// Public Paired Customer Facing Display (Tanpa auth:merchant — bebas konflik Single Active Session DEC-14)
Route::prefix('public/customer-display')->group(function () {
    Route::post('pair', [PublicCustomerDisplayController::class, 'pair'])
        ->middleware('throttle:10,1');
    Route::get('session', [PublicCustomerDisplayController::class, 'session'])
        ->middleware('throttle:60,1');
    Route::post('broadcasting/auth', [PublicCustomerDisplayController::class, 'broadcastAuth'])
        ->middleware('throttle:30,1');
});
