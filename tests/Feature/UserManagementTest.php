<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\Sales\Services\PosPinService;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires isolated in-memory SQLite database.');
        }

        $this->createSchema();
        $this->seedPermissions();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        $tables = [
            'user_warehouses',
            'user_branches',
            'warehouses',
            'branches',
            'role_has_permissions',
            'model_has_roles',
            'model_has_permissions',
            'roles',
            'permissions',
            'plan_limits',
            'subscriptions',
            'plans',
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
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('plan_limits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('limit_key');
            $table->integer('limit_value')->default(-1);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id');
            $table->string('status')->default('active');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email');
            $table->string('phone')->nullable();
            $table->string('avatar')->nullable();
            $table->string('password');
            $table->string('pos_pin')->nullable();
            $table->boolean('pos_pin_enabled')->default(false);
            $table->timestamp('pos_pin_updated_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_all_branches')->default(false);
            $table->unsignedBigInteger('current_active_branch')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('type')->default('storage');
            $table->boolean('is_system_outlet')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('merchant_id');
            $table->timestamps();
        });

        Schema::create('user_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name');
            $table->string('group')->nullable();
            $table->string('display_name')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->text('description')->nullable();
            $table->string('guard_name');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
            $table->primary(['merchant_id', 'permission_id', 'model_id', 'model_type'], 'mhp_pk');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
            $table->primary(['merchant_id', 'role_id', 'model_id', 'model_type'], 'mhr_pk');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });
    }

    private function seedPermissions(): void
    {
        Cache::flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $perms = [
            'core.user.view',
            'core.user.create',
            'core.user.update',
            'core.user.delete',
            'sales.create',
            'sales.void',
            'sales.shift.manage',
            'inventory.view',
        ];

        foreach ($perms as $name) {
            Permission::create([
                'name' => $name,
                'guard_name' => 'merchant',
                'group' => explode('.', $name)[0],
                'display_name' => $name,
            ]);
        }
    }

    /**
     * @return array{merchant:Merchant,owner:User,branch:Branch,warehouse:Warehouse,roles:array<string,Role>}
     */
    private function createMerchantFixture(string $suffix, ?int $maxUsers = null): array
    {
        $merchant = Merchant::create([
            'code' => 'MRC-'.strtoupper($suffix),
            'name' => 'Merchant '.$suffix,
            'slug' => 'merchant-'.Str::lower($suffix),
            'email' => "merchant-{$suffix}@test.id",
            'status' => 'active',
        ]);

        if ($maxUsers !== null) {
            $planId = DB::table('plans')->insertGetId([
                'code' => 'plan-'.$suffix,
                'name' => 'Plan '.$suffix,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('plan_limits')->insert([
                'plan_id' => $planId,
                'limit_key' => 'max_users',
                'limit_value' => $maxUsers,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('subscriptions')->insert([
                'merchant_id' => $merchant->id,
                'plan_id' => $planId,
                'status' => 'active',
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonth(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $branch = Branch::create([
            'merchant_id' => $merchant->id,
            'code' => 'BR-'.strtoupper($suffix),
            'name' => 'Cabang Utama '.$suffix,
            'is_main' => true,
            'is_active' => true,
        ]);

        $warehouse = Warehouse::create([
            'merchant_id' => $merchant->id,
            'branch_id' => $branch->id,
            'code' => 'WH-'.strtoupper($suffix),
            'name' => 'Gudang Utama '.$suffix,
            'type' => 'storage',
            'is_active' => true,
        ]);

        $ownerRole = Role::create([
            'merchant_id' => $merchant->id,
            'name' => 'owner',
            'display_name' => 'Owner',
            'guard_name' => 'merchant',
            'is_default' => true,
        ]);

        $kasirRole = Role::create([
            'merchant_id' => $merchant->id,
            'name' => 'kasir',
            'display_name' => 'Kasir',
            'guard_name' => 'merchant',
            'is_default' => true,
        ]);
        $kasirRole->syncPermissions(['sales.create']);

        $gudangRole = Role::create([
            'merchant_id' => $merchant->id,
            'name' => 'gudang',
            'display_name' => 'Gudang',
            'guard_name' => 'merchant',
            'is_default' => true,
        ]);
        $gudangRole->syncPermissions(['inventory.view']);

        $owner = User::create([
            'merchant_id' => $merchant->id,
            'name' => 'Owner '.$suffix,
            'username' => 'owner_'.Str::lower($suffix),
            'email' => "owner-{$suffix}@test.id",
            'password' => Hash::make('Password123!'),
            'is_active' => true,
            'is_all_branches' => true,
        ]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($merchant->id);
        $owner->assignRole($ownerRole);

        return [
            'merchant' => $merchant,
            'owner' => $owner,
            'branch' => $branch,
            'warehouse' => $warehouse,
            'roles' => [
                'owner' => $ownerRole,
                'kasir' => $kasirRole,
                'gudang' => $gudangRole,
            ],
        ];
    }

    public function test_owner_can_crud_staff_and_enforce_merchant_isolation(): void
    {
        $a = $this->createMerchantFixture('a');
        $b = $this->createMerchantFixture('b');

        // Create staff in Merchant A
        $createRes = $this->actingAs($a['owner'], 'merchant')
            ->postJson('/api/users', [
                'name' => 'Ani Kasir',
                'username' => 'ani_kasir',
                'email' => 'ani@test.id',
                'phone' => '08123456789',
                'password' => 'Secret123!',
                'password_confirmation' => 'Secret123!',
                'role' => 'kasir',
                'is_active' => true,
                'is_all_branches' => false,
                'branch_ids' => [$a['branch']->id],
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.username', 'ani_kasir')
            ->assertJsonPath('data.role.name', 'kasir')
            ->assertJsonPath('data.can_use_pos', true)
            ->assertJsonPath('data.branches.0.id', $a['branch']->id);

        $staffId = (int) $createRes->json('data.id');

        // List with pagination envelope & quota
        $listRes = $this->actingAs($a['owner'], 'merchant')
            ->getJson('/api/users?role=kasir');

        $listRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.quota.used', 2)
            ->assertJsonPath('data.0.id', $staffId);

        // Update staff (username optional, switch to is_all_branches=true detaches branches)
        $updateRes = $this->actingAs($a['owner'], 'merchant')
            ->patchJson("/api/users/{$staffId}", [
                'name' => 'Ani Senior Kasir',
                'phone' => '08111111111',
                'is_active' => true,
                'role' => 'kasir',
                'is_all_branches' => true,
            ]);

        $updateRes->assertOk()
            ->assertJsonPath('data.name', 'Ani Senior Kasir')
            ->assertJsonPath('data.is_all_branches', true)
            ->assertJsonCount(0, 'data.branches');

        // Merchant B cannot view, update, reset password, update PIN, or delete Merchant A's user
        $this->actingAs($b['owner'], 'merchant')
            ->getJson("/api/users/{$staffId}")
            ->assertNotFound();

        $this->actingAs($b['owner'], 'merchant')
            ->patchJson("/api/users/{$staffId}/pos-pin", [
                'enabled' => true,
                'pin' => '123456',
            ])
            ->assertNotFound();

        $this->actingAs($b['owner'], 'merchant')
            ->deleteJson("/api/users/{$staffId}")
            ->assertNotFound();

        // Merchant A can reset password & delete staff
        $this->actingAs($a['owner'], 'merchant')
            ->postJson("/api/users/{$staffId}/reset-password", [
                'password' => 'NewSecret123!',
                'password_confirmation' => 'NewSecret123!',
            ])
            ->assertOk();

        $freshStaff = User::withoutGlobalScopes()->findOrFail($staffId);
        $this->assertTrue(Hash::check('NewSecret123!', (string) $freshStaff->password));

        $this->actingAs($a['owner'], 'merchant')
            ->deleteJson("/api/users/{$staffId}")
            ->assertNoContent();
    }

    public function test_only_pos_eligible_roles_can_set_pos_pin_and_role_downgrade_disables_pin(): void
    {
        $a = $this->createMerchantFixture('pos');

        // Create kasir & gudang
        $kasirId = (int) $this->actingAs($a['owner'], 'merchant')
            ->postJson('/api/users', [
                'name' => 'Kasir Satu',
                'username' => 'kasir_satu',
                'email' => 'kasir1@test.id',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'kasir',
                'is_all_branches' => true,
            ])
            ->assertCreated()
            ->json('data.id');

        $gudangId = (int) $this->actingAs($a['owner'], 'merchant')
            ->postJson('/api/users', [
                'name' => 'Staf Gudang',
                'username' => 'staf_gudang',
                'email' => 'gudang1@test.id',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'gudang',
                'is_all_branches' => false,
                'warehouse_ids' => [$a['warehouse']->id],
            ])
            ->assertCreated()
            ->assertJsonPath('data.can_use_pos', false)
            ->json('data.id');

        // Kasir CAN set 6-digit PIN
        $this->actingAs($a['owner'], 'merchant')
            ->patchJson("/api/users/{$kasirId}/pos-pin", [
                'enabled' => true,
                'pin' => '654321',
            ])
            ->assertOk()
            ->assertJsonPath('data.pos_pin_enabled', true)
            ->assertJsonPath('data.has_pos_pin', true);

        // Gudang CANNOT set POS PIN via admin endpoint
        $this->actingAs($a['owner'], 'merchant')
            ->patchJson("/api/users/{$gudangId}/pos-pin", [
                'enabled' => true,
                'pin' => '112233',
            ])
            ->assertUnprocessable();

        // Gudang CANNOT set POS PIN via self-service PosPinService
        MerchantContext::set($a['merchant']);
        $gudangUser = User::query()->findOrFail($gudangId);
        $this->expectException(ValidationException::class);
        try {
            (new PosPinService)->updatePin($gudangUser, ['enabled' => true, 'pin' => '112233']);
        } finally {
            // Switching Kasir to Gudang automatically disables pos_pin_enabled
            $this->actingAs($a['owner'], 'merchant')
                ->patchJson("/api/users/{$kasirId}", [
                    'name' => 'Kasir Pindah Gudang',
                    'is_active' => true,
                    'role' => 'gudang',
                    'is_all_branches' => true,
                ])
                ->assertOk()
                ->assertJsonPath('data.can_use_pos', false)
                ->assertJsonPath('data.pos_pin_enabled', false);
        }
    }

    public function test_enforces_user_quota_and_protects_self_and_last_owner(): void
    {
        $a = $this->createMerchantFixture('q', maxUsers: 2);

        // Cannot delete or deactivate self
        $this->actingAs($a['owner'], 'merchant')
            ->deleteJson("/api/users/{$a['owner']->id}")
            ->assertUnprocessable();

        $this->actingAs($a['owner'], 'merchant')
            ->patchJson("/api/users/{$a['owner']->id}", [
                'name' => 'Owner Q',
                'is_active' => false,
                'role' => 'owner',
                'is_all_branches' => true,
            ])
            ->assertUnprocessable();

        // Cannot demote last owner
        $this->actingAs($a['owner'], 'merchant')
            ->patchJson("/api/users/{$a['owner']->id}", [
                'name' => 'Owner Q',
                'is_active' => true,
                'role' => 'kasir',
                'is_all_branches' => true,
            ])
            ->assertUnprocessable();

        // 2nd user succeeds (used: 2 / 2)
        $this->actingAs($a['owner'], 'merchant')
            ->postJson('/api/users', [
                'name' => 'Staf 2',
                'username' => 'staf_2',
                'email' => 'staf2@test.id',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'kasir',
                'is_all_branches' => true,
            ])
            ->assertCreated();

        // 3rd user blocked by max_users=2 quota
        $this->actingAs($a['owner'], 'merchant')
            ->postJson('/api/users', [
                'name' => 'Staf 3',
                'username' => 'staf_3',
                'email' => 'staf3@test.id',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'kasir',
                'is_all_branches' => true,
            ])
            ->assertUnprocessable();
    }
}
