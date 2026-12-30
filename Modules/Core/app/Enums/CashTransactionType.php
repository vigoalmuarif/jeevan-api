<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum CashTransactionType: string
{
    case CashIn = 'cash_in';
    case CashOut = 'cash_out';
    case TransferIn = 'transfer_in';
    case TransferOut = 'transfer_out';
    case PurchasePayment = 'purchase_payment';
    case PurchaseRefund = 'purchase_refund';
    case SalesSettlement = 'sales_settlement';
    case VoidReversal = 'void_reversal';

    public function label(): string
    {
        return match ($this) {
            self::CashIn => 'Kas Masuk',
            self::CashOut => 'Kas Keluar',
            self::TransferIn => 'Transfer Masuk',
            self::TransferOut => 'Transfer Keluar',
            self::PurchasePayment => 'Pembayaran Pembelian',
            self::PurchaseRefund => 'Refund Retur Pembelian',
            self::SalesSettlement => 'Setoran Penjualan / Shift',
            self::VoidReversal => 'Pembalikan (Void)',
        };
    }

    public function isSystemManaged(): bool
    {
        return in_array($this, [
            self::PurchasePayment,
            self::PurchaseRefund,
            self::VoidReversal,
        ], true);
    }
}
