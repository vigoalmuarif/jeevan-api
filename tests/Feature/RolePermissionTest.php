<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RolePermissionTest extends TestCase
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
            'role_has_permissions',
            'model_has_roles',
            'model_has_permissions',
            'roles',
            'permissions',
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

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email');
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_all_branches')->default(true);
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('module_code')->nullable();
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
            ['group' => 'role', 'name' => 'core.role.view', 'display_name' => 'Lihat Role'],
            ['group' => 'role', 'name' => 'core.role.create', 'display_name' => 'Tambah Role'],
            ['group' => 'role', 'name' => 'core.role.update', 'display_name' => 'Edit Role'],
            ['group' => 'role', 'name' => 'core.role.delete', 'display_name' => 'Hapus Role'],
            ['group' => 'sales', 'name' => 'sales.create', 'display_name' => 'Buat Transaksi POS'],
            ['group' => 'sales', 'name' => 'sales.void', 'display_name' => 'Void Transaksi POS'],
            ['group' => 'inventory', 'name' => 'inventory.view', 'display_name' => 'Lihat Inventori'],
        ];

        foreach ($perms as $p) {
            Permission::create([
                'name' => $p['name'],
                'guard_name' => 'merchant',
                'group' => $p['group'],
                'display_name' => $p['display_name'],
            ]);
        }
    }

    /**
     * @return array{merchant:Merchant,owner:User,ownerRole:Role,kasirRole:Role}
     */
    private function createMerchantFixture(string $suffix): array
    {
        $merchant = Merchant::create([
            'code' => 'MRC-'.strtoupper($suffix),
            'name' => 'Merchant '.$suffix,
            'slug' => 'merchant-'.Str::lower($suffix),
            'email' => "merchant-{$suffix}@test.id",
            'status' => 'active',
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
            'ownerRole' => $ownerRole,
            'kasirRole' => $kasirRole,
        ];
    }

    public function test_owner_can_crud_duplicate_roles_and_enforce_merchant_isolation(): void
    {
        $a = $this->createMerchantFixture('a');
        $b = $this->createMerchantFixture('b');

        // Permission catalog grouped
        $permRes = $this->actingAs($a['owner'], 'merchant')
            ->getJson('/api/permissions');

        $permRes->assertOk()
            ->assertJsonPath('success', true);
        $groups = collect($permRes->json('data'))->pluck('group')->all();
        $this->assertContains('sales', $groups);
        $this->assertContains('inventory', $groups);

        // Create custom role
        $createRes = $this->actingAs($a['owner'], 'merchant')
            ->postJson('/api/roles', [
                'name' => 'supervisor_outlet',
                'display_name' => 'Supervisor Outlet',
                'description' => 'Mengawasi operasional kasir & stok.',
                'permissions' => ['sales.create', 'sales.void', 'inventory.view'],
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.name', 'supervisor_outlet')
            ->assertJsonPath('data.is_default', false)
            ->assertJsonPath('data.can_use_pos', true)
            ->assertJsonPath('data.permissions_count', 3);

        $customRoleId = (int) $createRes->json('data.id');

        // List roles with useDataTable nested filter
        $this->actingAs($a['owner'], 'merchant')
            ->getJson('/api/roles?filter[search]=supervisor&filter[is_default]=0')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $customRoleId);

        // Update custom role permissions
        $this->actingAs($a['owner'], 'merchant')
            ->patchJson("/api/roles/{$customRoleId}", [
                'name' => 'supervisor_outlet',
                'display_name' => 'Supervisor Cabang',
                'permissions' => ['inventory.view'],
            ])
            ->assertOk()
            ->assertJsonPath('data.display_name', 'Supervisor Cabang')
            ->assertJsonPath('data.can_use_pos', false)
            ->assertJsonPath('data.permissions_count', 1);

        // Duplicate custom role
        $dupRes = $this->actingAs($a['owner'], 'merchant')
            ->postJson("/api/roles/{$customRoleId}/duplicate");

        $dupRes->assertCreated()
            ->assertJsonPath('data.name', 'supervisor_outlet_copy')
            ->assertJsonPath('data.permissions_count', 1);

        $dupRoleId = (int) $dupRes->json('data.id');

        // Merchant B cannot view, update, duplicate, or delete Merchant A's role
        $this->actingAs($b['owner'], 'merchant')
            ->getJson("/api/roles/{$customRoleId}")
            ->assertNotFound();

        $this->actingAs($b['owner'], 'merchant')
            ->patchJson("/api/roles/{$customRoleId}", [
                'display_name' => 'Hacked',
            ])
            ->assertNotFound();

        $this->actingAs($b['owner'], 'merchant')
            ->deleteJson("/api/roles/{$customRoleId}")
            ->assertNotFound();

        // Merchant A can delete unused custom role
        $this->actingAs($a['owner'], 'merchant')
            ->deleteJson("/api/roles/{$dupRoleId}")
            ->assertNoContent();
    }

    public function test_protects_owner_default_roles_and_roles_in_use(): void
    {
        $a = $this->createMerchantFixture('p');

        // Owner role cannot be modified or deleted
        $this->actingAs($a['owner'], 'merchant')
            ->patchJson("/api/roles/{$a['ownerRole']->id}", [
                'display_name' => 'Super Owner',
                'permissions' => [],
            ])
            ->assertUnprocessable();

        $this->actingAs($a['owner'], 'merchant')
            ->deleteJson("/api/roles/{$a['ownerRole']->id}")
            ->assertUnprocessable();

        // Default role (kasir) cannot be deleted, slug cannot be changed, but permissions CAN be updated
        $this->actingAs($a['owner'], 'merchant')
            ->deleteJson("/api/roles/{$a['kasirRole']->id}")
            ->assertUnprocessable();

        $this->actingAs($a['owner'], 'merchant')
            ->patchJson("/api/roles/{$a['kasirRole']->id}", [
                'name' => 'kasir_renamed',
                'display_name' => 'Kasir Utama',
                'permissions' => ['sales.create', 'sales.void'],
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'kasir') // slug remains locked
            ->assertJsonPath('data.display_name', 'Kasir Utama')
            ->assertJsonPath('data.permissions_count', 2);

        // Custom role in use by a staff member cannot be deleted
        $customRoleId = (int) $this->actingAs($a['owner'], 'merchant')
            ->postJson('/api/roles', [
                'name' => 'auditor',
                'display_name' => 'Auditor',
                'permissions' => ['inventory.view'],
            ])
            ->assertCreated()
            ->json('data.id');

        $staff = User::create([
            'merchant_id' => $a['merchant']->id,
            'name' => 'Auditor 1',
            'username' => 'auditor_1',
            'email' => 'auditor1@test.id',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
            'is_all_branches' => true,
        ]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($a['merchant']->id);
        $staff->assignRole(Role::findOrFail($customRoleId));

        $this->actingAs($a['owner'], 'merchant')
            ->deleteJson("/api/roles/{$customRoleId}")
            ->assertUnprocessable();
    }
}
