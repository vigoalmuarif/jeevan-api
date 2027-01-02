<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Sales\Enums\PosCustomerDisplayStatus;
use Modules\Sales\Enums\PosDeviceStatus;
use Modules\Sales\Events\CustomerDisplayUpdated;
use Modules\Sales\Models\PosCustomerDisplay;
use Modules\Sales\Models\PosDevice;
use Modules\User\Models\User;
use Symfony\Component\HttpFoundation\Cookie as SymfonyCookie;
use Throwable;

class PosCustomerDisplayService
{
    public const COOKIE_NAME = 'jeevan_cfd_device';

    public const COOKIE_LIFETIME_MINUTES = 60 * 24 * 365; // 1 tahun

    public const PAIRING_TTL_MINUTES = 10;

    public const SNAPSHOT_TTL_MINUTES = 30;

    public const TOUCH_THROTTLE_SECONDS = 300;

    private const PAIRING_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly PosDeviceResolver $posDeviceResolver,
    ) {}

    public function cookieName(): string
    {
        return self::COOKIE_NAME;
    }

    public function makeDisplayCookie(string $rawToken): SymfonyCookie
    {
        return Cookie::make(
            name: $this->cookieName(),
            value: $rawToken,
            minutes: self::COOKIE_LIFETIME_MINUTES,
            path: (string) config('session.path', '/'),
            domain: config('session.domain'),
            secure: config('session.secure'),
            httpOnly: true,
            raw: false,
            sameSite: (string) config('session.same_site', 'lax'),
        );
    }

    public function makeForgetCookie(): SymfonyCookie
    {
        return Cookie::forget(
            name: $this->cookieName(),
            path: (string) config('session.path', '/'),
            domain: config('session.domain'),
        );
    }

    public function snapshotCacheKey(int $merchantId, int $posDeviceId): string
    {
        return "cfd:snapshot:{$merchantId}:{$posDeviceId}";
    }

    /**
     * @return array<string,mixed>
     */
    public function statusForPosDevice(PosDevice $device): array
    {
        /** @var PosCustomerDisplay|null $display */
        $display = PosCustomerDisplay::query()
            ->where('merchant_id', $device->merchant_id)
            ->where('pos_device_id', $device->id)
            ->whereIn('status', [
                PosCustomerDisplayStatus::Active->value,
                PosCustomerDisplayStatus::Pending->value,
            ])
            ->latest('id')
            ->first();

        $device->loadMissing('branch:id,name');

        if (! $display) {
            return [
                'is_paired' => false,
                'id' => null,
                'name' => null,
                'status' => 'unpaired',
                'pos_device_id' => (int) $device->id,
                'pos_device_name' => $device->name,
                'branch_name' => $device->branch?->name,
                'paired_at' => null,
                'last_seen_at' => null,
                'device_meta' => null,
                'has_valid_pairing_code' => false,
                'pairing_code_expires_at' => null,
            ];
        }

        return [
            'is_paired' => $display->status === PosCustomerDisplayStatus::Active,
            'id' => (int) $display->id,
            'name' => $display->name,
            'status' => $display->status->value,
            'pos_device_id' => (int) $device->id,
            'pos_device_name' => $device->name,
            'branch_name' => $device->branch?->name,
            'paired_at' => $display->paired_at?->toIso8601String(),
            'last_seen_at' => $display->last_seen_at?->toIso8601String(),
            'device_meta' => $display->device_meta,
            'has_valid_pairing_code' => $display->hasValidPairingCode(),
            'pairing_code_expires_at' => $display->pairing_code_expires_at?->toIso8601String(),
        ];
    }

    /**
     * Terbitkan kode pairing 8 karakter sekali pakai untuk menghubungkan 1 tablet ke terminal kasir ini.
     *
     * @return array<string,mixed>
     */
    public function generatePairingCode(PosDevice $device, User $actor): array
    {
        return DB::transaction(function () use ($device, $actor) {
            // Cabut sesi pending/active lama pada pos_device yang sama (1-to-1)
            $existingActive = PosCustomerDisplay::query()
                ->where('merchant_id', $device->merchant_id)
                ->where('pos_device_id', $device->id)
                ->whereIn('status', [
                    PosCustomerDisplayStatus::Active->value,
                    PosCustomerDisplayStatus::Pending->value,
                ])
                ->lockForUpdate()
                ->get();

            foreach ($existingActive as $old) {
                $old->status = PosCustomerDisplayStatus::Revoked;
                $old->token_hash = null;
                $old->pairing_code_hash = null;
                $old->pairing_code_expires_at = null;
                $old->revoked_at = now();
                $old->updated_by = $actor->id;
                $old->save();
            }

            $plainCode = $this->generateUniquePairingCode();
            $codeHash = $this->hashPairingCode($plainCode);
            $expiresAt = now()->addMinutes(self::PAIRING_TTL_MINUTES);

            $display = new PosCustomerDisplay([
                'branch_id' => $device->branch_id,
                'pos_device_id' => $device->id,
                'name' => "Layar Customer - {$device->name}",
                'status' => PosCustomerDisplayStatus::Pending,
                'pairing_code_expires_at' => $expiresAt,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $display->merchant_id = $device->merchant_id;
            $display->pairing_code_hash = $codeHash;
            $display->save();

            return [
                'display_id' => (int) $display->id,
                'pos_device_id' => (int) $device->id,
                'pos_device_name' => $device->name,
                'pairing_code' => $plainCode,
                'pairing_url' => "/customer-display?code={$plainCode}",
                'expires_at' => $expiresAt->toIso8601String(),
                'ttl_minutes' => self::PAIRING_TTL_MINUTES,
            ];
        });
    }

    /**
     * Simpan snapshot keranjang tervalidasi di Cache (zero SQL write) lalu broadcast ke Laravel Reverb.
     *
     * @param  array<string,mixed>  $payload
     */
    public function pushSnapshot(PosDevice $device, array $payload): void
    {
        $merchantId = (int) $device->merchant_id;
        $deviceId = (int) $device->id;

        $sanitized = $this->sanitizePayload($device, $payload);

        Cache::put(
            $this->snapshotCacheKey($merchantId, $deviceId),
            $sanitized,
            now()->addMinutes(self::SNAPSHOT_TTL_MINUTES),
        );

        $this->safeBroadcast(CustomerDisplayUpdated::snapshot($merchantId, $deviceId, $sanitized));
    }

    /**
     * Putuskan tablet customer dari terminal kasir (juga dipanggil saat PosDevice di-suspend/unbind/revoke).
     */
    public function unbindForPosDevice(PosDevice $device, ?User $actor = null): void
    {
        if (! Schema::hasTable('pos_customer_displays')) {
            return;
        }

        DB::transaction(function () use ($device, $actor) {
            $displays = PosCustomerDisplay::query()
                ->withoutGlobalScopes()
                ->where('merchant_id', $device->merchant_id)
                ->where('pos_device_id', $device->id)
                ->whereIn('status', [
                    PosCustomerDisplayStatus::Active->value,
                    PosCustomerDisplayStatus::Pending->value,
                ])
                ->lockForUpdate()
                ->get();

            foreach ($displays as $display) {
                $display->status = PosCustomerDisplayStatus::Revoked;
                $display->token_hash = null;
                $display->pairing_code_hash = null;
                $display->pairing_code_expires_at = null;
                $display->revoked_at = now();
                if ($actor) {
                    $display->updated_by = $actor->id;
                }
                $display->save();
            }
        });

        Cache::forget($this->snapshotCacheKey((int) $device->merchant_id, (int) $device->id));

        $this->safeBroadcast(CustomerDisplayUpdated::disconnected(
            (int) $device->merchant_id,
            (int) $device->id,
        ));
    }

    /**
     * Pairing tablet customer publik menggunakan kode 8 karakter (tanpa auth:merchant).
     *
     * @return array{session:array<string,mixed>,raw_token:string}
     */
    public function pairPublicDisplay(string $pairingCode, Request $request): array
    {
        $normalized = $this->normalizePairingCode($pairingCode);
        if (strlen($normalized) < 6) {
            throw ValidationException::withMessages([
                'pairing_code' => 'Format kode pairing tidak valid.',
            ]);
        }

        $codeHash = $this->hashPairingCode($normalized);

        return DB::transaction(function () use ($codeHash, $request) {
            /** @var PosCustomerDisplay|null $display */
            $display = PosCustomerDisplay::query()
                ->withoutGlobalScopes()
                ->with([
                    'merchant:id,name,status,logo',
                    'branch:id,name',
                    'posDevice:id,merchant_id,branch_id,name,status',
                ])
                ->where('pairing_code_hash', $codeHash)
                ->where('status', PosCustomerDisplayStatus::Pending->value)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if (! $display) {
                throw ValidationException::withMessages([
                    'pairing_code' => 'Kode pairing tidak ditemukan atau sudah digunakan.',
                ]);
            }

            if ($display->pairing_code_expires_at === null || $display->pairing_code_expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'pairing_code' => 'Kode pairing sudah kedaluwarsa. Buat kode baru dari POS Kasir.',
                ]);
            }

            if (! $this->isParentActive($display)) {
                throw ValidationException::withMessages([
                    'pairing_code' => 'Terminal kasir atau merchant tidak aktif.',
                ]);
            }

            $rawToken = bin2hex(random_bytes(32));
            $meta = $this->posDeviceResolver->extractFingerprintMeta($request);

            $display->token_hash = hash('sha256', $rawToken);
            $display->pairing_code_hash = null;
            $display->pairing_code_expires_at = null;
            $display->status = PosCustomerDisplayStatus::Active;
            $display->device_meta = $meta;
            $display->paired_at = now();
            $display->last_seen_at = now();
            $display->save();

            return [
                'session' => $this->publicSessionData($display),
                'raw_token' => $rawToken,
            ];
        });
    }

    /**
     * Resolve sesi tablet customer dari cookie HttpOnly (fail-closed).
     */
    public function resolvePublicDisplay(Request $request): ?PosCustomerDisplay
    {
        $rawToken = $request->cookie($this->cookieName());
        if (! is_string($rawToken) || trim($rawToken) === '') {
            return null;
        }

        $tokenHash = hash('sha256', trim($rawToken));

        /** @var PosCustomerDisplay|null $display */
        $display = PosCustomerDisplay::query()
            ->withoutGlobalScopes()
            ->with([
                'merchant:id,name,status,logo',
                'branch:id,name',
                'posDevice:id,merchant_id,branch_id,name,status',
            ])
            ->where('token_hash', $tokenHash)
            ->where('status', PosCustomerDisplayStatus::Active->value)
            ->whereNull('deleted_at')
            ->first();

        if (! $display || ! $this->isParentActive($display)) {
            return null;
        }

        if ($display->last_seen_at === null || $display->last_seen_at->diffInSeconds(now()) >= self::TOUCH_THROTTLE_SECONDS) {
            PosCustomerDisplay::query()
                ->withoutGlobalScopes()
                ->where('id', $display->id)
                ->update(['last_seen_at' => now()]);
        }

        return $display;
    }

    /**
     * @return array<string,mixed>
     */
    public function publicSessionData(?PosCustomerDisplay $display): array
    {
        if (! $display) {
            return [
                'paired' => false,
                'display_id' => null,
                'merchant_id' => null,
                'pos_device_id' => null,
                'channel_name' => null,
                'outlet' => null,
                'snapshot' => null,
            ];
        }

        $merchantId = (int) $display->merchant_id;
        $posDeviceId = (int) $display->pos_device_id;
        $snapshot = Cache::get($this->snapshotCacheKey($merchantId, $posDeviceId));

        return [
            'paired' => true,
            'display_id' => (int) $display->id,
            'merchant_id' => $merchantId,
            'pos_device_id' => $posDeviceId,
            'channel_name' => CustomerDisplayUpdated::channelName($merchantId, $posDeviceId),
            'outlet' => [
                'merchant_name' => $display->merchant?->name ?? 'Jeevan POS',
                'branch_name' => $display->branch?->name ?? '',
                'logo_url' => $display->merchant?->logo ?? null,
                'device_name' => $display->posDevice?->name ?? null,
            ],
            'snapshot' => is_array($snapshot) ? $snapshot : null,
        ];
    }

    /**
     * Otorisasi private channel Reverb/Pusher khusus tablet CFD (tanpa auth:merchant).
     *
     * @return array{auth:string}|null
     */
    public function authorizeBroadcastChannel(Request $request, string $channelName, string $socketId): ?array
    {
        $display = $this->resolvePublicDisplay($request);
        if (! $display) {
            return null;
        }

        $expectedChannel = 'private-'.CustomerDisplayUpdated::channelName(
            (int) $display->merchant_id,
            (int) $display->pos_device_id,
        );

        if (! hash_equals($expectedChannel, $channelName)) {
            return null;
        }

        $driver = (string) config('broadcasting.default', 'reverb');
        $connection = $driver === 'pusher' ? 'pusher' : 'reverb';

        $appKey = (string) config("broadcasting.connections.{$connection}.key", '');
        $appSecret = (string) config("broadcasting.connections.{$connection}.secret", '');

        if ($appKey === '' || $appSecret === '') {
            return null;
        }

        $signature = hash_hmac('sha256', "{$socketId}:{$channelName}", $appSecret);

        return [
            'auth' => "{$appKey}:{$signature}",
        ];
    }

    private function isParentActive(PosCustomerDisplay $display): bool
    {
        if (! $display->merchant || $display->merchant->status !== 'active') {
            return false;
        }

        if (! $display->posDevice || $display->posDevice->status !== PosDeviceStatus::Active) {
            return false;
        }

        if ((int) $display->posDevice->merchant_id !== (int) $display->merchant_id) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function sanitizePayload(PosDevice $device, array $payload): array
    {
        $device->loadMissing(['merchant:id,name,logo', 'branch:id,name']);

        $order = is_array($payload['order'] ?? null) ? $payload['order'] : [];
        $summary = is_array($order['summary'] ?? null) ? $order['summary'] : [];
        $rawItems = is_array($order['items'] ?? null) ? $order['items'] : [];
        $rawPromos = is_array($order['applied_promos'] ?? null) ? $order['applied_promos'] : [];

        $items = [];
        foreach (array_slice($rawItems, 0, 200) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $items[] = [
                'key' => (string) ($item['key'] ?? ''),
                'name' => (string) ($item['name'] ?? ''),
                'variant_name' => isset($item['variant_name']) && $item['variant_name'] !== '' ? (string) $item['variant_name'] : null,
                'unit_name' => (string) ($item['unit_name'] ?? 'pcs'),
                'quantity' => (float) ($item['quantity'] ?? 0),
                'unit_price' => round((float) ($item['unit_price'] ?? 0), 2),
                'discount_amount' => round((float) ($item['discount_amount'] ?? 0), 2),
                'line_total' => round((float) ($item['line_total'] ?? 0), 2),
                'modifiers' => array_values(array_map('strval', is_array($item['modifiers'] ?? null) ? $item['modifiers'] : [])),
                'bundle_items' => array_values(array_map('strval', is_array($item['bundle_items'] ?? null) ? $item['bundle_items'] : [])),
                'notes' => isset($item['notes']) && $item['notes'] !== '' ? (string) $item['notes'] : null,
            ];
        }

        $promos = [];
        foreach (array_slice($rawPromos, 0, 30) as $promo) {
            if (! is_array($promo)) {
                continue;
            }
            $promos[] = [
                'name' => (string) ($promo['name'] ?? ''),
                'amount' => round((float) ($promo['amount'] ?? 0), 2),
            ];
        }

        $state = in_array($payload['state'] ?? 'idle', ['idle', 'cart', 'payment', 'completed'], true)
            ? (string) $payload['state']
            : 'idle';

        $payment = is_array($payload['payment'] ?? null) ? [
            'method_code' => isset($payload['payment']['method_code']) ? (string) $payload['payment']['method_code'] : null,
            'method_name' => isset($payload['payment']['method_name']) ? (string) $payload['payment']['method_name'] : null,
            'paid_amount' => round((float) ($payload['payment']['paid_amount'] ?? 0), 2),
            'change_amount' => round((float) ($payload['payment']['change_amount'] ?? 0), 2),
            'is_qris' => (bool) ($payload['payment']['is_qris'] ?? false),
            'qris_payload' => isset($payload['payment']['qris_payload']) ? (string) $payload['payment']['qris_payload'] : null,
            'qris_image_url' => isset($payload['payment']['qris_image_url']) ? (string) $payload['payment']['qris_image_url'] : null,
        ] : null;

        $completed = is_array($payload['completed'] ?? null) ? [
            'transaction_number' => (string) ($payload['completed']['transaction_number'] ?? ''),
            'grand_total' => round((float) ($payload['completed']['grand_total'] ?? 0), 2),
            'paid_amount' => round((float) ($payload['completed']['paid_amount'] ?? 0), 2),
            'change_amount' => round((float) ($payload['completed']['change_amount'] ?? 0), 2),
            'payment_summary' => isset($payload['completed']['payment_summary']) ? (string) $payload['completed']['payment_summary'] : null,
        ] : null;

        $rawConfig = is_array($payload['config'] ?? null) ? $payload['config'] : null;
        $config = $rawConfig ? [
            'welcome_message' => isset($rawConfig['welcome_message']) ? (string) $rawConfig['welcome_message'] : null,
            'thank_you_message' => isset($rawConfig['thank_you_message']) ? (string) $rawConfig['thank_you_message'] : null,
            'completed_display_seconds' => max(3, min(30, (int) ($rawConfig['completed_display_seconds'] ?? 8))),
            'qris_payload' => isset($rawConfig['qris_payload']) ? (string) $rawConfig['qris_payload'] : null,
            'qris_image_url' => isset($rawConfig['qris_image_url']) ? (string) $rawConfig['qris_image_url'] : null,
            'idle_banners' => array_values(array_filter(
                array_map('strval', is_array($rawConfig['idle_banners'] ?? null) ? array_slice($rawConfig['idle_banners'], 0, 10) : []),
                fn (string $u) => trim($u) !== '',
            )),
            'banner_interval_seconds' => max(3, min(30, (int) ($rawConfig['banner_interval_seconds'] ?? 6))),
        ] : null;

        return [
            'version' => 1,
            'updated_at' => now()->toIso8601String(),
            'state' => $state,
            'outlet' => [
                'merchant_name' => $device->merchant?->name ?? (string) ($payload['outlet']['merchant_name'] ?? 'Jeevan POS'),
                'branch_name' => $device->branch?->name ?? (string) ($payload['outlet']['branch_name'] ?? ''),
                'logo_url' => $device->merchant?->logo ?? null,
                'device_name' => $device->name,
            ],
            'order' => [
                'order_type' => isset($order['order_type']) ? (string) $order['order_type'] : null,
                'table_name' => isset($order['table_name']) ? (string) $order['table_name'] : null,
                'customer_name' => isset($order['customer_name']) ? (string) $order['customer_name'] : null,
                'items' => $items,
                'applied_promos' => $promos,
                'voucher_code' => isset($order['voucher_code']) && $order['voucher_code'] !== '' ? (string) $order['voucher_code'] : null,
                'summary' => [
                    'item_count' => (float) ($summary['item_count'] ?? 0),
                    'subtotal' => round((float) ($summary['subtotal'] ?? 0), 2),
                    'total_discount' => round((float) ($summary['total_discount'] ?? 0), 2),
                    'service_charge' => round((float) ($summary['service_charge'] ?? 0), 2),
                    'tax_amount' => round((float) ($summary['tax_amount'] ?? 0), 2),
                    'rounding_amount' => round((float) ($summary['rounding_amount'] ?? 0), 2),
                    'grand_total' => round((float) ($summary['grand_total'] ?? 0), 2),
                ],
            ],
            'payment' => $payment,
            'completed' => $completed,
            'config' => $config,
        ];
    }

    private function safeBroadcast(CustomerDisplayUpdated $event): void
    {
        try {
            broadcast($event);
        } catch (Throwable $e) {
            Log::warning('Customer display broadcast skipped/failed.', [
                'merchant_id' => $event->merchantId,
                'pos_device_id' => $event->posDeviceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function generateUniquePairingCode(): string
    {
        $maxIndex = strlen(self::PAIRING_ALPHABET) - 1;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::PAIRING_ALPHABET[random_int(0, $maxIndex)];
            }

            $exists = PosCustomerDisplay::query()
                ->withoutGlobalScopes()
                ->where('pairing_code_hash', $this->hashPairingCode($code))
                ->exists();

            if (! $exists) {
                return $code;
            }
        }

        return strtoupper(bin2hex(random_bytes(4)));
    }

    private function normalizePairingCode(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    private function hashPairingCode(string $normalizedCode): string
    {
        return hash('sha256', 'cfd:'.$normalizedCode);
    }
}
