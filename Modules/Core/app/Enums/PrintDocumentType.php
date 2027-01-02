<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum PrintDocumentType: string
{
    // Sales & POS
    case PosReceipt = 'pos_receipt';
    case PosPrebill = 'pos_prebill';
    case PosKot = 'pos_kot';
    case PosInvoice = 'pos_invoice';
    case SalesReturn = 'sales_return';
    case ShiftReport = 'shift_report';

    // Purchase
    case PurchaseRequest = 'purchase_request';
    case PurchaseOrder = 'purchase_order';
    case GoodsReceipt = 'goods_receipt';
    case PurchaseInvoice = 'purchase_invoice';
    case PurchaseReturn = 'purchase_return';
    case PurchasePayment = 'purchase_payment';

    // Inventory
    case StockRequest = 'stock_request';
    case StockTransfer = 'stock_transfer';
    case StockOpname = 'stock_opname';
    case StockCard = 'stock_card';

    // Finance & Product
    case CashVoucher = 'cash_voucher';
    case BarcodeLabel = 'barcode_label';

    public function label(): string
    {
        return match ($this) {
            self::PosReceipt => 'Struk Penjualan POS',
            self::PosPrebill => 'Pre-Bill / Cek Tagihan',
            self::PosKot => 'Struk Dapur / KOT',
            self::PosInvoice => 'Nota Penjualan',
            self::SalesReturn => 'Nota Retur Penjualan',
            self::ShiftReport => 'Laporan Tutup Shift (Z-Report)',
            self::PurchaseRequest => 'Permintaan Pembelian (PR)',
            self::PurchaseOrder => 'Purchase Order (PO)',
            self::GoodsReceipt => 'Bukti Penerimaan Barang (GR)',
            self::PurchaseInvoice => 'Faktur Pembelian (PI)',
            self::PurchaseReturn => 'Nota Retur Pembelian',
            self::PurchasePayment => 'Bukti Pembayaran Pembelian',
            self::StockRequest => 'Permintaan Stok Cabang',
            self::StockTransfer => 'Surat Jalan / Transfer Stok',
            self::StockOpname => 'Berita Acara Stock Opname',
            self::StockCard => 'Kartu Stok',
            self::CashVoucher => 'Bukti Kas & Bank',
            self::BarcodeLabel => 'Label Barcode & Harga',
        };
    }

    public function category(): string
    {
        return match ($this) {
            self::PosReceipt,
            self::PosPrebill,
            self::PosKot,
            self::PosInvoice,
            self::SalesReturn,
            self::ShiftReport => 'sales',

            self::PurchaseRequest,
            self::PurchaseOrder,
            self::GoodsReceipt,
            self::PurchaseInvoice,
            self::PurchaseReturn,
            self::PurchasePayment => 'purchase',

            self::StockRequest,
            self::StockTransfer,
            self::StockOpname,
            self::StockCard => 'inventory',

            self::CashVoucher => 'finance',
            self::BarcodeLabel => 'product',
        };
    }

    public function defaultScopeType(): PrintScopeType
    {
        return match ($this) {
            self::GoodsReceipt,
            self::StockRequest,
            self::StockTransfer,
            self::StockOpname,
            self::StockCard => PrintScopeType::Warehouse,
            default => PrintScopeType::Branch,
        };
    }

    public function defaultPaperSize(): PrintPaperSize
    {
        return match ($this) {
            self::PosReceipt,
            self::PosPrebill,
            self::PosKot,
            self::ShiftReport => PrintPaperSize::Thermal80mm,

            self::PosInvoice,
            self::SalesReturn,
            self::CashVoucher => PrintPaperSize::A5Landscape,

            self::BarcodeLabel => PrintPaperSize::Label50x30,

            default => PrintPaperSize::A4Portrait,
        };
    }

    /**
     * @return list<PrintPaperSize>
     */
    public function allowedPaperSizes(): array
    {
        return match ($this) {
            self::PosReceipt,
            self::PosPrebill => [
                PrintPaperSize::Thermal80mm,
                PrintPaperSize::Thermal58mm,
                PrintPaperSize::A5Landscape,
                PrintPaperSize::A5Portrait,
            ],

            self::PosKot => [
                PrintPaperSize::Thermal80mm,
                PrintPaperSize::Thermal58mm,
            ],

            self::ShiftReport => [
                PrintPaperSize::Thermal80mm,
                PrintPaperSize::Thermal58mm,
                PrintPaperSize::A4Portrait,
                PrintPaperSize::A4Landscape,
            ],

            self::PosInvoice,
            self::SalesReturn,
            self::CashVoucher => [
                PrintPaperSize::A5Landscape,
                PrintPaperSize::A5Portrait,
                PrintPaperSize::A4Portrait,
                PrintPaperSize::A4Landscape,
                PrintPaperSize::Thermal80mm,
                PrintPaperSize::Thermal58mm,
            ],

            self::BarcodeLabel => [
                PrintPaperSize::Label33x15,
                PrintPaperSize::Label50x30,
                PrintPaperSize::LabelA4Grid,
            ],

            default => [
                PrintPaperSize::A4Portrait,
                PrintPaperSize::A4Landscape,
                PrintPaperSize::A5Landscape,
                PrintPaperSize::A5Portrait,
            ],
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultConfig(): array
    {
        $isPosThermal = in_array($this, [self::PosReceipt, self::PosPrebill, self::PosKot, self::ShiftReport], true);
        $isKot = $this === self::PosKot;

        return [
            'branding' => [
                'show_logo' => ! $isKot,
                'logo_url' => null,
                'header_lines' => [],
                'footer_lines' => $this === self::PosReceipt
                    ? ['Terima kasih atas kunjungan Anda!']
                    : [],
                'accent_color' => '#0f172a',
            ],
            'display' => [
                'show_branch_address' => ! $isKot,
                'show_branch_phone' => ! $isKot,
                'show_cashier' => true,
                'show_customer' => true,
                'show_sku' => ! $isPosThermal,
                'show_price' => true,
                'show_barcode_number' => true,
                'show_discount_detail' => ! $isKot,
                'show_tax_breakdown' => ! $isKot,
                'show_notes' => true,
                'show_qr' => false,
                'show_watermark' => ! $isPosThermal,
            ],
            'signatures' => match ($this) {
                self::StockTransfer => ['Disiapkan Oleh', 'Pengirim / Kurir', 'Penerima'],
                self::GoodsReceipt => ['Bagian Gudang', 'Pengirim / Supplier'],
                self::PurchaseOrder,
                self::PurchaseRequest => ['Dibuat Oleh', 'Disetujui Oleh'],
                self::StockOpname => ['Petugas Opname', 'Kepala Gudang', 'Disetujui Oleh'],
                self::CashVoucher => ['Dibuat Oleh', 'Disetujui Oleh', 'Penerima'],
                default => [],
            },
            'behavior' => [
                'auto_print' => $this === self::PosReceipt,
                'auto_print_kot' => false,
                'copies' => 1,
                'show_reprint_label' => true,
                'open_cash_drawer' => $this === self::PosReceipt,
                'auto_cut' => $isPosThermal,
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function catalog(): array
    {
        return array_map(static fn (self $case): array => [
            'value' => $case->value,
            'label' => $case->label(),
            'category' => $case->category(),
            'default_scope_type' => $case->defaultScopeType()->value,
            'default_paper_size' => $case->defaultPaperSize()->value,
            'allowed_paper_sizes' => array_map(
                static fn (PrintPaperSize $size): string => $size->value,
                $case->allowedPaperSizes(),
            ),
            'default_config' => $case->defaultConfig(),
        ], self::cases());
    }
}
