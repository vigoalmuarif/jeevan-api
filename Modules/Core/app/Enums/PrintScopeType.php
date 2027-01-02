<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum PrintScopeType: string
{
    case Branch = 'branch';
    case Warehouse = 'warehouse';

    public function label(): string
    {
        return match ($this) {
            self::Branch => 'Cabang',
            self::Warehouse => 'Gudang',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
