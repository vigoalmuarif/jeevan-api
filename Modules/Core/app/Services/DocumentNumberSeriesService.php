<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Abstracts\BaseService;
use Modules\Core\Enums\DocumentSeriesType;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Helpers\SchemaCache;
use Modules\Core\Models\DocumentNumberSeries;

class DocumentNumberSeriesService extends BaseService
{
    /**
     * @return EloquentCollection<int, DocumentNumberSeries>
     */
    public function list(array $filters = []): EloquentCollection
    {
        $merchantId = $this->requireMerchantId();

        // Pastikan seri standar tersedia otomatis bila merchant belum memiliki konfigurasi.
        if (! DocumentNumberSeries::query()->where('merchant_id', $merchantId)->exists()) {
            $this->seedDefaultsForMerchant($merchantId);
        }

        $query = DocumentNumberSeries::query()
            ->where('merchant_id', $merchantId);

        if (! empty($filters['module']) && in_array((string) $filters['module'], ['sales', 'purchase', 'inventory', 'finance'], true)) {
            $query->where('module', (string) $filters['module']);
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('document_type', 'like', "%{$search}%")
                    ->orWhere('prefix', 'like', "%{$search}%");
            });
        }

        return $query
            ->orderBy('module')
            ->orderBy('id')
            ->get();
    }

    public function findOrFail(int $id): DocumentNumberSeries
    {
        $merchantId = $this->requireMerchantId();

        return DocumentNumberSeries::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);
    }

    public function update(int $id, array $data): DocumentNumberSeries
    {
        $model = $this->findOrFail($id);

        if (array_key_exists('prefix', $data)) {
            $model->prefix = strtoupper(trim((string) $data['prefix']));
        }
        if (array_key_exists('separator', $data)) {
            $model->separator = (string) ($data['separator'] ?? '');
        }
        if (array_key_exists('date_format', $data)) {
            $model->date_format = (string) $data['date_format'];
        }
        if (array_key_exists('reset_period', $data)) {
            $model->reset_period = (string) $data['reset_period'];
        }
        if (array_key_exists('padding_length', $data)) {
            $model->padding_length = max(3, min(8, (int) $data['padding_length']));
        }
        if (array_key_exists('next_number', $data)) {
            $model->next_number = max(1, (int) $data['next_number']);
        }
        if (array_key_exists('is_active', $data)) {
            $model->is_active = (bool) $data['is_active'];
        }

        $model->save();

        return $model->fresh();
    }

    /**
     * Seed seluruh 13 seri penomoran dokumen standar secara idempoten.
     *
     * @return EloquentCollection<int, DocumentNumberSeries>
     */
    public function seedDefaultsForMerchant(int $merchantId): EloquentCollection
    {
        return DB::transaction(function () use ($merchantId): EloquentCollection {
            foreach (DocumentSeriesType::cases() as $case) {
                $exists = DocumentNumberSeries::query()
                    ->where('merchant_id', $merchantId)
                    ->where('document_type', $case->value)
                    ->exists();

                if ($exists) {
                    continue;
                }

                $model = new DocumentNumberSeries;
                $model->merchant_id = $merchantId;
                $model->document_type = $case->value;
                $model->module = $case->module();
                $model->name = $case->label();
                $model->prefix = $case->defaultPrefix();
                $model->separator = '-';
                $model->date_format = 'Ymd';
                $model->reset_period = 'daily';
                $model->padding_length = 6;
                $model->next_number = 1;
                $model->is_active = true;
                $model->save();
            }

            return DocumentNumberSeries::query()
                ->where('merchant_id', $merchantId)
                ->orderBy('module')
                ->orderBy('id')
                ->get();
        });
    }

    /**
     * Resolve konfigurasi seri aktif untuk generator nomor dokumen (Sales, Purchase, Inventory).
     * Mengembalikan null apabila tabel belum dimigrasi atau seri tidak aktif, sehingga generator
     * fallback 100% backward-compatible ke format bawaan.
     *
     * @return array{
     *     prefix: string,
     *     separator: string,
     *     date_format: string,
     *     reset_period: string,
     *     padding_length: int,
     *     next_number: int,
     *     period_key: string,
     *     rendered_prefix: string
     * }|null
     */
    public function resolveRuntimeConfig(int $merchantId, string $documentType, ?CarbonInterface $now = null): ?array
    {
        if (! SchemaCache::hasTable('document_number_series')) {
            return null;
        }

        $series = DocumentNumberSeries::query()
            ->where('merchant_id', $merchantId)
            ->where('document_type', $documentType)
            ->where('is_active', true)
            ->first();

        if (! $series) {
            return null;
        }

        $date = $now ?? now();
        $prefix = strtoupper((string) $series->prefix);
        $separator = (string) ($series->separator ?? '-');
        $dateFormat = (string) ($series->date_format ?: 'Ymd');
        $resetPeriod = (string) ($series->reset_period ?: 'daily');
        $paddingLength = max(3, min(8, (int) $series->padding_length));
        $nextNumber = max(1, (int) $series->next_number);

        return [
            'prefix' => $prefix,
            'separator' => $separator,
            'date_format' => $dateFormat,
            'reset_period' => $resetPeriod,
            'padding_length' => $paddingLength,
            'next_number' => $nextNumber,
            'period_key' => $this->resolvePeriodKey($resetPeriod, $date),
            'rendered_prefix' => $this->renderPrefix($prefix, $separator, $dateFormat, $date),
        ];
    }

    public function formatPreview(DocumentNumberSeries $series, ?CarbonInterface $now = null): string
    {
        $date = $now ?? now();
        $renderedPrefix = $this->renderPrefix(
            strtoupper((string) $series->prefix),
            (string) ($series->separator ?? '-'),
            (string) ($series->date_format ?: 'Ymd'),
            $date,
        );
        $padding = max(3, min(8, (int) $series->padding_length));
        $seq = max(1, (int) $series->next_number);

        return $renderedPrefix.str_pad((string) $seq, $padding, '0', STR_PAD_LEFT);
    }

    public function renderPrefix(string $prefix, string $separator, string $dateFormat, CarbonInterface $date): string
    {
        $datePart = match ($dateFormat) {
            'Ymd' => $date->format('Ymd'),
            'Ym' => $date->format('Ym'),
            'Y' => $date->format('Y'),
            default => '',
        };

        if ($datePart === '') {
            return $prefix.$separator;
        }

        return $prefix.$separator.$datePart.$separator;
    }

    public function resolvePeriodKey(string $resetPeriod, CarbonInterface $date): string
    {
        return match ($resetPeriod) {
            'monthly' => $date->format('Ym'),
            'yearly' => $date->format('Y'),
            'never' => 'ALL',
            default => $date->format('Ymd'),
        };
    }

    private function requireMerchantId(): int
    {
        return (int) MerchantContext::getOrFail()->id;
    }
}
