<?php

namespace Modules\Purchase\Support;

use Modules\Purchase\Exceptions\PurchaseRuleException;

/**
 * Normalisasi angka input (int / float / string dari JSON atau Form Request) menjadi
 * STRING numerik polos yang aman untuk bcmath. Float diformat tanpa notasi ilmiah
 * (mis. 1.0E-5) karena bcmath menolaknya. Validasi format akhir dilakukan PurchaseCalculator.
 */
final class Numeric
{
    public static function string(mixed $value, string $default = '0'): string
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            // 10 desimal cukup untuk semua kolom uang/kuantitas (maks. 6 desimal pada konversi).
            return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') ?: '0';
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return $default;
            }
            if (preg_match('/^-?\d+(\.\d+)?$/', $trimmed) === 1) {
                return $trimmed;
            }
            if (is_numeric($trimmed)) {
                return rtrim(rtrim(sprintf('%.10F', (float) $trimmed), '0'), '.') ?: '0';
            }

            throw new PurchaseRuleException('Nilai angka tidak valid.');
        }

        throw new PurchaseRuleException('Nilai angka tidak valid.');
    }

    public static function roundHalfUp(mixed $value, int $scale = 2): string
    {
        $scale = max(0, $scale);
        $normalized = self::string($value, '0');
        $workScale = $scale + 6;
        $half = $scale === 0 ? '0.5' : '0.'.str_repeat('0', $scale).'5';

        return bccomp($normalized, '0', $workScale) >= 0
            ? bcadd($normalized, $half, $scale)
            : bcsub($normalized, $half, $scale);
    }
}
