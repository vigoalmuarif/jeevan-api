<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum DocumentSeriesType: string
{
    // Sales
    case SalesTransaction = 'sales_transaction';
    case SalesReturn = 'sales_return';
    case CashierShift = 'cashier_shift';

    // Purchase
    case PurchaseRequest = 'purchase_request';
    case PurchaseOrder = 'purchase_order';
    case GoodsReceipt = 'goods_receipt';
    case PurchaseInvoice = 'purchase_invoice';
    case PurchasePayment = 'purchase_payment';
    case PurchaseReturn = 'purchase_return';

    // Inventory
    case StockTransfer = 'stock_transfer';
    case StockAdjustment = 'stock_adjustment';
    case StockRequest = 'stock_request';
    case StockOpname = 'stock_opname';

    // Finance
    case CashTransaction = 'cash_transaction';
    case CashTransfer = 'cash_transfer';

    public function module(): string
    {
        return match ($this) {
            self::SalesTransaction, self::SalesReturn, self::CashierShift => 'sales',
            self::PurchaseRequest, self::PurchaseOrder, self::GoodsReceipt,
            self::PurchaseInvoice, self::PurchasePayment, self::PurchaseReturn => 'purchase',
            self::StockTransfer, self::StockAdjustment, self::StockRequest, self::StockOpname => 'inventory',
            self::CashTransaction, self::CashTransfer => 'finance',
        };
    }

    public function moduleLabel(): string
    {
        return match ($this->module()) {
            'sales' => 'Penjualan & POS',
            'purchase' => 'Pembelian',
            'inventory' => 'Inventori',
            'finance' => 'Kas & Bank',
            default => $this->module(),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::SalesTransaction => 'Transaksi Penjualan (POS)',
            self::SalesReturn => 'Retur Penjualan',
            self::CashierShift => 'Shift Kasir',
            self::PurchaseRequest => 'Permintaan Pembelian (PR)',
            self::PurchaseOrder => 'Pesanan Pembelian (PO)',
            self::GoodsReceipt => 'Penerimaan Barang (GR)',
            self::PurchaseInvoice => 'Faktur Pembelian (PI)',
            self::PurchasePayment => 'Pembayaran Supplier',
            self::PurchaseReturn => 'Retur Pembelian',
            self::StockTransfer => 'Transfer Stok',
            self::StockAdjustment => 'Penyesuaian Stok',
            self::StockRequest => 'Permintaan Stok',
            self::StockOpname => 'Stock Opname',
            self::CashTransaction => 'Transaksi Kas & Bank',
            self::CashTransfer => 'Transfer Antar Akun Kas',
        };
    }

    public function defaultPrefix(): string
    {
        return match ($this) {
            self::SalesTransaction => 'POS',
            self::SalesReturn => 'SRT',
            self::CashierShift => 'SHF',
            self::PurchaseRequest => 'PR',
            self::PurchaseOrder => 'PO',
            self::GoodsReceipt => 'GR',
            self::PurchaseInvoice => 'PI',
            self::PurchasePayment => 'PAY',
            self::PurchaseReturn => 'PRET',
            self::StockTransfer => 'TRF',
            self::StockAdjustment => 'ADJ',
            self::StockRequest => 'STR',
            self::StockOpname => 'OPN',
            self::CashTransaction => 'CSH',
            self::CashTransfer => 'CTRF',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }
}
