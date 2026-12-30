<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Http\Middleware\EnsureSingleActiveSession;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Addon;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\Module;
use Modules\Merchant\Models\Plan;
use Modules\Merchant\Models\Subscription;
use Modules\Merchant\Services\AddonService;
use Modules\Merchant\Services\SubscriptionUsageService;
use Modules\Sales\Enums\PosDeviceStatus;
use Modules\Sales\Http\Middleware\EnsureRegisteredPosDevice;
use Modules\Sales\Models\CashierShift;
use Modules\Sales\Models\PosDevice;
use Modules\Sales\Models\PosDeviceEvent;
use Modules\Sales\Services\PosDeviceResolver;
use Modules\Sales\Services\PosDeviceService;
use Modules\Sales\Support\PosDeviceContext;
use Modules\User\Models\User;
use Modules\User\Services\SingleSessionService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PosDeviceAndSingleSessionTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private User $cashierA;

    private User $cashierA2;

    private User $ownerB;

    private PosDeviceService $deviceService;

    private PosDeviceResolver $deviceResolver;

    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();
        PosDeviceContext::clear();
        Cache::flush();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        $this->seedFixtures();

        $this->deviceService = app(PosDeviceService::class);
        $this->deviceResolver = app(PosDeviceResolver::class);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        PosDeviceContext::clear();
        Cache::flush();
        parent::tearDown();
    }

    public function test_plan_quota_and_extra_pos_device_addon_limit_creation_and_usage_summary(): void
    {
        // Merchant A pada paket Free (max_pos_devices = 1)
        MerchantContext::set($this->merchantA);
        $this->actingAs($this->ownerA, 'merchant');

        // 1. Buat Kasir 1 sukses
        $first = $this->deviceService->create([
            'branch_id' => 1,
            'name' => 'Kasir 1',
        ], $this->ownerA);

        $this->assertSame('POS-01', $first['device']->code);
        $this->assertSame('Kasir 1', $first['device']->name);
        $this->assertSame(PosDeviceStatus::Pending, $first['device']->status);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $first['pairing_code']);

        // Pastikan pairing code di DB hanya tersimpan dalam bentuk SHA-256 hash (bukan plaintext)
        $rawRow = DB::table('pos_devices')->where('id', $first['device']->id)->first();
        $this->assertNotSame($first['pairing_code'], $rawRow->pairing_code_hash);
        $this->assertSame(64, strlen((string) $rawRow->pairing_code_hash));

        // 2. Buat Kasir 2 ditolak karena kuota Free = 1 sudah penuh
        try {
            $this->deviceService->create([
                'branch_id' => 1,
                'name' => 'Kasir 2',
            ], $this->ownerA);
            $this->fail('Seharusnya ditolak karena kuota perangkat kasir penuh.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('device', $e->errors());
        }

        // 3. Unbind tidak memakan kuota tambahan
        $unbound = $this->deviceService->unbind($first['device']->id, $this->ownerA, 'Ganti PC');
        $this->assertNotSame($first['pairing_code'], $unbound['pairing_code']);
        $quotaBeforeAddon = $this->deviceService->quotaSummary($this->merchantA);
        $this->assertSame(1, $quotaBeforeAddon['used']);
        $this->assertSame(1, $quotaBeforeAddon['limit']);

        // 4. Tambah Add-on extra_pos_device (+1) -> kuota menjadi 2
        $addon = Addon::query()->where('code', 'extra_pos_device')->firstOrFail();
        app(AddonService::class)->purchase($this->merchantA, $addon, 1, 'monthly');

        $usage = collect(app(SubscriptionUsageService::class)->getUsageSummary($this->merchantA))->keyBy('key');
        $this->assertSame(1, $usage['max_pos_devices']['used']);
        $this->assertSame(1, $usage['max_pos_devices']['base_limit']);
        $this->assertSame(1, $usage['max_pos_devices']['extra_limit']);
        $this->assertSame(2, $usage['max_pos_devices']['effective_limit']);

        // 5. Buat Kasir 2 sekarang sukses!
        $second = $this->deviceService->create([
            'branch_id' => 1,
            'name' => 'Kasir 2',
        ], $this->ownerA);
        $this->assertSame('POS-02', $second['device']->code);

        // 6. Revoke Kasir 2 membebaskan 1 slot kuota
        $revoked = $this->deviceService->revoke($second['device']->id, $this->ownerA, 'Rusak permanen');
        $this->assertSame(PosDeviceStatus::Revoked, $revoked->status);
        $quotaAfterRevoke = $this->deviceService->quotaSummary($this->merchantA);
        $this->assertSame(1, $quotaAfterRevoke['used']);
        $this->assertSame(1, $quotaAfterRevoke['remaining']);
    }

    public function test_activation_auto_detects_device_on_login_and_persists_across_cashier_shift_handover(): void
    {
        $this->upgradeMerchantPlan($this->merchantA, 'basic'); // limit 2

        // Owner buat slot Kasir 1 via HTTP API
        $createRes = $this->actingAs($this->ownerA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->postJson('/api/sales/pos/devices', [
                'branch_id' => 1,
                'name' => 'Kasir 1',
            ]);

        $createRes->assertCreated();
        $pairingCode = (string) $createRes->json('data.pairing_code');
        $deviceId = (int) $createRes->json('data.device.id');

        // Kasir A mengaktifkan perangkat fisik Kasir 1 menggunakan kode pairing
        $activateRes = $this->actingAs($this->cashierA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0.0.0 Safari/537.36')
            ->postJson('/api/sales/pos/devices/activate', [
                'pairing_code' => $pairingCode,
            ]);

        $activateRes->assertOk()
            ->assertJsonPath('data.current_device.is_registered', true)
            ->assertJsonPath('data.current_device.code', 'POS-01')
            ->assertJsonPath('data.current_device.name', 'Kasir 1')
            ->assertCookie(PosDeviceResolver::COOKIE_NAME);

        // Ekstrak nilai cookie mentah dari response untuk simulasi browser fisik Kasir 1
        $cookie = collect($activateRes->headers->getCookies())
            ->first(fn ($c) => $c->getName() === PosDeviceResolver::COOKIE_NAME);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());

        // Kode pairing bersifat single-use (pemakaian ulang wajib ditolak 422)
        $reuseRes = $this->actingAs($this->cashierA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->postJson('/api/sales/pos/devices/activate', [
                'pairing_code' => $pairingCode,
            ]);
        $reuseRes->assertStatus(422);

        // Ambil token mentah dari PosDeviceService test helper via quickRegister untuk HTTP test stateful cookie
        $deviceRow = PosDevice::withoutGlobalScopes()->findOrFail($deviceId);
        $this->assertSame(PosDeviceStatus::Active, $deviceRow->status);
        $this->assertNotNull($deviceRow->token_hash);
        $this->assertNull($deviceRow->pairing_code_hash);

        // Simulasi: Kasir A login di perangkat Kasir 1 -> otomatis terdeteksi Kasir 1!
        $rawToken = 'jvd_'.bin2hex(random_bytes(32));
        DB::table('pos_devices')->where('id', $deviceId)->update([
            'token_hash' => hash('sha256', $rawToken),
        ]);

        $loginA = $this->withCredentials()
            ->withHeader('Origin', 'http://localhost')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0 Safari/537.36')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $rawToken)
            ->postJson('/api/auth/login', [
                'username' => 'kasir_a',
                'password' => 'Password123!',
            ]);

        $loginA->assertOk()
            ->assertJsonPath('data.pos_device.is_registered', true)
            ->assertJsonPath('data.pos_device.code', 'POS-01')
            ->assertJsonPath('data.pos_device.name', 'Kasir 1')
            ->assertJsonPath('data.pos_device.branch_id', 1);

        // Kasir A buka shift di Kasir 1 -> sukses dan pos_device_id tersimpan otomatis
        $openShiftRes = $this->withCredentials()
            ->withHeader('Origin', 'http://localhost')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0 Safari/537.36')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $rawToken)
            ->postJson('/api/sales/shifts/open', [
                'branch_id' => 1,
                'opening_cash' => 200000,
            ]);

        $openShiftRes->assertCreated()
            ->assertJsonPath('data.pos_device_id', $deviceId)
            ->assertJsonPath('data.pos_device.name', 'Kasir 1');

        $shiftId = (int) $openShiftRes->json('data.id');
        $this->assertSame($deviceId, (int) CashierShift::withoutGlobalScopes()->findOrFail($shiftId)->pos_device_id);

        // Kasir A logout, lalu Kasir A2 login di browser fisik yang sama -> tetap terdeteksi Kasir 1!
        $this->withCredentials()
            ->withHeader('Origin', 'http://localhost')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $rawToken)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $loginA2 = $this->withCredentials()
            ->withHeader('Origin', 'http://localhost')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0 Safari/537.36')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $rawToken)
            ->postJson('/api/auth/login', [
                'username' => 'kasir_a2',
                'password' => 'Password123!',
            ]);

        $loginA2->assertOk()
            ->assertJsonPath('data.pos_device.is_registered', true)
            ->assertJsonPath('data.pos_device.name', 'Kasir 1');
    }

    public function test_unregistered_suspended_revoked_and_mismatched_devices_are_blocked_from_pos(): void
    {
        // 1. Tanpa cookie device -> ditolak 403 POS_DEVICE_NOT_REGISTERED
        $this->actingAs($this->cashierA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->postJson('/api/sales/shifts/open', [
                'branch_id' => 1,
                'opening_cash' => 100000,
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'POS_DEVICE_NOT_REGISTERED');

        // 2. Endpoint POS catalog tanpa device terdaftar -> ditolak 403
        $this->actingAs($this->ownerA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->getJson('/api/sales/pos/catalog?branch_id=1')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'POS_DEVICE_NOT_REGISTERED');

        // 3. Backoffice endpoints (GET /api/sales/shifts, GET /api/sales/pos/options) tetap dapat diakses tanpa device terdaftar
        $this->actingAs($this->ownerA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->getJson('/api/sales/pos/options')
            ->assertOk()
            ->assertJsonPath('data.current_device.is_registered', false);

        // 4. Daftarkan Kasir 1 untuk Cabang 1
        MerchantContext::set($this->merchantA);
        $rawToken = 'jvd_'.bin2hex(random_bytes(32));
        $device = new PosDevice([
            'branch_id' => 1,
            'code' => 'POS-01',
            'name' => 'Kasir 1',
            'status' => PosDeviceStatus::Active->value,
            'token_prefix' => substr($rawToken, 0, 12),
            'device_fingerprint_meta' => ['os_family' => 'windows', 'browser_family' => 'chrome', 'device_type' => 'desktop'],
            'activated_at' => now(),
        ]);
        $device->merchant_id = $this->merchantA->id;
        $device->token_hash = hash('sha256', $rawToken);
        $device->save();

        // 5. Mencoba pakai Kasir 1 (Cabang 1) untuk transaksi Cabang 3 -> ditolak 403 POS_DEVICE_BRANCH_MISMATCH
        $this->actingAs($this->ownerA, 'merchant')
            ->withCredentials()
            ->withHeader('Origin', 'http://localhost')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $rawToken)
            ->postJson('/api/sales/shifts/open', [
                'branch_id' => 3,
                'opening_cash' => 100000,
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'POS_DEVICE_BRANCH_MISMATCH');

        // 6. Lonjakan OS/Browser ekstrem (cookie Windows Chrome dicopy ke Android Safari) -> 403 POS_DEVICE_FINGERPRINT_MISMATCH + audit log
        $this->actingAs($this->ownerA, 'merchant')
            ->withCredentials()
            ->withHeader('Origin', 'http://localhost')
            ->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $rawToken)
            ->postJson('/api/sales/shifts/open', [
                'branch_id' => 1,
                'opening_cash' => 100000,
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'POS_DEVICE_FINGERPRINT_MISMATCH');

        $this->assertTrue(
            PosDeviceEvent::withoutGlobalScopes()
                ->where('pos_device_id', $device->id)
                ->where('event_type', 'anomaly_detected')
                ->exists()
        );

        // 7. Suspend device -> ditolak 403 POS_DEVICE_SUSPENDED
        MerchantContext::set($this->merchantA);
        $this->deviceService->suspend($device->id, $this->ownerA, 'Audit stok');
        $this->actingAs($this->ownerA, 'merchant')
            ->withCredentials()
            ->withHeader('Origin', 'http://localhost')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $rawToken)
            ->postJson('/api/sales/shifts/open', [
                'branch_id' => 1,
                'opening_cash' => 100000,
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'POS_DEVICE_SUSPENDED');

        // 8. Resume -> aktif lagi, lalu Revoke -> ditolak 403 POS_DEVICE_NOT_REGISTERED (token_hash dihapus)
        MerchantContext::set($this->merchantA);
        $this->deviceService->resume($device->id, $this->ownerA);
        $this->deviceService->revoke($device->id, $this->ownerA, 'Perangkat dijual');
        $this->actingAs($this->ownerA, 'merchant')
            ->withCredentials()
            ->withHeader('Origin', 'http://localhost')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $rawToken)
            ->postJson('/api/sales/shifts/open', [
                'branch_id' => 1,
                'opening_cash' => 100000,
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'POS_DEVICE_NOT_REGISTERED');
    }

    public function test_concurrent_cookie_clone_conflict_is_detected_and_blocked(): void
    {
        MerchantContext::set($this->merchantA);
        $rawToken = 'jvd_'.bin2hex(random_bytes(32));

        // Simulasikan Kasir A sedang aktif dengan sesi live S1 di Kasir 1
        $this->cashierA->active_session_id = 'live-session-kasir-a';
        $this->cashierA->save();

        $device = new PosDevice([
            'branch_id' => 1,
            'code' => 'POS-01',
            'name' => 'Kasir 1',
            'status' => PosDeviceStatus::Active->value,
            'token_prefix' => substr($rawToken, 0, 12),
            'device_fingerprint_meta' => ['os_family' => 'windows', 'browser_family' => 'chrome', 'device_type' => 'desktop'],
            'active_user_id' => $this->cashierA->id,
            'active_session_id' => 'live-session-kasir-a',
            'active_session_touched_at' => now(),
            'activated_at' => now(),
        ]);
        $device->merchant_id = $this->merchantA->id;
        $device->token_hash = hash('sha256', $rawToken);
        $device->save();

        // Kasir A2 dengan sesi live berbeda mencoba menggunakan cookie hasil clone di waktu bersamaan
        $request = Request::create('/api/sales/pos/catalog', 'GET', ['branch_id' => 1]);
        $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0');
        $request->cookies->set(PosDeviceResolver::COOKIE_NAME, $rawToken);
        $session = new Store('test', new ArraySessionHandler(120), 'cloned-session-kasir-a2');
        $session->start();
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $this->cashierA2);

        $middleware = app(EnsureRegisteredPosDevice::class);
        $response = $middleware->handle($request, fn () => response()->json(['ok' => true]));

        $this->assertSame(403, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true);
        $this->assertSame('POS_DEVICE_SESSION_CONFLICT', $payload['error']['code']);
        $this->assertTrue(
            PosDeviceEvent::withoutGlobalScopes()
                ->where('pos_device_id', $device->id)
                ->where('event_type', 'clone_suspected')
                ->exists()
        );
    }

    public function test_single_active_session_logs_out_previous_device_and_supports_force_logout(): void
    {
        $singleSession = app(SingleSessionService::class);
        $middleware = app(EnsureSingleActiveSession::class);

        $sid1 = str_repeat('a', 40);
        $sid2 = str_repeat('b', 40);
        $sidCashier = str_repeat('c', 40);

        // 1. User (termasuk Owner) login di Perangkat 1 (sesi S1)
        $req1 = Request::create('/api/auth/login', 'POST');
        $session1 = new Store('test', new ArraySessionHandler(120), $sid1);
        $session1->start();
        $req1->setLaravelSession($session1);

        $singleSession->registerLoginSession($this->ownerA, $req1, null);
        $this->ownerA->refresh();
        $this->assertSame($sid1, $this->ownerA->active_session_id);

        // Sesi S1 valid
        $check1 = Request::create('/api/auth/session-check', 'GET');
        $check1->setLaravelSession($session1);
        $check1->setUserResolver(fn () => $this->ownerA->fresh());
        $res1 = $middleware->handle($check1, fn () => response()->json(['success' => true]));
        $this->assertSame(200, $res1->getStatusCode());

        // 2. Owner login di Perangkat 2 (sesi S2) -> active_session_id berpindah ke S2
        $req2 = Request::create('/api/auth/login', 'POST');
        $session2 = new Store('test', new ArraySessionHandler(120), $sid2);
        $session2->start();
        $req2->setLaravelSession($session2);

        $singleSession->registerLoginSession($this->ownerA->fresh(), $req2, null);
        $this->ownerA->refresh();
        $this->assertSame($sid2, $this->ownerA->active_session_id);

        // 3. Request berikutnya dari Perangkat 1 (S1) langsung ditendang 401 SESSION_REPLACED!
        $kickedReq = Request::create('/api/auth/session-check', 'GET');
        $kickedReq->setLaravelSession($session1);
        $kickedReq->setUserResolver(fn () => $this->ownerA->fresh());
        $kickedRes = $middleware->handle($kickedReq, fn () => response()->json(['success' => true]));

        $this->assertSame(401, $kickedRes->getStatusCode());
        $kickedBody = json_decode((string) $kickedRes->getContent(), true);
        $this->assertSame('SESSION_REPLACED', $kickedBody['error']['code']);

        // 4. Perangkat 2 (S2) tetap berjalan normal
        $check2 = Request::create('/api/auth/session-check', 'GET');
        $check2->setLaravelSession($session2);
        $check2->setUserResolver(fn () => $this->ownerA->fresh());
        $res2 = $middleware->handle($check2, fn () => response()->json(['success' => true]));
        $this->assertSame(200, $res2->getStatusCode());

        // 5. Force Logout oleh Owner terhadap Kasir A via HTTP endpoint -> sesi Kasir A langsung 401 SESSION_FORCE_LOGGED_OUT
        $cashierSession = new Store('test', new ArraySessionHandler(120), $sidCashier);
        $cashierSession->start();
        $reqCashier = Request::create('/api/auth/login', 'POST');
        $reqCashier->setLaravelSession($cashierSession);
        $singleSession->registerLoginSession($this->cashierA, $reqCashier, null);

        $this->actingAs($this->ownerA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->postJson("/api/users/{$this->cashierA->id}/force-logout")
            ->assertOk()
            ->assertJsonPath('data.has_active_session', false);

        $forcedReq = Request::create('/api/auth/session-check', 'GET');
        $forcedReq->setLaravelSession($cashierSession);
        $forcedReq->setUserResolver(fn () => $this->cashierA->fresh());
        $forcedRes = $middleware->handle($forcedReq, fn () => response()->json(['success' => true]));

        $this->assertSame(401, $forcedRes->getStatusCode());
        $forcedBody = json_decode((string) $forcedRes->getContent(), true);
        $this->assertSame('SESSION_FORCE_LOGGED_OUT', $forcedBody['error']['code']);
    }

    public function test_auth_rbac_cross_merchant_isolation_and_module_entitlement_four_pillars(): void
    {
        // Pillar 1: Unauthenticated -> 401
        $this->getJson('/api/sales/pos/devices')->assertStatus(401);

        // Pillar 2: Cashier tanpa izin sales.device.manage tidak boleh buat device -> 403
        $this->actingAs($this->cashierA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->postJson('/api/sales/pos/devices', [
                'branch_id' => 1,
                'name' => 'Kasir Ilegal',
            ])
            ->assertStatus(403);

        // Pillar 3: Cross-Merchant Isolation
        MerchantContext::set($this->merchantB);
        $rawTokenB = 'jvd_'.bin2hex(random_bytes(32));
        $deviceB = new PosDevice([
            'branch_id' => 2,
            'code' => 'POS-01',
            'name' => 'Kasir B1',
            'status' => PosDeviceStatus::Active->value,
            'token_prefix' => substr($rawTokenB, 0, 12),
            'activated_at' => now(),
        ]);
        $deviceB->merchant_id = $this->merchantB->id;
        $deviceB->token_hash = hash('sha256', $rawTokenB);
        $deviceB->save();
        MerchantContext::clear();

        // Owner Merchant A tidak boleh melihat atau mencabut device Merchant B -> 404
        $this->actingAs($this->ownerA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->getJson("/api/sales/pos/devices/{$deviceB->id}")
            ->assertStatus(404);

        $this->actingAs($this->ownerA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->postJson("/api/sales/pos/devices/{$deviceB->id}/revoke")
            ->assertStatus(404);

        // Cookie device milik Merchant B dipakai user Merchant A -> ditolak 403 POS_DEVICE_NOT_REGISTERED (nol kebocoran data)
        $this->actingAs($this->ownerA, 'merchant')
            ->withCredentials()
            ->withHeader('Origin', 'http://localhost')
            ->withUnencryptedCookie(PosDeviceResolver::COOKIE_NAME, $rawTokenB)
            ->postJson('/api/sales/shifts/open', [
                'branch_id' => 1,
                'opening_cash' => 50000,
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'POS_DEVICE_NOT_REGISTERED')
            ->assertJsonPath('error.details.device.id', null);

        // Pillar 4: Module Entitlement — nonaktifkan modul sales pada Merchant A -> 403 MODULE_NOT_ENTITLED
        DB::table('merchant_modules')
            ->where('merchant_id', $this->merchantA->id)
            ->update(['is_active' => false]);
        DB::table('plan_modules')->delete();
        Cache::flush();

        $this->actingAs($this->ownerA, 'merchant')
            ->withHeader('Origin', 'http://localhost')
            ->getJson('/api/sales/pos/devices')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    private function upgradeMerchantPlan(Merchant $merchant, string $planCode): void
    {
        $planId = DB::table('plans')->where('code', $planCode)->value('id');
        DB::table('subscriptions')
            ->where('merchant_id', $merchant->id)
            ->update(['plan_id' => $planId]);
    }

    private function createSchema(): void
    {
        foreach ([
            'pos_device_events',
            'cashier_shift_movements',
            'cashier_shifts',
            'pos_devices',
            'sales_document_sequences',
            'sales_payments',
            'sales_transactions',
            'customers',
            'categories',
            'products',
            'model_has_permissions',
            'model_has_roles',
            'role_has_permissions',
            'permissions',
            'roles',
            'user_branches',
            'user_warehouses',
            'branch_warehouses',
            'branches',
            'warehouses',
            'merchant_modules',
            'merchant_addons',
            'addon_prices',
            'addons',
            'subscriptions',
            'plan_limits',
            'plan_modules',
            'plans',
            'modules',
            'users',
            'merchants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('ulid')->nullable()->unique();
            $table->string('name');
            $table->string('slug')->nullable()->unique();
            $table->string('email')->nullable();
            $table->string('currency')->default('IDR');
            $table->string('timezone')->default('Asia/Jakarta');
            $table->string('status')->default('active');
            $table->string('industry_package_code')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('category')->default('business');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_public')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
            $table->timestamps();
        });

        Schema::create('plan_limits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('limit_key');
            $table->integer('limit_value');
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id');
            $table->string('billing_cycle')->default('monthly');
            $table->string('status')->default('active');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('addons', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type');
            $table->string('target_limit_key')->nullable();
            $table->integer('bundle_quantity')->nullable();
            $table->unsignedBigInteger('module_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('addon_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('addon_id');
            $table->string('billing_cycle');
            $table->decimal('price', 15, 2);
            $table->string('currency')->default('IDR');
            $table->timestamp('valid_from');
            $table->timestamp('valid_to')->nullable();
            $table->timestamps();
        });

        Schema::create('merchant_addons', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('addon_id');
            $table->integer('quantity')->default(1);
            $table->boolean('is_active')->default(true);
            $table->decimal('price_snapshot', 15, 2)->default(0);
            $table->string('currency_snapshot')->default('IDR');
            $table->string('billing_cycle_snapshot')->default('monthly');
            $table->unsignedBigInteger('addon_price_id')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('merchant_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('module_id');
            $table->boolean('is_active')->default(true);
            $table->string('source')->default('plan');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_system_outlet')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->unsignedBigInteger('primary_warehouse_id')->nullable();
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('avatar')->nullable();
            $table->string('password');
            $table->string('pos_pin')->nullable();
            $table->boolean('pos_pin_enabled')->default(false);
            $table->timestamp('pos_pin_updated_at')->nullable();
            $table->boolean('is_owner')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_all_branches')->default(false);
            $table->unsignedBigInteger('current_active_branch')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->string('active_session_id', 128)->nullable();
            $table->unsignedBigInteger('active_session_device_id')->nullable();
            $table->timestamp('active_session_started_at')->nullable();
            $table->string('active_session_ip', 45)->nullable();
            $table->string('active_session_user_agent', 512)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
            $table->timestamps();
        });

        Schema::create('user_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->string('group')->nullable();
            $table->string('display_name')->nullable();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->string('description')->nullable();
            $table->string('guard_name');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('pos_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('code', 32);
            $table->string('name', 100);
            $table->string('status', 20)->default('pending');
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('token_prefix', 16)->nullable();
            $table->string('pairing_code_hash', 64)->nullable();
            $table->timestamp('pairing_code_expires_at')->nullable();
            $table->json('device_fingerprint_meta')->nullable();
            $table->string('last_user_agent', 512)->nullable();
            $table->string('last_ip_address', 45)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedBigInteger('active_user_id')->nullable();
            $table->string('active_session_id', 128)->nullable();
            $table->timestamp('active_session_touched_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->unsignedBigInteger('activated_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->string('revoke_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('pos_device_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('pos_device_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event_type', 40);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('sales_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('doc_type', 32);
            $table->string('period', 16);
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();
        });

        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('pos_device_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->string('shift_number', 50);
            $table->string('status', 20)->default('open');
            $table->decimal('opening_cash', 15, 2)->default(0);
            $table->decimal('expected_cash', 15, 2)->nullable();
            $table->decimal('actual_cash', 15, 2)->nullable();
            $table->decimal('variance', 15, 2)->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('cashier_shift_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('cashier_shift_id');
            $table->string('type', 20);
            $table->decimal('amount', 15, 2);
            $table->string('reason');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->unsignedBigInteger('pos_device_id')->nullable();
            $table->string('status')->default('completed');
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->decimal('change_amount', 15, 2)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->timestamp('sold_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->string('payment_method', 30)->default('cash');
            $table->decimal('amount', 15, 2)->default(0);
            $table->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        $salesModule = Module::create([
            'code' => 'sales',
            'name' => 'Penjualan & POS',
            'category' => 'business',
            'is_active' => true,
        ]);

        $freePlan = Plan::create(['code' => 'free', 'name' => 'Free', 'sort_order' => 1, 'is_active' => true, 'is_public' => true]);
        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'sort_order' => 2, 'is_active' => true, 'is_public' => true]);
        $proPlan = Plan::create(['code' => 'pro', 'name' => 'Pro', 'sort_order' => 3, 'is_active' => true, 'is_public' => true]);
        $entPlan = Plan::create(['code' => 'enterprise', 'name' => 'Enterprise', 'sort_order' => 4, 'is_active' => true, 'is_public' => true]);

        DB::table('plan_limits')->insert([
            ['plan_id' => $freePlan->id, 'limit_key' => 'max_pos_devices', 'limit_value' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['plan_id' => $basicPlan->id, 'limit_key' => 'max_pos_devices', 'limit_value' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['plan_id' => $proPlan->id, 'limit_key' => 'max_pos_devices', 'limit_value' => 5, 'created_at' => now(), 'updated_at' => now()],
            ['plan_id' => $entPlan->id, 'limit_key' => 'max_pos_devices', 'limit_value' => -1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('plan_modules')->insert([
            ['plan_id' => $freePlan->id, 'module_id' => $salesModule->id, 'created_at' => now(), 'updated_at' => now()],
            ['plan_id' => $basicPlan->id, 'module_id' => $salesModule->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $addon = Addon::create([
            'code' => 'extra_pos_device',
            'name' => 'Tambahan Perangkat Kasir (POS)',
            'type' => 'per_unit',
            'target_limit_key' => 'max_pos_devices',
            'is_active' => true,
        ]);

        DB::table('addon_prices')->insert([
            ['addon_id' => $addon->id, 'billing_cycle' => 'monthly', 'price' => 35000, 'currency' => 'IDR', 'valid_from' => now()->subDay(), 'valid_to' => null, 'created_at' => now(), 'updated_at' => now()],
            ['addon_id' => $addon->id, 'billing_cycle' => 'yearly', 'price' => 350000, 'currency' => 'IDR', 'valid_from' => now()->subDay(), 'valid_to' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Toko A', 'slug' => 'toko-a', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Toko B', 'slug' => 'toko-b', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->merchantA = Merchant::findOrFail(1);
        $this->merchantB = Merchant::findOrFail(2);

        Subscription::create([
            'merchant_id' => 1,
            'plan_id' => $freePlan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        Subscription::create([
            'merchant_id' => 2,
            'plan_id' => $basicPlan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        DB::table('merchant_modules')->insert([
            ['merchant_id' => 1, 'module_id' => $salesModule->id, 'is_active' => true, 'source' => 'plan', 'activated_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => 2, 'module_id' => $salesModule->id, 'is_active' => true, 'source' => 'plan', 'activated_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Outlet A1', 'is_system_outlet' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Outlet B1', 'is_system_outlet' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Outlet A3', 'is_system_outlet' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'CBG-01', 'name' => 'Cabang Pusat A', 'primary_warehouse_id' => 1, 'is_main' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 2, 'code' => 'CBG-B1', 'name' => 'Cabang Pusat B', 'primary_warehouse_id' => 2, 'is_main' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'merchant_id' => 1, 'code' => 'CBG-03', 'name' => 'Cabang Kedua A', 'primary_warehouse_id' => 3, 'is_main' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $password = Hash::make('Password123!');
        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Owner A', 'username' => 'owner_a', 'email' => 'owner-a@test.id', 'password' => $password, 'is_owner' => true, 'is_active' => true, 'is_all_branches' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Kasir A', 'username' => 'kasir_a', 'email' => 'kasir-a@test.id', 'password' => $password, 'is_owner' => false, 'is_active' => true, 'is_all_branches' => false, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Kasir A2', 'username' => 'kasir_a2', 'email' => 'kasir-a2@test.id', 'password' => $password, 'is_owner' => false, 'is_active' => true, 'is_all_branches' => false, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 4, 'merchant_id' => 2, 'name' => 'Owner B', 'username' => 'owner_b', 'email' => 'owner-b@test.id', 'password' => $password, 'is_owner' => true, 'is_active' => true, 'is_all_branches' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('user_branches')->insert([
            ['merchant_id' => 1, 'user_id' => 2, 'branch_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => 1, 'user_id' => 3, 'branch_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->ownerA = User::withoutGlobalScopes()->findOrFail(1);
        $this->cashierA = User::withoutGlobalScopes()->findOrFail(2);
        $this->cashierA2 = User::withoutGlobalScopes()->findOrFail(3);
        $this->ownerB = User::withoutGlobalScopes()->findOrFail(4);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['sales.pos.access', 'sales.device.view', 'sales.device.manage', 'sales.shift.manage', 'sales.view', 'core.user.update'] as $permName) {
            Permission::create(['name' => $permName, 'guard_name' => 'merchant']);
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $ownerRoleA = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $kasirRoleA = Role::create(['name' => 'kasir', 'guard_name' => 'merchant', 'merchant_id' => 1]);
        $kasirRoleA->givePermissionTo(['sales.pos.access', 'sales.view']);
        $this->ownerA->assignRole($ownerRoleA);
        $this->cashierA->assignRole($kasirRoleA);
        $this->cashierA2->assignRole($kasirRoleA);

        app(PermissionRegistrar::class)->setPermissionsTeamId(2);
        $ownerRoleB = Role::create(['name' => 'owner', 'guard_name' => 'merchant', 'merchant_id' => 2]);
        $this->ownerB->assignRole($ownerRoleB);

        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    }
}
