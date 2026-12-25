<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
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

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
