<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Modules\Core\Enums\PrintDocumentType;
use Modules\Core\Helpers\MerchantContext;

class PrintTemplateConfigSanitizer
{
    private const MAX_LINES = 5;

    private const MAX_LINE_LENGTH = 140;

    private const MAX_SIGNATURES = 4;

    private const MAX_SIGNATURE_LENGTH = 60;

    /**
     * Sanitize a partial config or override payload into strictly whitelisted keys & types.
     *
     * @param  array<string, mixed>|null  $input
     * @return array<string, mixed>
     */
    public function sanitizePartial(?array $input): array
    {
        if (! is_array($input) || $input === []) {
            return [];
        }

        $clean = [];

        if (isset($input['branding']) && is_array($input['branding'])) {
            $branding = $this->sanitizeBranding($input['branding']);
            if ($branding !== []) {
                $clean['branding'] = $branding;
            }
        }

        if (isset($input['display']) && is_array($input['display'])) {
            $display = $this->sanitizeDisplay($input['display']);
            if ($display !== []) {
                $clean['display'] = $display;
            }
        }

        if (array_key_exists('signatures', $input) && is_array($input['signatures'])) {
            $clean['signatures'] = $this->sanitizeSignatures($input['signatures']);
        }

        if (isset($input['behavior']) && is_array($input['behavior'])) {
            $behavior = $this->sanitizeBehavior($input['behavior']);
            if ($behavior !== []) {
                $clean['behavior'] = $behavior;
            }
        }

        return $clean;
    }

    /**
     * Merge base system defaults with template config and optional location overrides.
     *
     * @param  array<string, mixed>|null  $templateConfig
     * @param  array<string, mixed>|null  $overrides
     * @return array<string, mixed>
     */
    public function mergeWithDefaults(
        PrintDocumentType $documentType,
        ?array $templateConfig = null,
        ?array $overrides = null,
    ): array {
        $merged = $documentType->defaultConfig();
        $merged['signatures'] = $this->sanitizeSignatures($merged['signatures'] ?? []);

        foreach ([$this->sanitizePartial($templateConfig), $this->sanitizePartial($overrides)] as $layer) {
            if ($layer === []) {
                continue;
            }

            foreach (['branding', 'display', 'behavior'] as $section) {
                if (isset($layer[$section]) && is_array($layer[$section])) {
                    $merged[$section] = array_merge($merged[$section] ?? [], $layer[$section]);
                }
            }

            if (array_key_exists('signatures', $layer)) {
                $merged['signatures'] = $layer['signatures'];
            }
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function sanitizeBranding(array $raw): array
    {
        $out = [];

        if (array_key_exists('show_logo', $raw)) {
            $out['show_logo'] = (bool) $raw['show_logo'];
        }

        if (array_key_exists('logo_url', $raw)) {
            $out['logo_url'] = $this->sanitizeUrl($raw['logo_url']);
        }

        if (array_key_exists('header_lines', $raw) && is_array($raw['header_lines'])) {
            $out['header_lines'] = $this->sanitizeStringList(
                $raw['header_lines'],
                self::MAX_LINES,
                self::MAX_LINE_LENGTH,
            );
        }

        if (array_key_exists('footer_lines', $raw) && is_array($raw['footer_lines'])) {
            $out['footer_lines'] = $this->sanitizeStringList(
                $raw['footer_lines'],
                self::MAX_LINES,
                self::MAX_LINE_LENGTH,
            );
        }

        if (array_key_exists('accent_color', $raw) && is_string($raw['accent_color'])) {
            $color = trim($raw['accent_color']);
            if (preg_match('/^#[0-9A-Fa-f]{6}$/', $color) === 1) {
                $out['accent_color'] = strtolower($color);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function sanitizeDisplay(array $raw): array
    {
        $allowedBoolKeys = [
            'show_branch_address',
            'show_branch_phone',
            'show_cashier',
            'show_customer',
            'show_sku',
            'show_price',
            'show_barcode_number',
            'show_discount_detail',
            'show_tax_breakdown',
            'show_notes',
            'show_qr',
            'show_watermark',
        ];

        $out = [];
        foreach ($allowedBoolKeys as $key) {
            if (array_key_exists($key, $raw)) {
                $out[$key] = (bool) $raw[$key];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function sanitizeBehavior(array $raw): array
    {
        $out = [];

        foreach (['auto_print', 'auto_print_kot', 'show_reprint_label', 'open_cash_drawer', 'auto_cut'] as $boolKey) {
            if (array_key_exists($boolKey, $raw)) {
                $out[$boolKey] = (bool) $raw[$boolKey];
            }
        }

        if (array_key_exists('copies', $raw) && is_numeric($raw['copies'])) {
            $out['copies'] = max(1, min(5, (int) $raw['copies']));
        }

        return $out;
    }

    /**
     * Normalize signature slots supporting both legacy strings and structured objects with dynamic source.
     *
     * @param  array<int|string, mixed>  $items
     * @return list<array{label: string, source: string, name: ?string, title: ?string, image_url: ?string}>
     */
    private function sanitizeSignatures(array $items): array
    {
        $allowedSources = ['manual', 'document_creator', 'document_approver', 'location_pic', 'blank'];
        $result = [];

        foreach ($items as $item) {
            if (is_string($item) || is_numeric($item)) {
                $label = trim(strip_tags((string) $item));
                if ($label === '') {
                    continue;
                }
                $result[] = [
                    'label' => mb_substr($label, 0, self::MAX_SIGNATURE_LENGTH),
                    'source' => 'blank',
                    'name' => null,
                    'title' => null,
                    'image_url' => null,
                ];
            } elseif (is_array($item)) {
                $label = isset($item['label']) && is_scalar($item['label'])
                    ? trim(strip_tags((string) $item['label']))
                    : '';
                if ($label === '') {
                    continue;
                }

                $nameRaw = isset($item['name']) && is_scalar($item['name'])
                    ? trim(strip_tags((string) $item['name']))
                    : '';
                $titleRaw = isset($item['title']) && is_scalar($item['title'])
                    ? trim(strip_tags((string) $item['title']))
                    : '';
                $imageUrl = $this->sanitizeUrl($item['image_url'] ?? null);

                $rawSource = isset($item['source']) && is_string($item['source']) ? trim($item['source']) : '';
                if (! in_array($rawSource, $allowedSources, true)) {
                    $rawSource = ($nameRaw !== '' || $titleRaw !== '' || $imageUrl !== null) ? 'manual' : 'blank';
                }

                $isManual = $rawSource === 'manual';

                $result[] = [
                    'label' => mb_substr($label, 0, self::MAX_SIGNATURE_LENGTH),
                    'source' => $rawSource,
                    'name' => $isManual && $nameRaw !== '' ? mb_substr($nameRaw, 0, 80) : null,
                    'title' => $isManual && $titleRaw !== '' ? mb_substr($titleRaw, 0, 80) : null,
                    'image_url' => $isManual ? $imageUrl : null,
                ];
            }

            if (count($result) >= self::MAX_SIGNATURES) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param  array<int|string, mixed>  $items
     * @return list<string>
     */
    private function sanitizeStringList(array $items, int $maxItems, int $maxLength): array
    {
        $result = [];

        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $text = trim(strip_tags((string) $item));
            if ($text === '') {
                continue;
            }

            $result[] = mb_substr($text, 0, $maxLength);
            if (count($result) >= $maxItems) {
                break;
            }
        }

        return $result;
    }

    private function sanitizeUrl(mixed $value): ?string
    {
        if ($value === null || ! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $isValidScheme = str_starts_with($trimmed, '/');
        if (! $isValidScheme) {
            $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
            $isValidScheme = in_array($scheme, ['http', 'https'], true);
        }

        if (! $isValidScheme) {
            return null;
        }

        // Defense-in-depth: block referencing another merchant's storage folder
        $parsedPath = (string) (parse_url($trimmed, PHP_URL_PATH) ?: $trimmed);
        if (preg_match('#/storage/merchants/(\d+)/#', $parsedPath, $matches) === 1) {
            $activeMerchantId = MerchantContext::id();
            if ($activeMerchantId !== null && (int) $matches[1] !== $activeMerchantId) {
                return null;
            }
        }

        return mb_substr($trimmed, 0, 500);
    }
}
