<?php

namespace Modules\Auth\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuthMerchantResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        $meta = is_array($this->metadata) ? $this->metadata : [];
        $general = is_array($meta['general'] ?? null) ? $meta['general'] : [];

        return [
            'id' => $this->id,
            'name' => $this->name,
            'industry_code' => $this->industry_package_code,
            'logo' => $this->logo,
            'status' => $this->status,
            'timezone' => (string) ($this->timezone ?: 'Asia/Jakarta'),
            'currency' => strtoupper((string) ($this->currency ?: 'IDR')),
            'locale' => (string) ($this->locale ?: 'id'),
            'date_format' => (string) ($general['date_format'] ?? 'd M Y'),
            'fiscal_year_start_month' => max(1, min(12, (int) ($general['fiscal_year_start_month'] ?? 1))),
            'currency_decimal_places' => in_array((int) ($general['currency_decimal_places'] ?? 0), [0, 2], true)
                ? (int) ($general['currency_decimal_places'] ?? 0)
                : 0,
            'rounding_mode' => in_array((string) ($general['rounding_mode'] ?? 'nearest'), ['nearest', 'up', 'down'], true)
                ? (string) ($general['rounding_mode'] ?? 'nearest')
                : 'nearest',
        ];
    }
}
