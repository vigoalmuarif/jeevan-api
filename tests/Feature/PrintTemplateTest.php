<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\PrintTemplate;
use Modules\Core\Models\PrintTemplateAssignment;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\MerchantModule;
use Modules\Merchant\Models\Module;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Modules\Permission\Models\Permission;
use Modules\Permission\Models\Role;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PrintTemplateTest extends TestCase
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
            'print_template_assignments',
            'print_templates',
            'warehouses',
            'branches',
            'model_has_permissions',
            'model_has_roles',
            'role_has_permissions',
            'permissions',
            'roles',
            'merchant_modules',
            'plan_modules',
            'subscriptions',
            'plans',
            'modules',
            'users',
            'merchants',
        ];

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('ulid')->nullable()->unique();
            $table->string('name');
            $table->string('industry_package_code')->nullable();
            $table->string('slug')->nullable()->unique();
            $table->string('email')->nullable();
            $table->string('currency')->default('IDR');
            $table->string('timezone')->default('Asia/Jakarta');
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('ulid')->nullable()->unique();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('name');
            $table->string('email');
            $table->string('signature_path', 255)->nullable();
            $table->string('signature_title', 80)->nullable();
            $table->string('password');
            $table->boolean('is_active')->default(true);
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

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
            $table->primary(['merchant_id', 'role_id', 'model_id', 'model_type']);
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
            $table->primary(['merchant_id', 'permission_id', 'model_id', 'model_type']);
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system_outlet')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('print_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('name', 120);
            $table->string('paper_size', 30);
            $table->string('layout_variant', 30)->default('classic');
            $table->json('config')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('print_template_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('scope_type', 20);
            $table->unsignedBigInteger('scope_id');
            $table->foreignId('print_template_id')->constrained('print_templates')->cascadeOnDelete();
            $table->json('overrides')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'document_type', 'scope_type', 'scope_id'], 'pta_merchant_doc_scope_unique');
        });
    }

    private function seedPermissionsAndModule(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::query()->create(['name' => 'core.setting.view', 'guard_name' => 'merchant']);
        Permission::query()->create(['name' => 'core.setting.update', 'guard_name' => 'merchant']);

        $this->settingModule = Module::query()->create([
            'code' => 'setting',
            'name' => 'Setting',
            'category' => 'core',
            'is_active' => true,
        ]);
    }

    /**
     * @return array{merchant: Merchant, owner: User, cashier: User, branch: Branch, warehouse: Warehouse}
     */
    private function createMerchantFixture(string $suffix = 'a', bool $enableSettingModule = true): array
    {
        $merchant = Merchant::query()->create([
            'ulid' => (string) Str::ulid(),
            'name' => "Merchant {$suffix}",
            'slug' => "merchant-{$suffix}",
            'email' => "owner-{$suffix}@example.com",
            'status' => 'active',
        ]);

        MerchantModule::query()->create([
            'merchant_id' => $merchant->id,
            'module_id' => $this->settingModule->id,
            'is_active' => $enableSettingModule,
            'source' => 'override',
        ]);

        Cache::flush();

        $owner = User::query()->create([
            'ulid' => (string) Str::ulid(),
            'merchant_id' => $merchant->id,
            'name' => "Owner {$suffix}",
            'email' => "owner-{$suffix}@example.com",
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);

        $cashier = User::query()->create([
            'ulid' => (string) Str::ulid(),
            'merchant_id' => $merchant->id,
            'name' => "Cashier {$suffix}",
            'email' => "cashier-{$suffix}@example.com",
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);

        setPermissionsTeamId($merchant->id);
        $ownerRole = Role::query()->create([
            'merchant_id' => $merchant->id,
            'name' => 'owner',
            'guard_name' => 'merchant',
        ]);
        $owner->assignRole($ownerRole);

        $cashierRole = Role::query()->create([
            'merchant_id' => $merchant->id,
            'name' => 'cashier',
            'guard_name' => 'merchant',
        ]);
        $cashier->assignRole($cashierRole);

        $branch = Branch::query()->create([
            'merchant_id' => $merchant->id,
            'code' => "BR-{$suffix}-1",
            'name' => "Cabang {$suffix} Utama",
            'is_main' => true,
            'is_active' => true,
        ]);

        $warehouse = Warehouse::query()->create([
            'merchant_id' => $merchant->id,
            'code' => "WH-{$suffix}-1",
            'name' => "Gudang {$suffix} Pusat",
            'is_active' => true,
        ]);

        return [
            'merchant' => $merchant,
            'owner' => $owner,
            'cashier' => $cashier,
            'branch' => $branch,
            'warehouse' => $warehouse,
        ];
    }

    private function headersFor(Merchant $merchant): array
    {
        return [
            'X-Merchant-Id' => (string) $merchant->id,
            'Accept' => 'application/json',
        ];
    }

    public function test_owner_can_crud_duplicate_set_default_and_seed_print_templates(): void
    {
        $fixture = $this->createMerchantFixture('crud');
        $headers = $this->headersFor($fixture['merchant']);

        // 1. Create first template -> automatically becomes merchant default
        $createResp = $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->postJson('/api/print-templates', [
                'document_type' => 'pos_receipt',
                'name' => 'Struk Cafe 80mm',
                'paper_size' => '80mm',
                'layout_variant' => 'modern',
                'config' => [
                    'branding' => [
                        'show_logo' => true,
                        'logo_url' => 'javascript:alert(1)',
                        'header_lines' => ['<b>Kopi Nusantara</b>'],
                        'footer_lines' => ['Terima kasih!'],
                        'accent_color' => '#1e293b',
                    ],
                    'behavior' => [
                        'auto_print' => true,
                        'copies' => 99,
                    ],
                ],
            ]);

        $createResp->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.is_default', true)
            ->assertJsonPath('data.paper_size', '80mm')
            ->assertJsonPath('data.layout_variant', 'modern')
            ->assertJsonPath('data.config.branding.logo_url', null)
            ->assertJsonPath('data.config.branding.header_lines.0', 'Kopi Nusantara')
            ->assertJsonPath('data.config.behavior.copies', 5);

        $firstId = (int) $createResp->json('data.id');

        // 2. Duplicate template -> is_default = false
        $dupResp = $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->postJson("/api/print-templates/{$firstId}/duplicate", [
                'name' => 'Struk Express 58mm',
            ]);

        $dupResp->assertCreated()
            ->assertJsonPath('data.name', 'Struk Express 58mm')
            ->assertJsonPath('data.is_default', false);

        $secondId = (int) $dupResp->json('data.id');

        // 3. Update paper size & set second template as default -> first loses default
        $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->patchJson("/api/print-templates/{$secondId}", [
                'paper_size' => '58mm',
            ])
            ->assertOk()
            ->assertJsonPath('data.paper_size', '58mm');

        $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->postJson("/api/print-templates/{$secondId}/set-default")
            ->assertOk()
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse((bool) PrintTemplate::query()->findOrFail($firstId)->is_default);
        $this->assertTrue((bool) PrintTemplate::query()->findOrFail($secondId)->is_default);

        // 4. Validation failure: unsupported paper size for pos_kot
        $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->postJson('/api/print-templates', [
                'document_type' => 'pos_kot',
                'name' => 'KOT A4 Invalid',
                'paper_size' => 'a4_portrait',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['paper_size']);

        // 5. Seed defaults idempotently (does not duplicate pos_receipt)
        $seedResp = $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->postJson('/api/print-templates/seed-defaults');

        $seedResp->assertOk();
        $this->assertSame(
            2,
            PrintTemplate::query()
                ->where('merchant_id', $fixture['merchant']->id)
                ->where('document_type', 'pos_receipt')
                ->count(),
        );

        // 6. Delete unassigned template succeeds
        $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->deleteJson("/api/print-templates/{$firstId}")
            ->assertOk();

        $this->assertSoftDeleted('print_templates', ['id' => $firstId]);
    }

    public function test_hierarchical_resolution_merges_overrides_and_blocks_deleting_assigned_template(): void
    {
        $fixture = $this->createMerchantFixture('resolve');
        $headers = $this->headersFor($fixture['merchant']);

        // 1. Before any merchant template exists -> system_default
        $this->actingAs($fixture['cashier'], 'merchant')
            ->withHeaders($headers)
            ->getJson('/api/print-templates/resolve?document_type=pos_receipt&branch_id='.$fixture['branch']->id)
            ->assertOk()
            ->assertJsonPath('data.source', 'system_default')
            ->assertJsonPath('data.paper_size', '80mm')
            ->assertJsonPath('data.config.behavior.auto_print', true);

        // 2. Create merchant default template
        $defaultResp = $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->postJson('/api/print-templates', [
                'document_type' => 'pos_receipt',
                'name' => 'Default Merchant 80mm',
                'paper_size' => '80mm',
                'layout_variant' => 'classic',
                'is_default' => true,
                'config' => [
                    'branding' => [
                        'footer_lines' => ['Default Footer'],
                    ],
                ],
            ])->assertCreated();

        $defaultId = (int) $defaultResp->json('data.id');

        $this->actingAs($fixture['cashier'], 'merchant')
            ->withHeaders($headers)
            ->getJson('/api/print-templates/resolve?document_type=pos_receipt&branch_id='.$fixture['branch']->id)
            ->assertOk()
            ->assertJsonPath('data.source', 'merchant_default')
            ->assertJsonPath('data.template_id', $defaultId)
            ->assertJsonPath('data.config.branding.footer_lines.0', 'Default Footer');

        // 3. Create branch-specific template and assign with location overrides
        $branchTplResp = $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->postJson('/api/print-templates', [
                'document_type' => 'pos_receipt',
                'name' => 'Struk Cabang 58mm',
                'paper_size' => '58mm',
                'layout_variant' => 'compact',
                'is_default' => false,
                'config' => [
                    'branding' => [
                        'header_lines' => ['Header Cabang'],
                        'footer_lines' => ['Footer Template'],
                    ],
                    'behavior' => [
                        'auto_print' => true,
                        'auto_print_kot' => true,
                    ],
                ],
            ])->assertCreated();

        $branchTplId = (int) $branchTplResp->json('data.id');

        $assignResp = $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->putJson('/api/print-templates/assignments', [
                'document_type' => 'pos_receipt',
                'scope_type' => 'branch',
                'scope_id' => $fixture['branch']->id,
                'print_template_id' => $branchTplId,
                'overrides' => [
                    'branding' => [
                        'footer_lines' => ['Wi-Fi: CafeUtama / 1234'],
                    ],
                ],
            ])->assertOk();

        $assignmentId = (int) $assignResp->json('data.id');

        // Resolve for branch -> branch_assignment with merged header + overridden footer
        $this->actingAs($fixture['cashier'], 'merchant')
            ->withHeaders($headers)
            ->getJson('/api/print-templates/resolve?document_type=pos_receipt&branch_id='.$fixture['branch']->id)
            ->assertOk()
            ->assertJsonPath('data.source', 'branch_assignment')
            ->assertJsonPath('data.template_id', $branchTplId)
            ->assertJsonPath('data.paper_size', '58mm')
            ->assertJsonPath('data.config.branding.header_lines.0', 'Header Cabang')
            ->assertJsonPath('data.config.branding.footer_lines.0', 'Wi-Fi: CafeUtama / 1234')
            ->assertJsonPath('data.config.behavior.auto_print_kot', true);

        // Batch resolve works for POS boot
        $this->actingAs($fixture['cashier'], 'merchant')
            ->withHeaders($headers)
            ->getJson('/api/print-templates/resolve?document_types[]=pos_receipt&document_types[]=pos_kot&branch_id='.$fixture['branch']->id)
            ->assertOk()
            ->assertJsonPath('data.pos_receipt.source', 'branch_assignment')
            ->assertJsonPath('data.pos_kot.source', 'system_default');

        // Deleting assigned template is blocked (422)
        $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->deleteJson("/api/print-templates/{$branchTplId}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['print_template_id']);

        // Unassigning returns branch to merchant_default
        $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->deleteJson("/api/print-templates/assignments/{$assignmentId}")
            ->assertOk();

        $this->actingAs($fixture['cashier'], 'merchant')
            ->withHeaders($headers)
            ->getJson('/api/print-templates/resolve?document_type=pos_receipt&branch_id='.$fixture['branch']->id)
            ->assertOk()
            ->assertJsonPath('data.source', 'merchant_default');
    }

    public function test_auth_permissions_and_module_entitlement_are_enforced(): void
    {
        $fixture = $this->createMerchantFixture('auth');
        $headers = $this->headersFor($fixture['merchant']);

        // Unauthenticated -> 401
        $this->withHeaders($headers)
            ->getJson('/api/print-templates')
            ->assertUnauthorized();

        // Cashier without core.setting.view -> 403 on management routes
        $this->actingAs($fixture['cashier'], 'merchant')
            ->withHeaders($headers)
            ->getJson('/api/print-templates')
            ->assertForbidden();

        // Cashier CAN access operational read-only catalog & resolve
        $this->actingAs($fixture['cashier'], 'merchant')
            ->withHeaders($headers)
            ->getJson('/api/print-templates/catalog')
            ->assertOk();

        // Module disabled -> 403 MODULE_NOT_ENTITLED on management routes
        $disabledFixture = $this->createMerchantFixture('disabled', enableSettingModule: false);

        $this->actingAs($disabledFixture['owner'], 'merchant')
            ->withHeaders($this->headersFor($disabledFixture['merchant']))
            ->getJson('/api/print-templates')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');
    }

    public function test_cross_merchant_isolation_blocks_access_to_other_merchant_templates_and_locations(): void
    {
        $merchantA = $this->createMerchantFixture('alpha');
        $merchantB = $this->createMerchantFixture('beta');

        // Seed template & assignment in Merchant B
        $templateB = new PrintTemplate([
            'document_type' => 'stock_transfer',
            'name' => 'Surat Jalan Beta',
            'paper_size' => 'a4_portrait',
            'layout_variant' => 'classic',
            'is_default' => true,
            'is_active' => true,
        ]);
        $templateB->merchant_id = $merchantB['merchant']->id;
        $templateB->save();

        $assignmentB = new PrintTemplateAssignment([
            'document_type' => 'stock_transfer',
            'scope_type' => 'warehouse',
            'scope_id' => $merchantB['warehouse']->id,
            'print_template_id' => $templateB->id,
            'overrides' => ['branding' => ['footer_lines' => ['Rahasia Beta']]],
        ]);
        $assignmentB->merchant_id = $merchantB['merchant']->id;
        $assignmentB->save();

        $headersA = $this->headersFor($merchantA['merchant']);

        // Merchant A cannot view/update/delete Merchant B's template
        $this->actingAs($merchantA['owner'], 'merchant')
            ->withHeaders($headersA)
            ->getJson("/api/print-templates/{$templateB->id}")
            ->assertNotFound();

        $this->actingAs($merchantA['owner'], 'merchant')
            ->withHeaders($headersA)
            ->patchJson("/api/print-templates/{$templateB->id}", ['name' => 'Hijacked'])
            ->assertNotFound();

        $this->actingAs($merchantA['owner'], 'merchant')
            ->withHeaders($headersA)
            ->deleteJson("/api/print-templates/assignments/{$assignmentB->id}")
            ->assertNotFound();

        // Merchant A cannot assign Merchant B's warehouse or template
        $templateA = new PrintTemplate([
            'document_type' => 'stock_transfer',
            'name' => 'Surat Jalan Alpha',
            'paper_size' => 'a4_portrait',
            'layout_variant' => 'classic',
            'is_default' => true,
            'is_active' => true,
        ]);
        $templateA->merchant_id = $merchantA['merchant']->id;
        $templateA->save();

        $this->actingAs($merchantA['owner'], 'merchant')
            ->withHeaders($headersA)
            ->putJson('/api/print-templates/assignments', [
                'document_type' => 'stock_transfer',
                'scope_type' => 'warehouse',
                'scope_id' => $merchantB['warehouse']->id,
                'print_template_id' => $templateA->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scope_id']);

        $this->actingAs($merchantA['owner'], 'merchant')
            ->withHeaders($headersA)
            ->putJson('/api/print-templates/assignments', [
                'document_type' => 'stock_transfer',
                'scope_type' => 'warehouse',
                'scope_id' => $merchantA['warehouse']->id,
                'print_template_id' => $templateB->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['print_template_id']);

        // Resolving with Merchant B's warehouse_id ignores it and never leaks Beta's template
        $this->actingAs($merchantA['owner'], 'merchant')
            ->withHeaders($headersA)
            ->getJson('/api/print-templates/resolve?document_type=stock_transfer&warehouse_id='.$merchantB['warehouse']->id)
            ->assertOk()
            ->assertJsonPath('data.source', 'merchant_default')
            ->assertJsonPath('data.template_id', $templateA->id);
    }

    public function test_owner_can_upload_print_logo_and_rejects_invalid_files(): void
    {
        Storage::fake('public');

        $fixture = $this->createMerchantFixture('logo');
        $headers = $this->headersFor($fixture['merchant']);

        $file = UploadedFile::fake()->image('brand-logo.png', 200, 100);

        $uploadResp = $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->post('/api/print-templates/logo', [
                'logo' => $file,
            ]);

        $uploadResp->assertCreated()
            ->assertJsonPath('success', true);

        $storedPath = (string) $uploadResp->json('data.path');
        $this->assertStringStartsWith("merchants/{$fixture['merchant']->id}/print-logos/", $storedPath);
        Storage::disk('public')->assertExists($storedPath);

        // Non-image / SVG file is rejected (422)
        $badFile = UploadedFile::fake()->create('xss.svg', 10, 'image/svg+xml');
        $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->post('/api/print-templates/logo', [
                'logo' => $badFile,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['logo']);

        // Dynamic signatures (structured objects + legacy strings) are sanitized & preserved
        $sigTpl = $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->postJson('/api/print-templates', [
                'document_type' => 'stock_transfer',
                'name' => 'Surat Jalan TTD Dinamis',
                'paper_size' => 'a4_portrait',
                'config' => [
                    'signatures' => [
                        [
                            'label' => '<b>Disiapkan Oleh</b>',
                            'name' => 'Budi Santoso',
                            'title' => 'Kepala Gudang',
                            'image_url' => (string) $uploadResp->json('data.url'),
                        ],
                        'Penerima',
                    ],
                ],
            ]);

        $sigTpl->assertCreated()
            ->assertJsonPath('data.config.signatures.0.label', 'Disiapkan Oleh')
            ->assertJsonPath('data.config.signatures.0.source', 'manual')
            ->assertJsonPath('data.config.signatures.0.name', 'Budi Santoso')
            ->assertJsonPath('data.config.signatures.0.title', 'Kepala Gudang')
            ->assertJsonPath('data.config.signatures.1.label', 'Penerima')
            ->assertJsonPath('data.config.signatures.1.source', 'blank')
            ->assertJsonPath('data.config.signatures.1.name', null);

        // Location PIC & Staff signature management + cross-merchant isolation
        $other = $this->createMerchantFixture('other-signer');

        $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->putJson('/api/print-templates/signers/location', [
                'scope_type' => 'branch',
                'scope_id' => $fixture['branch']->id,
                'name' => 'Kepala Cabang Utama',
                'title' => 'Branch Manager',
                'image_url' => (string) $uploadResp->json('data.url'),
            ])
            ->assertOk()
            ->assertJsonPath('data.default_signer.name', 'Kepala Cabang Utama');

        $staffSigFile = UploadedFile::fake()->image('staff-ttd.png', 180, 80);
        $staffSigResp = $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->post("/api/print-templates/signers/staff/{$fixture['owner']->id}", [
                'signature_title' => 'Store Owner',
                'signature' => $staffSigFile,
            ]);

        $staffSigResp->assertOk()
            ->assertJsonPath('data.signature_title', 'Store Owner');
        $this->assertNotNull($staffSigResp->json('data.signature_url'));

        // Cross-merchant branch or staff update is rejected with 404
        $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->putJson('/api/print-templates/signers/location', [
                'scope_type' => 'branch',
                'scope_id' => $other['branch']->id,
                'name' => 'Hijack',
            ])
            ->assertNotFound();

        $this->actingAs($fixture['owner'], 'merchant')
            ->withHeaders($headers)
            ->post("/api/print-templates/signers/staff/{$other['owner']->id}", [
                'signature_title' => 'Hijack',
            ])
            ->assertNotFound();
    }
}
