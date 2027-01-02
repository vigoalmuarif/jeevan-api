<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\Module;
use Modules\Sales\Enums\PosCustomerDisplayStatus;
use Modules\Sales\Enums\PosDeviceStatus;
use Modules\Sales\Events\CustomerDisplayUpdated;
use Modules\Sales\Models\PosCustomerDisplay;
use Modules\Sales\Models\PosDevice;
use Modules\Sales\Services\PosCustomerDisplayService;
use Modules\Sales\Services\PosDeviceResolver;
use Modules\Sales\Services\PosDeviceService;
use Modules\Sales\Support\PosDeviceContext;
use Modules\User\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CustomerFacingDisplayTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private int $branchAId;

    private PosDevice $deviceA1;

    private PosDevice $deviceA2;

    private string $deviceA1RawToken;

    private string $deviceA2RawToken;

    private PosDeviceService $deviceService;

    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();
        PosDeviceContext::clear();
        Cache::flush();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-reverb-key',
            'broadcasting.connections.reverb.secret' => 'test-reverb-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app-id',
        ]);

        $this->createSchema();
        $this->seedFixtures();

        $this->deviceService = app(PosDeviceService::class);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        PosDeviceContext::clear();
        Cache::flush();
        parent::tearDown();
    }

    public function test_multi_cashier_in_same_branch_pair_independently_and_isolate_snapshots(): void
    {
        Event::fake([CustomerDisplayUpdated::class]);

        // Kasir 1 membuat kode pairing
        $codeRes1 = $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->postJson('/api/sales/pos/customer-display/pairing-code')
            ->assertCreated();

        $code1 = (string) $codeRes1->json('data.pairing_code');
        $this->assertSame(8, strlen($code1));

        // Kasir 2 membuat kode pairing
        $codeRes2 = $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA2RawToken)
            ->postJson('/api/sales/pos/customer-display/pairing-code')
            ->assertCreated();

        $code2 = (string) $codeRes2->json('data.pairing_code');
        $this->assertNotSame($code1, $code2);

        // Tablet 1 melakukan pairing publik (tanpa login merchant)
        $pairRes1 = $this->withCredentials()
            ->postJson('/api/public/customer-display/pair', [
                'pairing_code' => $code1,
            ])->assertOk();

        $pairRes1->assertJsonPath('data.paired', true);
        $pairRes1->assertJsonPath('data.pos_device_id', $this->deviceA1->id);
        $tablet1Token = $this->extractCookieValue($pairRes1, PosCustomerDisplayService::COOKIE_NAME);
        $this->assertNotEmpty($tablet1Token);

        // Tablet 2 melakukan pairing publik
        $pairRes2 = $this->withCredentials()
            ->postJson('/api/public/customer-display/pair', [
                'pairing_code' => $code2,
            ])->assertOk();

        $pairRes2->assertJsonPath('data.paired', true);
        $pairRes2->assertJsonPath('data.pos_device_id', $this->deviceA2->id);
        $tablet2Token = $this->extractCookieValue($pairRes2, PosCustomerDisplayService::COOKIE_NAME);
        $this->assertNotEmpty($tablet2Token);

        // Kasir 1 push keranjang Kopi Susu
        $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->postJson('/api/sales/pos/customer-display/push', [
                'payload' => $this->sampleCartPayload('Es Kopi Susu', 50000),
            ])
            ->assertOk();

        // Kasir 2 push keranjang Matcha Latte
        $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA2RawToken)
            ->postJson('/api/sales/pos/customer-display/push', [
                'payload' => $this->sampleCartPayload('Matcha Latte', 35000),
            ])
            ->assertOk();

        // Verifikasi event broadcast dikirim ke channel masing-masing
        Event::assertDispatched(CustomerDisplayUpdated::class, function (CustomerDisplayUpdated $event) {
            return $event->merchantId === $this->merchantA->id
                && $event->posDeviceId === $this->deviceA1->id
                && $event->eventType === 'snapshot'
                && ($event->payload['order']['items'][0]['name'] ?? null) === 'Es Kopi Susu';
        });

        Event::assertDispatched(CustomerDisplayUpdated::class, function (CustomerDisplayUpdated $event) {
            return $event->merchantId === $this->merchantA->id
                && $event->posDeviceId === $this->deviceA2->id
                && $event->eventType === 'snapshot'
                && ($event->payload['order']['items'][0]['name'] ?? null) === 'Matcha Latte';
        });

        // Tablet 1 hanya melihat keranjang Kasir 1
        $this->withCredentials()
            ->withUnencryptedCookie(PosCustomerDisplayService::COOKIE_NAME, $tablet1Token)
            ->getJson('/api/public/customer-display/session')
            ->assertOk()
            ->assertJsonPath('data.paired', true)
            ->assertJsonPath('data.snapshot.order.items.0.name', 'Es Kopi Susu')
            ->assertJsonPath('data.snapshot.order.summary.grand_total', 50000);

        // Tablet 2 hanya melihat keranjang Kasir 2
        $this->withCredentials()
            ->withUnencryptedCookie(PosCustomerDisplayService::COOKIE_NAME, $tablet2Token)
            ->getJson('/api/public/customer-display/session')
            ->assertOk()
            ->assertJsonPath('data.paired', true)
            ->assertJsonPath('data.snapshot.order.items.0.name', 'Matcha Latte')
            ->assertJsonPath('data.snapshot.order.summary.grand_total', 35000);
    }

    public function test_pairing_code_is_single_use_and_rejects_expired_codes(): void
    {
        $codeRes = $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->postJson('/api/sales/pos/customer-display/pairing-code')
            ->assertCreated();

        $code = (string) $codeRes->json('data.pairing_code');

        // Pairing pertama berhasil
        $this->postJson('/api/public/customer-display/pair', ['pairing_code' => $code])
            ->assertOk();

        // Pairing kedua dengan kode yang sama ditolak (single-use)
        $this->postJson('/api/public/customer-display/pair', ['pairing_code' => $code])
            ->assertStatus(422);

        // Buat kode baru lalu paksa expired
        $expiredRes = $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA2RawToken)
            ->postJson('/api/sales/pos/customer-display/pairing-code')
            ->assertCreated();

        PosCustomerDisplay::query()
            ->withoutGlobalScopes()
            ->where('id', $expiredRes->json('data.display_id'))
            ->update(['pairing_code_expires_at' => now()->subMinutes(5)]);

        $this->postJson('/api/public/customer-display/pair', [
            'pairing_code' => $expiredRes->json('data.pairing_code'),
        ])->assertStatus(422);
    }

    public function test_broadcast_auth_enforces_exact_device_channel_and_tenant_isolation(): void
    {
        $codeRes = $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->postJson('/api/sales/pos/customer-display/pairing-code')
            ->assertCreated();

        $pairRes = $this->postJson('/api/public/customer-display/pair', [
            'pairing_code' => $codeRes->json('data.pairing_code'),
        ])->assertOk();

        $tabletToken = $this->extractCookieValue($pairRes, PosCustomerDisplayService::COOKIE_NAME);
        $ownChannel = 'private-'.CustomerDisplayUpdated::channelName($this->merchantA->id, $this->deviceA1->id);
        $otherDeviceChannel = 'private-'.CustomerDisplayUpdated::channelName($this->merchantA->id, $this->deviceA2->id);
        $otherMerchantChannel = 'private-'.CustomerDisplayUpdated::channelName($this->merchantB->id, $this->deviceA1->id);

        // Channel milik sendiri → 200 dengan signature HMAC-SHA256 valid
        $socketId = '12345.67890';
        $expectedSig = hash_hmac('sha256', "{$socketId}:{$ownChannel}", 'test-reverb-secret');

        $this->withCredentials()
            ->withUnencryptedCookie(PosCustomerDisplayService::COOKIE_NAME, $tabletToken)
            ->postJson('/api/public/customer-display/broadcasting/auth', [
                'channel_name' => $ownChannel,
                'socket_id' => $socketId,
            ])
            ->assertOk()
            ->assertJson([
                'auth' => "test-reverb-key:{$expectedSig}",
            ]);

        // Channel kasir lain di outlet yang sama → 403
        $this->withCredentials()
            ->withUnencryptedCookie(PosCustomerDisplayService::COOKIE_NAME, $tabletToken)
            ->postJson('/api/public/customer-display/broadcasting/auth', [
                'channel_name' => $otherDeviceChannel,
                'socket_id' => $socketId,
            ])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CFD_BROADCAST_UNAUTHORIZED');

        // Channel merchant lain → 403
        $this->withCredentials()
            ->withUnencryptedCookie(PosCustomerDisplayService::COOKIE_NAME, $tabletToken)
            ->postJson('/api/public/customer-display/broadcasting/auth', [
                'channel_name' => $otherMerchantChannel,
                'socket_id' => $socketId,
            ])
            ->assertForbidden();

        // Tanpa cookie → 403
        $this->withUnencryptedCookie(PosCustomerDisplayService::COOKIE_NAME, '')
            ->postJson('/api/public/customer-display/broadcasting/auth', [
                'channel_name' => $ownChannel,
                'socket_id' => $socketId,
            ])->assertForbidden();
    }

    public function test_suspending_pos_device_disconnects_paired_cfd_and_clears_snapshot(): void
    {
        Event::fake([CustomerDisplayUpdated::class]);

        $codeRes = $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->postJson('/api/sales/pos/customer-display/pairing-code')
            ->assertCreated();

        $pairRes = $this->postJson('/api/public/customer-display/pair', [
            'pairing_code' => $codeRes->json('data.pairing_code'),
        ])->assertOk();

        $tabletToken = $this->extractCookieValue($pairRes, PosCustomerDisplayService::COOKIE_NAME);

        $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->postJson('/api/sales/pos/customer-display/push', [
                'payload' => $this->sampleCartPayload('Roti Bakar', 20000),
            ])
            ->assertOk();

        // Suspend PosDevice 1 → otomatis putuskan CFD
        MerchantContext::set($this->merchantA);
        $this->deviceService->suspend($this->deviceA1->id, $this->ownerA, 'Maintenance');

        Event::assertDispatched(CustomerDisplayUpdated::class, function (CustomerDisplayUpdated $event) {
            return $event->merchantId === $this->merchantA->id
                && $event->posDeviceId === $this->deviceA1->id
                && $event->eventType === 'disconnected';
        });

        // Session tablet kini unpaired & broadcastAuth ditolak
        $this->withCredentials()
            ->withUnencryptedCookie(PosCustomerDisplayService::COOKIE_NAME, $tabletToken)
            ->getJson('/api/public/customer-display/session')
            ->assertOk()
            ->assertJsonPath('data.paired', false)
            ->assertJsonPath('data.snapshot', null);

        $ownChannel = 'private-'.CustomerDisplayUpdated::channelName($this->merchantA->id, $this->deviceA1->id);
        $this->withCredentials()
            ->withUnencryptedCookie(PosCustomerDisplayService::COOKIE_NAME, $tabletToken)
            ->postJson('/api/public/customer-display/broadcasting/auth', [
                'channel_name' => $ownChannel,
                'socket_id' => '111.222',
            ])
            ->assertForbidden();
    }

    public function test_manual_unbind_from_pos_revokes_display_and_updates_status(): void
    {
        Event::fake([CustomerDisplayUpdated::class]);

        $codeRes = $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->postJson('/api/sales/pos/customer-display/pairing-code')
            ->assertCreated();

        $this->postJson('/api/public/customer-display/pair', [
            'pairing_code' => $codeRes->json('data.pairing_code'),
        ])->assertOk();

        $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->getJson('/api/sales/pos/customer-display/status')
            ->assertOk()
            ->assertJsonPath('data.is_paired', true);

        $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->postJson('/api/sales/pos/customer-display/unbind')
            ->assertOk();

        $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->getJson('/api/sales/pos/customer-display/status')
            ->assertOk()
            ->assertJsonPath('data.is_paired', false)
            ->assertJsonPath('data.status', 'unpaired');

        $revokedCount = PosCustomerDisplay::query()
            ->withoutGlobalScopes()
            ->where('pos_device_id', $this->deviceA1->id)
            ->where('status', PosCustomerDisplayStatus::Revoked->value)
            ->count();

        $this->assertSame(1, $revokedCount);
    }

    public function test_push_sanitizes_extra_internal_fields_from_payload(): void
    {
        Event::fake([CustomerDisplayUpdated::class]);

        $payload = $this->sampleCartPayload('Espresso', 22000);
        $payload['order']['items'][0]['cost'] = 5000;
        $payload['order']['items'][0]['margin'] = 17000;
        $payload['internal_secret'] = 'should-be-stripped';

        $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->postJson('/api/sales/pos/customer-display/push', ['payload' => $payload])
            ->assertOk();

        Event::assertDispatched(CustomerDisplayUpdated::class, function (CustomerDisplayUpdated $event) {
            $item = $event->payload['order']['items'][0] ?? [];

            return ! array_key_exists('cost', $item)
                && ! array_key_exists('margin', $item)
                && ! array_key_exists('internal_secret', $event->payload ?? []);
        });
    }

    public function test_backoffice_can_unbind_customer_display_from_pos_device_endpoint(): void
    {
        Event::fake([CustomerDisplayUpdated::class]);

        $codeRes = $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $this->deviceA1RawToken)
            ->postJson('/api/sales/pos/customer-display/pairing-code')
            ->assertCreated();

        $this->postJson('/api/public/customer-display/pair', [
            'pairing_code' => $codeRes->json('data.pairing_code'),
        ])->assertOk();

        // Owner memutuskan tablet CFD lewat endpoint backoffice (tanpa perlu cookie perangkat POS)
        $this->withCredentials()
            ->actingAs($this->ownerA, 'merchant')
            ->postJson("/api/sales/pos/devices/{$this->deviceA1->id}/customer-display/unbind")
            ->assertOk()
            ->assertJsonPath('data.id', $this->deviceA1->id)
            ->assertJsonPath('data.customer_display', null);

        Event::assertDispatched(CustomerDisplayUpdated::class, function (CustomerDisplayUpdated $event) {
            return $event->merchantId === $this->merchantA->id
                && $event->posDeviceId === $this->deviceA1->id
                && $event->eventType === 'disconnected';
        });
    }

    /**
     * @return array<string,mixed>
     */
    private function sampleCartPayload(string $itemName, float $price): array
    {
        return [
            'version' => 1,
            'state' => 'cart',
            'order' => [
                'order_type' => 'takeaway',
                'table_name' => null,
                'customer_name' => 'Andi',
                'voucher_code' => null,
                'items' => [
                    [
                        'key' => '1-1',
                        'name' => $itemName,
                        'variant_name' => 'Regular',
                        'unit_name' => 'Cup',
                        'quantity' => 1,
                        'unit_price' => $price,
                        'discount_amount' => 0,
                        'line_total' => $price,
                        'modifiers' => ['Less Ice'],
                        'bundle_items' => [],
                        'notes' => null,
                    ],
                ],
                'applied_promos' => [],
                'summary' => [
                    'item_count' => 1,
                    'subtotal' => $price,
                    'total_discount' => 0,
                    'service_charge' => 0,
                    'tax_amount' => 0,
                    'rounding_amount' => 0,
                    'grand_total' => $price,
                ],
            ],
            'payment' => null,
            'completed' => null,
        ];
    }

    private function extractCookieValue(TestResponse $response, string $cookieName): string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $cookieName) {
                return (string) $cookie->getValue();
            }
        }

        return '';
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status')->default('active');
            $table->string('logo')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id');
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_owner')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_all_branches')->default(true);
            $table->string('active_session_id', 120)->nullable();
            $table->timestamp('active_session_updated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id');
            $table->string('code', 30);
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('category')->default('business');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('merchant_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('module_id');
            $table->boolean('is_active')->default(true);
            $table->string('source')->default('plan');
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->integer('sort_order')->default(1);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_public')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id');
            $table->foreignId('module_id');
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('plan_id')->nullable();
            $table->string('billing_cycle')->default('monthly');
            $table->string('status')->default('active');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pos_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('branch_id');
            $table->string('code', 40);
            $table->string('name', 120);
            $table->string('status', 20)->default('active');
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('token_prefix', 16)->nullable();
            $table->string('pairing_code_hash', 64)->nullable();
            $table->timestamp('pairing_code_expires_at')->nullable();
            $table->json('device_fingerprint_meta')->nullable();
            $table->string('last_user_agent', 512)->nullable();
            $table->string('last_ip_address', 45)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->foreignId('active_user_id')->nullable();
            $table->string('active_session_id', 120)->nullable();
            $table->timestamp('active_session_touched_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('activated_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable();
            $table->string('revoke_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('pos_device_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('pos_device_id');
            $table->foreignId('user_id')->nullable();
            $table->string('event_type', 60);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('pos_customer_displays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('branch_id');
            $table->foreignId('pos_device_id');
            $table->string('name', 120);
            $table->string('status', 20)->default('pending');
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('pairing_code_hash', 64)->nullable()->index();
            $table->timestamp('pairing_code_expires_at')->nullable();
            $table->json('device_meta')->nullable();
            $table->timestamp('paired_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
    }

    private function seedFixtures(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->merchantA = Merchant::create([
            'name' => 'Kopi Nusantara',
            'slug' => 'kopi-nusantara',
            'status' => 'active',
        ]);

        $this->merchantB = Merchant::create([
            'name' => 'Toko Sebelah',
            'slug' => 'toko-sebelah',
            'status' => 'active',
        ]);

        $salesModule = Module::create([
            'code' => 'sales',
            'name' => 'Sales',
            'category' => 'business',
            'is_active' => true,
        ]);

        DB::table('merchant_modules')->insert([
            'merchant_id' => $this->merchantA->id,
            'module_id' => $salesModule->id,
            'is_active' => true,
            'source' => 'plan',
            'activated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $planId = (int) DB::table('plans')->insertGetId([
            'code' => 'pro',
            'name' => 'Pro',
            'sort_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('plan_modules')->insert([
            'plan_id' => $planId,
            'module_id' => $salesModule->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('subscriptions')->insert([
            'merchant_id' => $this->merchantA->id,
            'plan_id' => $planId,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->branchAId = (int) DB::table('branches')->insertGetId([
            'merchant_id' => $this->merchantA->id,
            'code' => 'CBG-01',
            'name' => 'Cabang Sudirman',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->ownerA = new User([
            'name' => 'Owner A',
            'username' => 'ownera',
            'email' => 'owner-a@example.test',
            'password' => Hash::make('secret123'),
            'is_owner' => true,
            'is_active' => true,
            'is_all_branches' => true,
        ]);
        $this->ownerA->merchant_id = $this->merchantA->id;
        $this->ownerA->save();

        setPermissionsTeamId($this->merchantA->id);
        $role = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => $this->merchantA->id]);
        $perm = Permission::create(['name' => 'sales.pos.access', 'guard_name' => 'merchant']);
        $role->givePermissionTo($perm);
        $this->ownerA->assignRole($role);

        $this->deviceA1RawToken = bin2hex(random_bytes(32));
        $this->deviceA1 = new PosDevice([
            'branch_id' => $this->branchAId,
            'code' => 'POS-01',
            'name' => 'Kasir 1',
            'status' => PosDeviceStatus::Active,
            'activated_at' => now(),
        ]);
        $this->deviceA1->merchant_id = $this->merchantA->id;
        $this->deviceA1->token_hash = hash('sha256', $this->deviceA1RawToken);
        $this->deviceA1->save();

        $this->deviceA2RawToken = bin2hex(random_bytes(32));
        $this->deviceA2 = new PosDevice([
            'branch_id' => $this->branchAId,
            'code' => 'POS-02',
            'name' => 'Kasir 2',
            'status' => PosDeviceStatus::Active,
            'activated_at' => now(),
        ]);
        $this->deviceA2->merchant_id = $this->merchantA->id;
        $this->deviceA2->token_hash = hash('sha256', $this->deviceA2RawToken);
        $this->deviceA2->save();
    }
}
