<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum PaymentMethodCategory: string
{
    case Cash = 'cash';
    case Qris = 'qris';
    case BankTransfer = 'bank_transfer';
    case DebitCard = 'debit_card';
    case CreditCard = 'credit_card';
    case Ewallet = 'ewallet';
    case Giro = 'giro';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Tunai',
            self::Qris => 'QRIS',
            self::BankTransfer => 'Transfer Bank',
            self::DebitCard => 'Kartu Debit / EDC',
            self::CreditCard => 'Kartu Kredit / EDC',
            self::Ewallet => 'E-Wallet',
            self::Giro => 'Giro / Cek',
            self::Other => 'Lainnya',
        };
    }
}
