<?php

declare(strict_types=1);

namespace Modules\Dashboard\Support;

use Illuminate\Support\Carbon;

final readonly class DashboardPeriod
{
    public function __construct(
        public string $preset,
        public string $dateFrom,
        public string $dateTo,
        public string $previousDateFrom,
        public string $previousDateTo,
        public string $timezone,
        public string $granularity,
        public Carbon $startUtc,
        public Carbon $endUtc,
        public Carbon $prevStartUtc,
        public Carbon $prevEndUtc,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public static function resolve(array $filters, string $timezone, string $defaultPreset = '7d'): self
    {
        $tz = self::sanitizeTimezone($timezone);
        $preset = (string) ($filters['preset'] ?? $defaultPreset);
        $today = Carbon::now($tz)->startOfDay();

        switch ($preset) {
            case 'today':
                $startLocal = $today->copy();
                $endLocal = $today->copy()->endOfDay();
                break;

            case '30d':
                $startLocal = $today->copy()->subDays(29);
                $endLocal = $today->copy()->endOfDay();
                break;

            case 'this_month':
                $startLocal = $today->copy()->startOfMonth();
                $endLocal = $today->copy()->endOfDay();
                break;

            case 'custom':
                $fromStr = (string) ($filters['date_from'] ?? $today->toDateString());
                $toStr = (string) ($filters['date_to'] ?? $today->toDateString());
                $startLocal = Carbon::parse($fromStr, $tz)->startOfDay();
                $endLocal = Carbon::parse($toStr, $tz)->endOfDay();
                if ($endLocal->lt($startLocal)) {
                    $endLocal = $startLocal->copy()->endOfDay();
                }
                break;

            case '7d':
            default:
                $preset = '7d';
                $startLocal = $today->copy()->subDays(6);
                $endLocal = $today->copy()->endOfDay();
                break;
        }

        $spanDays = (int) $startLocal->copy()->startOfDay()->diffInDays($endLocal->copy()->startOfDay()) + 1;
        $granularity = $spanDays === 1 ? 'hour' : 'day';

        $prevEndLocal = $startLocal->copy()->subDay()->endOfDay();
        $prevStartLocal = $prevEndLocal->copy()->startOfDay()->subDays($spanDays - 1);

        return new self(
            preset: $preset,
            dateFrom: $startLocal->toDateString(),
            dateTo: $endLocal->toDateString(),
            previousDateFrom: $prevStartLocal->toDateString(),
            previousDateTo: $prevEndLocal->toDateString(),
            timezone: $tz,
            granularity: $granularity,
            startUtc: $startLocal->copy()->utc(),
            endUtc: $endLocal->copy()->utc(),
            prevStartUtc: $prevStartLocal->copy()->utc(),
            prevEndUtc: $prevEndLocal->copy()->utc(),
        );
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'preset' => $this->preset,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
            'previous_date_from' => $this->previousDateFrom,
            'previous_date_to' => $this->previousDateTo,
            'timezone' => $this->timezone,
            'granularity' => $this->granularity,
        ];
    }

    /**
     * Daftar bucket terurut untuk gap-filling grafik tren (tanpa lubang hari/jam).
     *
     * @return array<int, array{key: string, label: string}>
     */
    public function buckets(): array
    {
        if ($this->granularity === 'hour') {
            $buckets = [];
            for ($h = 0; $h < 24; $h++) {
                $padded = str_pad((string) $h, 2, '0', STR_PAD_LEFT);
                $buckets[] = [
                    'key' => $padded,
                    'label' => $padded.':00',
                ];
            }

            return $buckets;
        }

        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $cursor = Carbon::parse($this->dateFrom, $this->timezone)->startOfDay();
        $end = Carbon::parse($this->dateTo, $this->timezone)->startOfDay();

        $buckets = [];
        while ($cursor->lte($end)) {
            $buckets[] = [
                'key' => $cursor->toDateString(),
                'label' => $cursor->day.' '.($months[$cursor->month - 1] ?? $cursor->format('M')),
            ];
            $cursor->addDay();
        }

        return $buckets;
    }

    public function bucketKeyForTimestamp(string|\DateTimeInterface $timestamp): string
    {
        $local = Carbon::parse($timestamp)->setTimezone($this->timezone);

        return $this->granularity === 'hour'
            ? $local->format('H')
            : $local->toDateString();
    }

    public static function deltaPct(float $current, float $previous): ?float
    {
        if (abs($previous) < 0.0001) {
            return abs($current) < 0.0001 ? 0.0 : null;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }

    private static function sanitizeTimezone(string $timezone): string
    {
        $trimmed = trim($timezone);
        if ($trimmed === '') {
            return 'Asia/Jakarta';
        }

        try {
            new \DateTimeZone($trimmed);

            return $trimmed;
        } catch (\Throwable) {
            return 'Asia/Jakarta';
        }
    }
}
