<?php

namespace Modules\Inventory\Enums;

/**
 * Daftar resmi tipe mutasi stok pada buku besar `stock_mutations`.
 * Dipakai sebagai single source of truth untuk label, pengelompokan, dan filter API/UI.
 */
enum MutationType: string
{
    case OpeningStock = 'opening_stock';
    case StockAdjustment = 'stock_adjustment';
    case StockAdjustmentVoid = 'stock_adjustment_void';
    case StockOpname = 'stock_opname';

    case PurchaseReceipt = 'purchase_receipt';
    case PurchaseReceiptVoid = 'purchase_receipt_void';
    case PurchaseReturn = 'purchase_return';
    case PurchaseReturnVoid = 'purchase_return_void';

    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';
    case TransferOutVoid = 'transfer_out_void';

    case SalesOut = 'sales_out';
    case SalesVoid = 'sales_void';
    case SalesReturn = 'sales_return';
    case SalesReturnVoid = 'sales_return_void';

    case RecipeOut = 'recipe_out';
    case RecipeVoid = 'recipe_void';

    case ExpiryWriteoff = 'expiry_writeoff';

    public function label(): string
    {
        return match ($this) {
            self::OpeningStock => 'Saldo Awal',
            self::StockAdjustment => 'Penyesuaian Stok',
            self::StockAdjustmentVoid => 'Void Penyesuaian Stok',
            self::StockOpname => 'Stock Opname',
            self::PurchaseReceipt => 'Penerimaan Barang',
            self::PurchaseReceiptVoid => 'Void Penerimaan Barang',
            self::PurchaseReturn => 'Retur Pembelian',
            self::PurchaseReturnVoid => 'Void Retur Pembelian',
            self::TransferOut => 'Transfer Keluar',
            self::TransferIn => 'Transfer Masuk',
            self::TransferOutVoid => 'Batal Transfer Keluar',
            self::SalesOut => 'Penjualan POS',
            self::SalesVoid => 'Void Penjualan POS',
            self::SalesReturn => 'Retur Penjualan',
            self::SalesReturnVoid => 'Void Retur Penjualan',
            self::RecipeOut => 'Pemakaian Bahan Resep',
            self::RecipeVoid => 'Pengembalian Bahan Resep',
            self::ExpiryWriteoff => 'Pemusnahan Kedaluwarsa',
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::OpeningStock, self::StockAdjustment, self::StockAdjustmentVoid => 'Penyesuaian',
            self::StockOpname => 'Stock Opname',
            self::PurchaseReceipt, self::PurchaseReceiptVoid, self::PurchaseReturn, self::PurchaseReturnVoid => 'Pembelian',
            self::TransferOut, self::TransferIn, self::TransferOutVoid => 'Transfer',
            self::SalesOut, self::SalesVoid, self::SalesReturn, self::SalesReturnVoid => 'Penjualan',
            self::RecipeOut, self::RecipeVoid => 'Produksi / F&B',
            self::ExpiryWriteoff => 'Batch & Kedaluwarsa',
        };
    }

    /**
     * Resolusi label ramah pengguna untuk nilai mutation_type apa pun, termasuk alias historis.
     */
    public static function labelFor(string $type): string
    {
        $enum = self::tryFrom($type);
        if ($enum !== null) {
            return $enum->label();
        }

        return match ($type) {
            'pos_sale' => 'Penjualan POS',
            'adjustment_in' => 'Penyesuaian Masuk',
            'adjustment_out' => 'Penyesuaian Keluar',
            'adjustment_void' => 'Void Penyesuaian Stok',
            default => ucwords(str_replace(['_', '-'], ' ', $type)),
        };
    }

    /**
     * Daftar opsi terstruktur untuk dropdown filter API/UI.
     *
     * @return array<int, array{value: string, label: string, group: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $case) => [
                'value' => $case->value,
                'label' => $case->label(),
                'group' => $case->group(),
            ],
            self::cases()
        );
    }
}
