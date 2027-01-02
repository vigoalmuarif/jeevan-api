<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum PrintLayoutVariant: string
{
    case Classic = 'classic';
    case Modern = 'modern';
    case Compact = 'compact';

    public function label(): string
    {
        return match ($this) {
            self::Classic => 'Klasik (Standar)',
            self::Modern => 'Modern (Bersih)',
            self::Compact => 'Ringkas (Hemat Kertas)',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(static fn (self $case): array => [
            'value' => $case->value,
            'label' => $case->label(),
        ], self::cases());
    }
}
