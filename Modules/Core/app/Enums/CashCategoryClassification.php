<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum CashCategoryClassification: string
{
    case OperatingExpense = 'operating_expense';
    case OtherIncome = 'other_income';
    case NonOperating = 'non_operating';

    public function label(): string
    {
        return match ($this) {
            self::OperatingExpense => 'Beban Operasional',
            self::OtherIncome => 'Pendapatan Lain-lain',
            self::NonOperating => 'Non-Operasional / Neraca',
        };
    }

    public function affectsProfitLoss(): bool
    {
        return match ($this) {
            self::OperatingExpense, self::OtherIncome => true,
            self::NonOperating => false,
        };
    }
}
