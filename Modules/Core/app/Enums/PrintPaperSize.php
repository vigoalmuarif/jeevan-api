<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

enum PrintPaperSize: string
{
    case Thermal58mm = '58mm';
    case Thermal80mm = '80mm';
    case A5Landscape = 'a5_landscape';
    case A5Portrait = 'a5_portrait';
    case A4Portrait = 'a4_portrait';
    case A4Landscape = 'a4_landscape';
    case Label33x15 = 'label_33x15';
    case Label50x30 = 'label_50x30';
    case LabelA4Grid = 'label_a4_grid';

    public function label(): string
    {
        return match ($this) {
            self::Thermal58mm => 'Thermal 58mm',
            self::Thermal80mm => 'Thermal 80mm',
            self::A5Landscape => 'A5 Landscape',
            self::A5Portrait => 'A5 Portrait',
            self::A4Portrait => 'A4 Portrait',
            self::A4Landscape => 'A4 Landscape',
            self::Label33x15 => 'Stiker Label 33×15mm',
            self::Label50x30 => 'Stiker Label 50×30mm',
            self::LabelA4Grid => 'Label Grid A4',
        };
    }

    public function isThermal(): bool
    {
        return in_array($this, [self::Thermal58mm, self::Thermal80mm], true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * @return list<array{value: string, label: string, is_thermal: bool}>
     */
    public static function options(): array
    {
        return array_map(static fn (self $case): array => [
            'value' => $case->value,
            'label' => $case->label(),
            'is_thermal' => $case->isThermal(),
        ], self::cases());
    }
}
