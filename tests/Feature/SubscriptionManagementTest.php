<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Addon;
use Modules\Merchant\Models\IndustryPackage;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\Module;
use Modules\Merchant\Models\Plan;
use Modules\Merchant\Models\Subscription;
use Modules\Merchant\Models\SubscriptionChange;
use Modules\Merchant\Services\MerchantModuleResolver;
use Modules\Merchant\Services\MerchantSubscriptionService;
use Modules\Merchant\Services\ModuleEntitlementService;
use Modules\Merchant\Services\PricingService;
use Modules\Merchant\Services\SubscriptionUsageService;
use Modules\User\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SubscriptionManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();
        Cache::flush();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        Cache::flush();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        foreach ([
            'model_has_permissions',
            'model_has_roles',
            'role_has_permissions',
            'permissions',
            'roles',
            'sales_transactions',
            'products',
            'warehouses',
            'branches',
            'subscription_changes',
            'merchant_modules',
            'merchant_addons',
            'addon_prices',
            'addons',
            'merchant_industry_packages',
            'industry_package_modules',
            'industry_package_prices',
            'industry_packages',
            'subscriptions',
            'plan_limits',
            'plan_modules',
            'plan_prices',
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
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_owner')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('category')->default('business');
            $table->string('type')->default('business');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('icon')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_public')->default(true);
            $table->json('metadata')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('plan_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('billing_cycle')->default('monthly');
            $table->decimal('price', 12, 2);
            $table->string('currency', 3)->default('IDR');
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_to')->nullable();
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
            $table->unsignedBigInteger('plan_price_id')->nullable();
            $table->decimal('base_price_snapshot', 12, 2)->nullable();
            $table->string('currency_snapshot', 3)->nullable();
            $table->string('billing_cycle')->default('monthly');
            $table->string('status')->default('trial');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamps();
        });

        Schema::create('industry_packages', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('industry_package_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('industry_package_id');
            $table->string('billing_cycle')->default('monthly');
            $table->decimal('price', 12, 2);
            $table->string('currency', 3)->default('IDR');
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_to')->nullable();
            $table->timestamps();
        });

        Schema::create('industry_package_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('industry_package_id');
            $table->unsignedBigInteger('module_id');
            $table->timestamps();
        });

        Schema::create('merchant_industry_packages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('industry_package_id');
            $table->boolean('is_active')->default(true);
            $table->decimal('price_snapshot', 12, 2)->nullable();
            $table->string('currency_snapshot', 3)->nullable();
            $table->string('billing_cycle_snapshot')->nullable();
            $table->unsignedBigInteger('industry_package_price_id')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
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
            $table->string('billing_cycle')->default('monthly');
            $table->decimal('price', 12, 2);
            $table->string('currency', 3)->default('IDR');
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_to')->nullable();
            $table->timestamps();
        });

        Schema::create('merchant_addons', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('addon_id');
            $table->integer('quantity')->default(1);
            $table->boolean('is_active')->default(true);
            $table->decimal('price_snapshot', 12, 2)->nullable();
            $table->string('currency_snapshot', 3)->nullable();
            $table->string('billing_cycle_snapshot')->nullable();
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

        Schema::create('subscription_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('subscription_id');
            $table->string('request_type', 32)->default('plan_change');
            $table->unsignedBigInteger('from_plan_id')->nullable();
            $table->unsignedBigInteger('to_plan_id')->nullable();
            $table->string('change_type')->nullable();
            $table->string('billing_cycle', 16)->nullable();
            $table->unsignedBigInteger('addon_id')->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->unsignedBigInteger('industry_package_id')->nullable();
            $table->decimal('estimated_price', 15, 2)->nullable();
            $table->string('currency', 3)->default('IDR');
            $table->string('status', 32)->default('pending');
            $table->timestamp('effective_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_main')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_system_outlet')->default(false);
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
            $table->string('status')->default('completed');
            $table->timestamp('sold_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->bigIncrements('id');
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

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function createMerchant(string $name = 'Kopi Nusantara'): Merchant
    {
        return Merchant::create([
            'ulid' => (string) Str::ulid(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(4),
            'email' => Str::slug($name).'@example.com',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
            'status' => 'active',
        ]);
    }

    private function createUser(Merchant $merchant, bool $isOwner = true, array $permissions = []): User
    {
        $user = User::create([
            'merchant_id' => $merchant->id,
            'name' => $isOwner ? 'Owner User' : 'Staff User',
            'username' => ($isOwner ? 'owner_' : 'staff_').Str::random(5),
            'email' => Str::random(8).'@example.com',
            'password' => Hash::make('password'),
            'is_owner' => $isOwner,
            'is_active' => true,
        ]);

        setPermissionsTeamId($merchant->id);
        if ($isOwner) {
            $role = Role::firstOrCreate([
                'name' => 'owner',
                'guard_name' => 'merchant',
                'merchant_id' => $merchant->id,
            ]);
            $user->assignRole($role);
        }

        foreach ($permissions as $permName) {
            $perm = Permission::firstOrCreate([
                'name' => $permName,
                'guard_name' => 'merchant',
            ]);
            $user->givePermissionTo($perm);
        }

        return $user;
    }

    public function test_subscription_trial_and_expiry_use_current_period_end(): void
    {
        $merchant = $this->createMerchant();
        $plan = Plan::create(['code' => 'trial', 'name' => 'Trial', 'is_active' => true, 'is_public' => false]);

        $trialSub = Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $plan->id,
            'status' => 'trial',
            'billing_cycle' => 'monthly',
            'current_period_start' => now()->subDays(2),
            'current_period_end' => now()->addDays(12),
        ]);

        $this->assertTrue($trialSub->isTrial());
        $this->assertFalse($trialSub->isExpired());
        $this->assertTrue($merchant->fresh()->isOnTrial());

        $trialSub->update(['current_period_end' => now()->subDay()]);
        $trialSub->refresh();

        $this->assertFalse($trialSub->isTrial());
        $this->assertTrue($trialSub->isExpired());
        $this->assertFalse($merchant->fresh()->isOnTrial());
    }

    public function test_merchant_module_resolver_clears_entitlement_cache_on_sync(): void
    {
        $merchant = $this->createMerchant();
        $plan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true]);
        $salesModule = Module::create(['code' => 'sales', 'name' => 'Sales', 'category' => 'business', 'type' => 'business', 'is_active' => true]);
        $purchaseModule = Module::create(['code' => 'purchase', 'name' => 'Purchase', 'category' => 'business', 'type' => 'business', 'is_active' => true]);

        DB::table('plan_modules')->insert([
            'plan_id' => $plan->id,
            'module_id' => $salesModule->id,
        ]);

        Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        $entitlementService = app(ModuleEntitlementService::class);
        $this->assertSame(['sales'], $entitlementService->getEntitledModuleCodes($merchant));

        // Add purchase module to plan_modules directly (cache still holds ['sales'])
        DB::table('plan_modules')->insert([
            'plan_id' => $plan->id,
            'module_id' => $purchaseModule->id,
        ]);

        app(MerchantModuleResolver::class)->syncModules($merchant);

        $updated = $entitlementService->getEntitledModuleCodes($merchant);
        sort($updated);
        $this->assertSame(['purchase', 'sales'], $updated);
    }

    public function test_pricing_service_handles_merchant_without_active_subscription(): void
    {
        $merchant = $this->createMerchant();

        $summary = app(PricingService::class)->calculateBillingFromSnapshot($merchant);

        $this->assertSame(0.0, (float) $summary['plan_price']);
        $this->assertSame([], $summary['packages']);
        $this->assertSame([], $summary['addons']);
        $this->assertSame(0.0, (float) $summary['total']);
    }

    public function test_usage_summary_excludes_system_outlet_warehouses_and_voided_sales(): void
    {
        $merchant = $this->createMerchant();
        $plan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);

        DB::table('plan_limits')->insert([
            ['plan_id' => $plan->id, 'limit_key' => 'max_users', 'limit_value' => 5],
            ['plan_id' => $plan->id, 'limit_key' => 'max_branches', 'limit_value' => 2],
            ['plan_id' => $plan->id, 'limit_key' => 'max_warehouses', 'limit_value' => 2],
            ['plan_id' => $plan->id, 'limit_key' => 'max_products', 'limit_value' => 100],
            ['plan_id' => $plan->id, 'limit_key' => 'max_transactions_per_month', 'limit_value' => 500],
        ]);

        Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'base_price_snapshot' => 150000,
            'currency_snapshot' => 'IDR',
            'current_period_start' => now()->subDays(5),
            'current_period_end' => now()->addDays(25),
        ]);

        $this->createUser($merchant, true);
        DB::table('branches')->insert([
            ['merchant_id' => $merchant->id, 'name' => 'Cabang Utama', 'is_main' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        // 1 physical warehouse + 1 system outlet (must be excluded per DEC-11)
        DB::table('warehouses')->insert([
            ['merchant_id' => $merchant->id, 'name' => 'Outlet Utama', 'is_system_outlet' => true, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $merchant->id, 'name' => 'Gudang Pusat', 'is_system_outlet' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('products')->insert([
            ['merchant_id' => $merchant->id, 'name' => 'Kopi Susu', 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $merchant->id, 'name' => 'Matcha', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // 1 valid current-month sale + 1 voided sale + 1 last-month sale
        DB::table('sales_transactions')->insert([
            ['merchant_id' => $merchant->id, 'status' => 'completed', 'sold_at' => now(), 'voided_at' => null, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $merchant->id, 'status' => 'voided', 'sold_at' => now(), 'voided_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $merchant->id, 'status' => 'completed', 'sold_at' => now()->subMonths(2), 'voided_at' => null, 'created_at' => now()->subMonths(2), 'updated_at' => now()->subMonths(2)],
        ]);

        $usage = collect(app(SubscriptionUsageService::class)->getUsageSummary($merchant))->keyBy('key');

        $this->assertSame(1, $usage['max_users']['used']);
        $this->assertSame(1, $usage['max_branches']['used']);
        $this->assertSame(1, $usage['max_warehouses']['used']);
        $this->assertSame(2, $usage['max_products']['used']);
        $this->assertSame(1, $usage['max_transactions_per_month']['used']);
    }

    public function test_downgrade_request_is_accepted_with_overage_warnings_in_metadata(): void
    {
        $merchant = $this->createMerchant();
        $user = $this->createUser($merchant, true);

        $proPlan = Plan::create(['code' => 'pro', 'name' => 'Pro', 'is_active' => true, 'is_public' => true, 'sort_order' => 3]);
        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);

        DB::table('plan_prices')->insert([
            ['plan_id' => $proPlan->id, 'billing_cycle' => 'monthly', 'price' => 350000, 'currency' => 'IDR', 'valid_from' => now()->subDay()],
            ['plan_id' => $basicPlan->id, 'billing_cycle' => 'monthly', 'price' => 150000, 'currency' => 'IDR', 'valid_from' => now()->subDay()],
        ]);
        DB::table('plan_limits')->insert([
            ['plan_id' => $basicPlan->id, 'limit_key' => 'max_branches', 'limit_value' => 1],
            ['plan_id' => $basicPlan->id, 'limit_key' => 'max_users', 'limit_value' => 5],
            ['plan_id' => $basicPlan->id, 'limit_key' => 'max_warehouses', 'limit_value' => 1],
            ['plan_id' => $basicPlan->id, 'limit_key' => 'max_products', 'limit_value' => 500],
            ['plan_id' => $basicPlan->id, 'limit_key' => 'max_transactions_per_month', 'limit_value' => 1000],
        ]);

        Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $proPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'base_price_snapshot' => 350000,
            'currency_snapshot' => 'IDR',
            'current_period_start' => now()->subDays(5),
            'current_period_end' => now()->addDays(25),
        ]);

        // Merchant currently has 2 branches (> basic limit 1)
        DB::table('branches')->insert([
            ['merchant_id' => $merchant->id, 'name' => 'Cabang 1', 'is_main' => true, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => $merchant->id, 'name' => 'Cabang 2', 'is_main' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $change = app(MerchantSubscriptionService::class)->requestPlanChange(
            $merchant,
            $user,
            $basicPlan->id,
            'monthly',
            'Ingin turun paket bulan depan'
        );

        $this->assertSame(SubscriptionChange::STATUS_PENDING, $change->status);
        $this->assertSame('downgrade', $change->change_type);
        $this->assertSame(150000.0, (float) $change->estimated_price);
        $this->assertNotEmpty($change->metadata['overage_warnings'] ?? []);
        $this->assertSame('max_branches', $change->metadata['overage_warnings'][0]['key']);
        $this->assertSame(2, $change->metadata['overage_warnings'][0]['used']);
        $this->assertSame(1, $change->metadata['overage_warnings'][0]['target_limit']);
    }

    public function test_duplicate_pending_plan_or_addon_request_is_rejected_with_validation_exception(): void
    {
        $merchant = $this->createMerchant();
        $user = $this->createUser($merchant, true);

        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);
        $proPlan = Plan::create(['code' => 'pro', 'name' => 'Pro', 'is_active' => true, 'is_public' => true, 'sort_order' => 3]);

        DB::table('plan_prices')->insert([
            ['plan_id' => $basicPlan->id, 'billing_cycle' => 'monthly', 'price' => 150000, 'currency' => 'IDR', 'valid_from' => now()->subDay()],
            ['plan_id' => $proPlan->id, 'billing_cycle' => 'monthly', 'price' => 350000, 'currency' => 'IDR', 'valid_from' => now()->subDay()],
        ]);

        Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $basicPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'base_price_snapshot' => 150000,
            'currency_snapshot' => 'IDR',
            'current_period_start' => now()->subDays(5),
            'current_period_end' => now()->addDays(25),
        ]);

        $service = app(MerchantSubscriptionService::class);
        $service->requestPlanChange($merchant, $user, $proPlan->id, 'monthly');

        try {
            $service->requestPlanChange($merchant, $user, $proPlan->id, 'yearly');
            $this->fail('Expected ValidationException for duplicate pending plan change');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('plan_id', $e->errors());
        }

        $addon = Addon::create([
            'code' => 'extra_user',
            'name' => 'Tambahan User',
            'type' => 'per_unit',
            'target_limit_key' => 'max_users',
            'is_active' => true,
        ]);
        DB::table('addon_prices')->insert([
            'addon_id' => $addon->id,
            'billing_cycle' => 'monthly',
            'price' => 5000,
            'currency' => 'IDR',
            'valid_from' => now()->subDay(),
        ]);

        $service->requestAddonChange($merchant, $user, SubscriptionChange::TYPE_ADDON_PURCHASE, $addon->id, 2, 'monthly');

        $this->expectException(ValidationException::class);
        $service->requestAddonChange($merchant, $user, SubscriptionChange::TYPE_ADDON_PURCHASE, $addon->id, 1, 'monthly');
    }

    public function test_owner_can_fetch_subscription_overview_catalog_modules_and_requests(): void
    {
        $merchant = $this->createMerchant();
        $owner = $this->createUser($merchant, true);

        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);
        $salesModule = Module::create(['code' => 'sales', 'name' => 'Sales', 'category' => 'business', 'type' => 'business', 'is_active' => true]);
        DB::table('plan_modules')->insert(['plan_id' => $basicPlan->id, 'module_id' => $salesModule->id]);
        DB::table('plan_prices')->insert([
            'plan_id' => $basicPlan->id,
            'billing_cycle' => 'monthly',
            'price' => 150000,
            'currency' => 'IDR',
            'valid_from' => now()->subDay(),
        ]);
        Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $basicPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'base_price_snapshot' => 150000,
            'currency_snapshot' => 'IDR',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.subscription.plan.code', 'basic')
            ->assertJsonPath('data.modules_summary.entitled_count', 1);

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/subscription/catalog')
            ->assertOk()
            ->assertJsonCount(1, 'data.plans');

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/subscription/modules')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'sales')
            ->assertJsonPath('data.0.is_entitled', true);

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/subscription/requests')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_staff_without_setting_permission_receives_403(): void
    {
        $merchant = $this->createMerchant();
        $staff = $this->createUser($merchant, false, []);

        $this->actingAs($staff, 'merchant')
            ->getJson('/api/subscription')
            ->assertStatus(403);
    }

    public function test_merchant_can_submit_and_cancel_plan_addon_and_package_requests(): void
    {
        $merchant = $this->createMerchant();
        $owner = $this->createUser($merchant, true);

        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);
        $proPlan = Plan::create(['code' => 'pro', 'name' => 'Pro', 'is_active' => true, 'is_public' => true, 'sort_order' => 3]);
        DB::table('plan_prices')->insert([
            ['plan_id' => $basicPlan->id, 'billing_cycle' => 'monthly', 'price' => 150000, 'currency' => 'IDR', 'valid_from' => now()->subDay()],
            ['plan_id' => $proPlan->id, 'billing_cycle' => 'yearly', 'price' => 3500000, 'currency' => 'IDR', 'valid_from' => now()->subDay()],
        ]);
        Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $basicPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'base_price_snapshot' => 150000,
            'currency_snapshot' => 'IDR',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        $addon = Addon::create(['code' => 'extra_user', 'name' => 'Tambahan User', 'type' => 'per_unit', 'target_limit_key' => 'max_users', 'is_active' => true]);
        DB::table('addon_prices')->insert([
            'addon_id' => $addon->id,
            'billing_cycle' => 'monthly',
            'price' => 5000,
            'currency' => 'IDR',
            'valid_from' => now()->subDay(),
        ]);

        $pkg = IndustryPackage::create(['code' => 'cafe', 'name' => 'Cafe & Restaurant', 'is_active' => true]);
        DB::table('industry_package_prices')->insert([
            'industry_package_id' => $pkg->id,
            'billing_cycle' => 'monthly',
            'price' => 50000,
            'currency' => 'IDR',
            'valid_from' => now()->subDay(),
        ]);

        $planRes = $this->actingAs($owner, 'merchant')
            ->postJson('/api/subscription/requests/plan', [
                'plan_id' => $proPlan->id,
                'billing_cycle' => 'yearly',
                'notes' => 'Upgrade tahunan',
            ])
            ->assertCreated()
            ->assertJsonPath('data.request_type', 'plan_change')
            ->assertJsonPath('data.status', 'pending');

        $planRequestId = $planRes->json('data.id');

        $this->actingAs($owner, 'merchant')
            ->postJson('/api/subscription/requests/addon', [
                'action' => 'addon_purchase',
                'addon_id' => $addon->id,
                'quantity' => 3,
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('data.estimated_price', 15000);

        $this->actingAs($owner, 'merchant')
            ->postJson('/api/subscription/requests/industry-package', [
                'action' => 'package_subscribe',
                'industry_package_id' => $pkg->id,
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated()
            ->assertJsonPath('data.request_type', 'package_subscribe');

        $this->actingAs($owner, 'merchant')
            ->postJson("/api/subscription/requests/{$planRequestId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_merchant_a_cannot_cancel_merchant_b_pending_request(): void
    {
        $merchantA = $this->createMerchant('Merchant A');
        $ownerA = $this->createUser($merchantA, true);

        $merchantB = $this->createMerchant('Merchant B');
        $ownerB = $this->createUser($merchantB, true);

        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);
        $proPlan = Plan::create(['code' => 'pro', 'name' => 'Pro', 'is_active' => true, 'is_public' => true, 'sort_order' => 3]);
        DB::table('plan_prices')->insert([
            'plan_id' => $proPlan->id,
            'billing_cycle' => 'monthly',
            'price' => 350000,
            'currency' => 'IDR',
            'valid_from' => now()->subDay(),
        ]);

        Subscription::create([
            'merchant_id' => $merchantB->id,
            'plan_id' => $basicPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        $changeB = app(MerchantSubscriptionService::class)->requestPlanChange($merchantB, $ownerB, $proPlan->id, 'monthly');

        $this->actingAs($ownerA, 'merchant')
            ->postJson("/api/subscription/requests/{$changeB->id}/cancel")
            ->assertStatus(404);

        $this->assertSame(SubscriptionChange::STATUS_PENDING, $changeB->fresh()->status);
    }

    public function test_cancelling_non_pending_request_returns_422(): void
    {
        $merchant = $this->createMerchant();
        $owner = $this->createUser($merchant, true);

        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);
        $proPlan = Plan::create(['code' => 'pro', 'name' => 'Pro', 'is_active' => true, 'is_public' => true, 'sort_order' => 3]);
        DB::table('plan_prices')->insert([
            'plan_id' => $proPlan->id,
            'billing_cycle' => 'monthly',
            'price' => 350000,
            'currency' => 'IDR',
            'valid_from' => now()->subDay(),
        ]);
        Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $basicPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        $change = app(MerchantSubscriptionService::class)->requestPlanChange($merchant, $owner, $proPlan->id, 'monthly');
        $change->update(['status' => SubscriptionChange::STATUS_APPLIED]);

        $this->actingAs($owner, 'merchant')
            ->postJson("/api/subscription/requests/{$change->id}/cancel")
            ->assertStatus(422);
    }

    public function test_grace_period_keeps_modules_entitled_and_allows_writes(): void
    {
        $merchant = $this->createMerchant();
        $owner = $this->createUser($merchant, true);

        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);
        $salesModule = Module::create(['code' => 'sales', 'name' => 'Sales', 'category' => 'business', 'type' => 'business', 'is_active' => true]);
        DB::table('plan_modules')->insert(['plan_id' => $basicPlan->id, 'module_id' => $salesModule->id]);

        // Expired 3 days ago -> within 7-day grace period
        $sub = Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $basicPlan->id,
            'status' => 'past_due',
            'billing_cycle' => 'monthly',
            'base_price_snapshot' => 150000,
            'currency_snapshot' => 'IDR',
            'current_period_start' => now()->subMonth()->subDays(3),
            'current_period_end' => now()->subDays(3),
        ]);

        $this->assertTrue($sub->isInGracePeriod());
        $this->assertFalse($sub->isReadOnly());
        $this->assertSame('grace_period', $sub->accessMode());

        // Modules must stay entitled during grace period so cashier is not locked out
        $entitled = app(ModuleEntitlementService::class)->getEntitledModuleCodes($merchant);
        $this->assertContains('sales', $entitled);

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.subscription.access_mode', 'grace_period')
            ->assertJsonPath('data.subscription.is_in_grace_period', true)
            ->assertJsonPath('data.subscription.is_read_only', false);
    }

    public function test_read_only_mode_after_grace_period_allows_reads_and_subscription_requests_but_blocks_other_writes(): void
    {
        $merchant = $this->createMerchant();
        $owner = $this->createUser($merchant, true);

        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);
        $proPlan = Plan::create(['code' => 'pro', 'name' => 'Pro', 'is_active' => true, 'is_public' => true, 'sort_order' => 3]);
        DB::table('plan_prices')->insert([
            'plan_id' => $proPlan->id,
            'billing_cycle' => 'monthly',
            'price' => 350000,
            'currency' => 'IDR',
            'valid_from' => now()->subDay(),
        ]);

        // Expired 10 days ago -> past 7-day grace period => read-only mode
        $sub = Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $basicPlan->id,
            'status' => 'past_due',
            'billing_cycle' => 'monthly',
            'base_price_snapshot' => 150000,
            'currency_snapshot' => 'IDR',
            'current_period_start' => now()->subMonth()->subDays(10),
            'current_period_end' => now()->subDays(10),
        ]);

        $this->assertTrue($sub->isReadOnly());
        $this->assertSame('read_only', $sub->accessMode());

        // Register a dummy operational write route under merchant.active
        Route::middleware(['resolve.merchant', 'merchant.active', 'auth:merchant'])
            ->post('/api/_test/operational-write', fn () => response()->json(['ok' => true]));

        // Read endpoints still allowed
        $this->actingAs($owner, 'merchant')
            ->getJson('/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.subscription.access_mode', 'read_only')
            ->assertJsonPath('data.subscription.is_read_only', true);

        // Subscription renewal/upgrade request still allowed
        $this->actingAs($owner, 'merchant')
            ->postJson('/api/subscription/requests/plan', [
                'plan_id' => $proPlan->id,
                'billing_cycle' => 'monthly',
            ])
            ->assertCreated();

        // Operational writes blocked with 403 SUBSCRIPTION_READ_ONLY
        $this->actingAs($owner, 'merchant')
            ->postJson('/api/_test/operational-write')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'SUBSCRIPTION_READ_ONLY');
    }

    public function test_price_grandfathering_preserves_snapshot_even_when_catalog_price_increases(): void
    {
        $merchant = $this->createMerchant();
        $owner = $this->createUser($merchant, true);

        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);
        // Live catalog price raised to 200,000
        DB::table('plan_prices')->insert([
            'plan_id' => $basicPlan->id,
            'billing_cycle' => 'monthly',
            'price' => 200000,
            'currency' => 'IDR',
            'valid_from' => now()->subDay(),
        ]);

        // Merchant locked in at older snapshot price of 150,000
        Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $basicPlan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'base_price_snapshot' => 150000,
            'currency_snapshot' => 'IDR',
            'current_period_start' => now()->subDays(5),
            'current_period_end' => now()->addDays(25),
        ]);

        $this->actingAs($owner, 'merchant')
            ->getJson('/api/subscription')
            ->assertOk()
            ->assertJsonPath('data.billing_summary.plan_price', 150000)
            ->assertJsonPath('data.subscription.is_grandfathered', true)
            ->assertJsonPath('data.subscription.current_catalog_price', 200000);
    }

    public function test_context_endpoint_includes_subscription_access_mode(): void
    {
        $merchant = $this->createMerchant();
        $owner = $this->createUser($merchant, true);
        $basicPlan = Plan::create(['code' => 'basic', 'name' => 'Basic', 'is_active' => true, 'is_public' => true, 'sort_order' => 2]);

        Subscription::create([
            'merchant_id' => $merchant->id,
            'plan_id' => $basicPlan->id,
            'status' => 'trial',
            'billing_cycle' => 'monthly',
            'base_price_snapshot' => 0,
            'currency_snapshot' => 'IDR',
            'current_period_start' => now()->subDays(11),
            'current_period_end' => now()->addDays(3),
        ]);

        $this->actingAs($owner, 'merchant')
            ->getJson("/api/merchants/{$merchant->id}/context")
            ->assertOk()
            ->assertJsonPath('data.subscription.status', 'trial')
            ->assertJsonPath('data.subscription.access_mode', 'full')
            ->assertJsonPath('data.subscription.plan_code', 'basic');
    }
}
