<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Abstracts\BaseService;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;

class GeneralSettingService extends BaseService
{
    private const GENERAL_DEFAULTS = [
        'legal_name' => null,
        'tax_number' => null,
        'website' => null,
        'date_format' => 'd M Y',
        'fiscal_year_start_month' => 1,
        'currency_decimal_places' => 0,
        'rounding_mode' => 'nearest',
        'default_pricing_method' => 'markup',
        'default_pricing_percent' => 25.0,
        'default_price_rounding_step' => 500,
    ];

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $merchant = $this->requireMerchant();
        $meta = is_array($merchant->metadata) ? $merchant->metadata : [];
        $general = is_array($meta['general'] ?? null) ? $meta['general'] : [];

        return [
            'name' => (string) $merchant->name,
            'legal_name' => $this->nullableString($general['legal_name'] ?? self::GENERAL_DEFAULTS['legal_name']),
            'tax_number' => $this->nullableString($general['tax_number'] ?? self::GENERAL_DEFAULTS['tax_number']),
            'email' => (string) ($merchant->email ?? ''),
            'phone' => $this->nullableString($merchant->phone),
            'website' => $this->nullableString($general['website'] ?? self::GENERAL_DEFAULTS['website']),
            'address' => $this->nullableString($merchant->address),
            'postal_code' => $this->nullableString($merchant->postal_code),
            'timezone' => (string) ($merchant->timezone ?: 'Asia/Jakarta'),
            'currency' => strtoupper((string) ($merchant->currency ?: 'IDR')),
            'locale' => (string) ($merchant->locale ?: 'id'),
            'date_format' => (string) ($general['date_format'] ?? self::GENERAL_DEFAULTS['date_format']),
            'fiscal_year_start_month' => max(1, min(12, (int) ($general['fiscal_year_start_month'] ?? self::GENERAL_DEFAULTS['fiscal_year_start_month']))),
            'currency_decimal_places' => in_array((int) ($general['currency_decimal_places'] ?? 0), [0, 2], true)
                ? (int) ($general['currency_decimal_places'] ?? 0)
                : 0,
            'rounding_mode' => in_array((string) ($general['rounding_mode'] ?? 'nearest'), ['nearest', 'up', 'down'], true)
                ? (string) ($general['rounding_mode'] ?? 'nearest')
                : 'nearest',
            'default_pricing_method' => $this->resolvePricingMethod($general['default_pricing_method'] ?? null),
            'default_pricing_percent' => $this->resolvePricingPercent(
                $general['default_pricing_percent'] ?? null,
                $this->resolvePricingMethod($general['default_pricing_method'] ?? null),
            ),
            'default_price_rounding_step' => $this->resolvePriceRoundingStep($general['default_price_rounding_step'] ?? null),
        ];
    }

    /**
     * Lightweight read-only pricing defaults for product forms (no module:setting required).
     *
     * @return array<string, mixed>
     */
    public function getPricingDefaults(): array
    {
        $merchant = $this->requireMerchant();
        $meta = is_array($merchant->metadata) ? $merchant->metadata : [];
        $general = is_array($meta['general'] ?? null) ? $meta['general'] : [];
        $method = $this->resolvePricingMethod($general['default_pricing_method'] ?? null);

        return [
            'default_pricing_method' => $method,
            'default_pricing_percent' => $this->resolvePricingPercent($general['default_pricing_percent'] ?? null, $method),
            'default_price_rounding_step' => $this->resolvePriceRoundingStep($general['default_price_rounding_step'] ?? null),
            'rounding_mode' => in_array((string) ($general['rounding_mode'] ?? 'nearest'), ['nearest', 'up', 'down'], true)
                ? (string) ($general['rounding_mode'] ?? 'nearest')
                : 'nearest',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function update(array $data): array
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;

        DB::transaction(function () use ($merchantId, $data): void {
            $merchant = Merchant::query()->findOrFail($merchantId);

            if (array_key_exists('name', $data)) {
                $merchant->name = trim((string) $data['name']);
            }
            if (array_key_exists('email', $data) && $data['email'] !== null && trim((string) $data['email']) !== '') {
                $merchant->email = trim((string) $data['email']);
            }
            if (array_key_exists('phone', $data)) {
                $merchant->phone = $this->nullableString($data['phone']);
            }
            if (array_key_exists('address', $data)) {
                $merchant->address = $this->nullableString($data['address']);
            }
            if (array_key_exists('postal_code', $data)) {
                $merchant->postal_code = $this->nullableString($data['postal_code']);
            }
            if (array_key_exists('timezone', $data)) {
                $merchant->timezone = trim((string) $data['timezone']);
            }
            if (array_key_exists('currency', $data)) {
                $merchant->currency = strtoupper(trim((string) $data['currency']));
            }
            if (array_key_exists('locale', $data)) {
                $merchant->locale = trim((string) $data['locale']);
            }

            $metadata = is_array($merchant->metadata) ? $merchant->metadata : [];
            $general = is_array($metadata['general'] ?? null) ? $metadata['general'] : [];

            foreach (['legal_name', 'tax_number', 'website'] as $field) {
                if (array_key_exists($field, $data)) {
                    $general[$field] = $this->nullableString($data[$field]);
                }
            }
            if (array_key_exists('date_format', $data)) {
                $general['date_format'] = (string) $data['date_format'];
            }
            if (array_key_exists('fiscal_year_start_month', $data)) {
                $general['fiscal_year_start_month'] = max(1, min(12, (int) $data['fiscal_year_start_month']));
            }
            if (array_key_exists('currency_decimal_places', $data)) {
                $general['currency_decimal_places'] = (int) $data['currency_decimal_places'];
            }
            if (array_key_exists('rounding_mode', $data)) {
                $general['rounding_mode'] = (string) $data['rounding_mode'];
            }
            if (array_key_exists('default_pricing_method', $data)) {
                $general['default_pricing_method'] = $this->resolvePricingMethod($data['default_pricing_method']);
            }
            if (array_key_exists('default_pricing_percent', $data)) {
                $effectiveMethod = $this->resolvePricingMethod($general['default_pricing_method'] ?? null);
                $percent = round((float) $data['default_pricing_percent'], 2);
                if ($effectiveMethod === 'margin' && $percent >= 100.0) {
                    throw ValidationException::withMessages([
                        'default_pricing_percent' => 'Target margin default harus kurang dari 100%.',
                    ]);
                }
                $general['default_pricing_percent'] = max(0.0, min(1000.0, $percent));
            } elseif (array_key_exists('default_pricing_method', $data)) {
                $effectiveMethod = $this->resolvePricingMethod($general['default_pricing_method'] ?? null);
                $currentPercent = (float) ($general['default_pricing_percent'] ?? self::GENERAL_DEFAULTS['default_pricing_percent']);
                if ($effectiveMethod === 'margin' && $currentPercent >= 100.0) {
                    throw ValidationException::withMessages([
                        'default_pricing_percent' => 'Target margin default harus kurang dari 100%.',
                    ]);
                }
            }
            if (array_key_exists('default_price_rounding_step', $data)) {
                $general['default_price_rounding_step'] = $this->resolvePriceRoundingStep($data['default_price_rounding_step']);
            }

            $metadata['general'] = $general;
            $merchant->metadata = $metadata;
            $merchant->save();

            MerchantContext::set($merchant->fresh());
        });

        return $this->get();
    }

    private function requireMerchant(): Merchant
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;

        return Merchant::query()->findOrFail($merchantId);
    }

    private function resolvePricingMethod(mixed $value): string
    {
        return in_array((string) $value, ['markup', 'margin'], true)
            ? (string) $value
            : (string) self::GENERAL_DEFAULTS['default_pricing_method'];
    }

    private function resolvePricingPercent(mixed $value, string $method): float
    {
        if ($value === null || ! is_numeric($value)) {
            return (float) self::GENERAL_DEFAULTS['default_pricing_percent'];
        }
        $num = round((float) $value, 2);
        if ($num < 0) {
            return 0.0;
        }
        if ($method === 'margin' && $num >= 100.0) {
            return (float) self::GENERAL_DEFAULTS['default_pricing_percent'];
        }

        return min(1000.0, $num);
    }

    private function resolvePriceRoundingStep(mixed $value): int
    {
        $intVal = is_numeric($value) ? (int) $value : -1;

        return in_array($intVal, [0, 100, 500, 1000], true)
            ? $intVal
            : (int) self::GENERAL_DEFAULTS['default_price_rounding_step'];
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
