<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Enums\ReasonCategory;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\MerchantModule;
use Modules\Merchant\Models\Module;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ReasonCodeMasterTest extends TestCase
{
    private Module $settingModule;

    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires isolated in-memory SQLite database.');
        }

        $this->createSchema();
        $this->seedPermissionsAndModule();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        $tables = [
            'reason_codes',
            'role_has_permissions',
            'model_has_roles',
            'model_has_permissions',
            'roles',
            'permissions',
            'merchant_modules',
            'subscriptions',
            'plan_modules',
            'plans',
            'modules',
            'users',
            'merchants',
        ];

        Schema::disableForeignKeyConstraints();
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('email')->nullable();
            $table->string('status')->default('active');
            $table->string('industry_package_code')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_all_branches')->default(true);
            $table->unsignedBigInteger('current_active_branch')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('category')->default('core');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id');
            $table->string('status')->default('active');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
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

        Schema::create('reason_codes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code', 32);
            $table->string('name', 120);
            $table->string('category', 32);
            $table->boolean('requires_note')->default(false);
            $table->boolean('requires_approval')->default(false);
            $table->boolean('affects_inventory')->default(false);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('description', 255)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['merchant_id', 'code'], 'reason_codes_merchant_code_unique');
        });
    }

    private function seedPermissionsAndModule(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->settingModule = Module::create([
            'code' => 'setting',
            'name' => 'Settings',
            'category' => 'core',
            'is_active' => true,
        ]);

        foreach (['core.setting.view', 'core.setting.update'] as $perm) {
            Permission::create([
                'name' => $perm,
                'guard_name' => 'merchant',
            ]);
        }
    }

    private function createMerchantWithUser(string $roleName = 'owner', bool $enableSettingModule = true): array
    {
        $suffix = Str::lower(Str::random(6));
        $merchant = Merchant::create([
            'code' => 'M-'.strtoupper($suffix),
            'name' => 'Merchant '.$suffix,
            'slug' => 'merchant-'.$suffix,
            'email' => "merchant-{$suffix}@example.test",
            'status' => 'active',
        ]);

        if ($enableSettingModule) {
            MerchantModule::create([
                'merchant_id' => $merchant->id,
                'module_id' => $this->settingModule->id,
                'is_active' => true,
                'activated_at' => now(),
            ]);
        }

        Cache::flush();

        $user = User::create([
            'merchant_id' => $merchant->id,
            'name' => 'User '.$suffix,
            'email' => "user-{$suffix}@example.test",
            'password' => Hash::make('password'),
            'is_active' => true,
            'is_all_branches' => true,
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($merchant->id);
        $role = Role::create([
            'merchant_id' => $merchant->id,
            'name' => $roleName,
            'guard_name' => 'merchant',
        ]);

        if ($roleName === 'owner') {
            $role->givePermissionTo(['core.setting.view', 'core.setting.update']);
        }
        $user->assignRole($role);

        return [$merchant, $user];
    }

    public function test_unauthenticated_and_unauthorized_access_are_blocked(): void
    {
        $this->getJson('/api/reason-codes')->assertStatus(401);
        $this->getJson('/api/reason-codes/options')->assertStatus(401);

        [$merchant, $staff] = $this->createMerchantWithUser('cashier', true);

        $this->actingAs($staff, 'merchant')
            ->getJson('/api/reason-codes')
            ->assertStatus(403);

        $this->actingAs($staff, 'merchant')
            ->postJson('/api/reason-codes', [
                'code' => 'TEST-01',
                'name' => 'Alasan Test',
                'category' => ReasonCategory::StockAdjustment->value,
            ])
            ->assertStatus(403);

        // Endpoint options tetap boleh diakses staf terautentikasi (mis. kasir/gudang)
        $this->actingAs($staff, 'merchant')
            ->getJson('/api/reason-codes/options?category=stock_write_off')
            ->assertOk()
            ->assertJsonPath('success', true);

        // Merchant tanpa modul setting ditolak 403 MODULE_NOT_ENTITLED
        [, $ownerNoModule] = $this->createMerchantWithUser('owner', false);
        $this->actingAs($ownerNoModule, 'merchant')
            ->getJson('/api/reason-codes')
            ->assertStatus(403);
    }

    public function test_owner_can_seed_create_filter_update_and_delete_reason_codes(): void
    {
        [$merchant, $owner] = $this->createMerchantWithUser('owner', true);

        // Seed defaults idempoten
        $seedRes = $this->actingAs($owner, 'merchant')
            ->postJson('/api/reason-codes/seed-defaults')
            ->assertOk()
            ->assertJsonPath('success', true);

        $seededCount = count($seedRes->json('data'));
        $this->assertGreaterThanOrEqual(15, $seededCount);

        // Panggil ulang tidak menduplikasi
        $seedAgain = $this->actingAs($owner, 'merchant')
            ->postJson('/api/reason-codes/seed-defaults')
            ->assertOk();
        $this->assertCount($seededCount, $seedAgain->json('data'));

        // Create baru dengan normalisasi kode ke uppercase
        $createRes = $this->actingAs($owner, 'merchant')
            ->postJson('/api/reason-codes', [
                'code' => 'wo-custom-01',
                'name' => 'Sampel Uji Mutu QC',
                'category' => ReasonCategory::StockWriteOff->value,
                'requires_note' => true,
                'requires_approval' => true,
                'affects_inventory' => true,
                'description' => 'Pengambilan sampel laboratorium internal.',
                'sort_order' => 10,
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'WO-CUSTOM-01')
            ->assertJsonPath('data.category', 'stock_write_off')
            ->assertJsonPath('data.category_label', 'Pemusnahan / Write-Off')
            ->assertJsonPath('data.requires_note', true)
            ->assertJsonPath('data.requires_approval', true);

        $createdId = (int) $createRes->json('data.id');

        // Duplikat kode ditolak 422
        $this->actingAs($owner, 'merchant')
            ->postJson('/api/reason-codes', [
                'code' => 'WO-CUSTOM-01',
                'name' => 'Duplikat',
                'category' => ReasonCategory::StockWriteOff->value,
            ])
            ->assertStatus(422);

        // Filter index berdasarkan category + search + requires_approval
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/reason-codes?category=stock_write_off&search=QC&requires_approval=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $createdId);

        // Options endpoint memfilter category dan hanya aktif
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/reason-codes/options?category=stock_write_off')
            ->assertOk()
            ->assertJsonFragment(['code' => 'WO-CUSTOM-01']);

        // Partial update menonaktifkan alasan -> hilang dari /options
        $this->actingAs($owner, 'merchant')
            ->patchJson("/api/reason-codes/{$createdId}", [
                'name' => 'Sampel Uji Mutu QC (Arsip)',
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Sampel Uji Mutu QC (Arsip)')
            ->assertJsonPath('data.is_active', false);

        $optionsAfterDeactivate = $this->actingAs($owner, 'merchant')
            ->getJson('/api/reason-codes/options?category=stock_write_off')
            ->assertOk()
            ->json('data');

        $this->assertNotContains('WO-CUSTOM-01', array_column($optionsAfterDeactivate, 'code'));

        // Soft delete
        $this->actingAs($owner, 'merchant')
            ->deleteJson("/api/reason-codes/{$createdId}")
            ->assertNoContent();

        $this->assertSoftDeleted('reason_codes', [
            'id' => $createdId,
            'merchant_id' => $merchant->id,
        ]);
    }

    public function test_reason_codes_are_strictly_isolated_between_merchants(): void
    {
        [$merchantA, $ownerA] = $this->createMerchantWithUser('owner', true);
        [$merchantB, $ownerB] = $this->createMerchantWithUser('owner', true);

        $createdA = $this->actingAs($ownerA, 'merchant')
            ->postJson('/api/reason-codes', [
                'code' => 'VOID-VIP',
                'name' => 'Pembatalan Khusus VIP A',
                'category' => ReasonCategory::SalesVoid->value,
            ])
            ->assertCreated();

        $reasonIdA = (int) $createdA->json('data.id');

        // Merchant B boleh memakai kode yang sama (unik per merchant)
        $this->actingAs($ownerB, 'merchant')
            ->postJson('/api/reason-codes', [
                'code' => 'VOID-VIP',
                'name' => 'Pembatalan Khusus VIP B',
                'category' => ReasonCategory::SalesVoid->value,
            ])
            ->assertCreated();

        // Merchant B tidak boleh melihat, mengubah, atau menghapus record milik Merchant A
        $this->actingAs($ownerB, 'merchant')
            ->getJson("/api/reason-codes/{$reasonIdA}")
            ->assertNotFound();

        $this->actingAs($ownerB, 'merchant')
            ->patchJson("/api/reason-codes/{$reasonIdA}", ['name' => 'Hijacked'])
            ->assertNotFound();

        $this->actingAs($ownerB, 'merchant')
            ->deleteJson("/api/reason-codes/{$reasonIdA}")
            ->assertNotFound();

        // Daftar milik Merchant B tidak bocor data Merchant A
        $listB = $this->actingAs($ownerB, 'merchant')
            ->getJson('/api/reason-codes')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $listB);
        $this->assertSame('Pembatalan Khusus VIP B', $listB[0]['name']);

        $this->assertDatabaseHas('reason_codes', [
            'id' => $reasonIdA,
            'merchant_id' => $merchantA->id,
            'name' => 'Pembatalan Khusus VIP A',
        ]);
        $this->assertNotSame($merchantA->id, $merchantB->id);
    }
}
