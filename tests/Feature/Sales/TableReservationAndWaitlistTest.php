<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\User\Models\User;
use Tests\TestCase;

class TableReservationAndWaitlistTest extends TestCase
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
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        Cache::flush();
        parent::tearDown();
    }

    public function test_creates_reservation_and_rejects_overlapping_schedule_on_same_table(): void
    {
        $owner = User::query()->findOrFail(10);

        $createRes = $this->actingAs($owner, 'merchant')
            ->postJson('/api/sales/reservations', [
                'branch_id' => 1,
                'dining_table_id' => 1,
                'guest_name' => 'Budi Santoso',
                'guest_phone' => '081234567890',
                'guest_count' => 4,
                'reserved_at' => '2026-12-31 19:00:00',
                'duration_minutes' => 90,
                'deposit_amount' => 100000,
                'deposit_status' => 'paid',
                'notes' => 'Minta baby chair',
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.reservation_code', 'RSV-20261231-001')
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.guest_count', 4)
            ->assertJsonPath('data.deposit_amount', 100000)
            ->assertJsonPath('data.deposit_status', 'paid');

        // Overlapping reservation (19:30–21:00 overlaps 19:00–20:30) MUST be rejected 422
        $this->actingAs($owner, 'merchant')
            ->postJson('/api/sales/reservations', [
                'branch_id' => 1,
                'dining_table_id' => 1,
                'guest_name' => 'Tamu Bentrok',
                'guest_count' => 2,
                'reserved_at' => '2026-12-31 19:30:00',
                'duration_minutes' => 90,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['dining_table_id']);

        // Non-overlapping reservation (20:30–22:00) on the same table MUST succeed
        $this->actingAs($owner, 'merchant')
            ->postJson('/api/sales/reservations', [
                'branch_id' => 1,
                'dining_table_id' => 1,
                'guest_name' => 'Siti Aminah',
                'guest_count' => 2,
                'reserved_at' => '2026-12-31 20:30:00',
                'duration_minutes' => 90,
            ])
            ->assertCreated()
            ->assertJsonPath('data.reservation_code', 'RSV-20261231-002');
    }

    public function test_check_in_marks_table_occupied_and_cancel_releases_reserved_table(): void
    {
        $owner = User::query()->findOrFail(10);

        $res1 = $this->actingAs($owner, 'merchant')
            ->postJson('/api/sales/reservations', [
                'branch_id' => 1,
                'dining_table_id' => 1,
                'guest_name' => 'Andi Wijaya',
                'guest_count' => 3,
                'reserved_at' => '2026-12-31 18:00:00',
                'duration_minutes' => 90,
            ])
            ->assertCreated();

        $reservationId = (int) $res1->json('data.id');

        // Check-in to table 1
        $this->actingAs($owner, 'merchant')
            ->postJson("/api/sales/reservations/{$reservationId}/check-in")
            ->assertOk()
            ->assertJsonPath('data.status', 'seated')
            ->assertJsonPath('data.dining_table.status', 'occupied');

        $table1 = DB::table('dining_tables')->where('id', 1)->first();
        $this->assertSame('occupied', $table1->status);
        $this->assertSame(3, (int) $table1->guest_count);

        // Reservation on table 2 (which is marked 'reserved'), then cancelled -> table 2 released to 'available'
        DB::table('dining_tables')->where('id', 2)->update(['status' => 'reserved']);

        $res2 = $this->actingAs($owner, 'merchant')
            ->postJson('/api/sales/reservations', [
                'branch_id' => 1,
                'dining_table_id' => 2,
                'guest_name' => 'Rina Putri',
                'guest_count' => 2,
                'reserved_at' => '2026-12-31 20:00:00',
                'status' => 'pending',
            ])
            ->assertCreated();

        $res2Id = (int) $res2->json('data.id');

        $this->actingAs($owner, 'merchant')
            ->patchJson("/api/sales/reservations/{$res2Id}/status", [
                'status' => 'cancelled',
                'reason' => 'Tamu berhalangan hadir',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $table2 = DB::table('dining_tables')->where('id', 2)->first();
        $this->assertSame('available', $table2->status);
    }

    public function test_waitlist_queue_notify_and_seat_to_table(): void
    {
        $owner = User::query()->findOrFail(10);

        $w1 = $this->actingAs($owner, 'merchant')
            ->postJson('/api/sales/waitlists', [
                'branch_id' => 1,
                'guest_name' => 'Dedi Pratama',
                'guest_phone' => '081299990000',
                'guest_count' => 5,
                'estimated_wait_minutes' => 15,
            ])
            ->assertCreated()
            ->assertJsonPath('data.queue_number', 'WL-001')
            ->assertJsonPath('data.status', 'waiting');

        $waitlistId = (int) $w1->json('data.id');

        $this->actingAs($owner, 'merchant')
            ->patchJson("/api/sales/waitlists/{$waitlistId}/status", ['status' => 'notified'])
            ->assertOk()
            ->assertJsonPath('data.status', 'notified');

        $this->actingAs($owner, 'merchant')
            ->postJson("/api/sales/waitlists/{$waitlistId}/seat", ['dining_table_id' => 2])
            ->assertOk()
            ->assertJsonPath('data.status', 'seated')
            ->assertJsonPath('data.dining_table_id', 2);

        $table2 = DB::table('dining_tables')->where('id', 2)->first();
        $this->assertSame('occupied', $table2->status);
        $this->assertSame(5, (int) $table2->guest_count);
    }

    public function test_enforces_merchant_isolation_for_reservations_and_waitlists(): void
    {
        $ownerA = User::query()->findOrFail(10);
        $ownerB = User::query()->findOrFail(20);

        $resB = $this->actingAs($ownerB, 'merchant')
            ->postJson('/api/sales/reservations', [
                'branch_id' => 2,
                'dining_table_id' => 3,
                'guest_name' => 'Tamu Rahasia B',
                'guest_count' => 4,
                'reserved_at' => '2026-12-31 19:00:00',
            ])
            ->assertCreated();

        $resBId = (int) $resB->json('data.id');

        $waitB = $this->actingAs($ownerB, 'merchant')
            ->postJson('/api/sales/waitlists', [
                'branch_id' => 2,
                'guest_name' => 'Waitlist B',
                'guest_count' => 2,
            ])
            ->assertCreated();

        $waitBId = (int) $waitB->json('data.id');

        // Merchant A cannot see or mutate Merchant B's reservation/waitlist
        $this->actingAs($ownerA, 'merchant')
            ->getJson('/api/sales/reservations')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->actingAs($ownerA, 'merchant')
            ->postJson("/api/sales/reservations/{$resBId}/check-in", ['dining_table_id' => 1])
            ->assertNotFound();

        $this->actingAs($ownerA, 'merchant')
            ->postJson("/api/sales/waitlists/{$waitBId}/seat", ['dining_table_id' => 1])
            ->assertNotFound();
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('status')->default('active');
            $table->string('timezone')->default('Asia/Jakarta');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('merchant_modules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('module_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('current_period_end')->nullable();
            $table->timestamps();
        });

        Schema::create('plan_modules', function (Blueprint $table) {
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->string('active_session_id', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('dining_areas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('name');
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('dining_area_id')->nullable();
            $table->string('code', 30);
            $table->string('name', 80);
            $table->integer('capacity')->default(4);
            $table->string('shape', 20)->default('square');
            $table->string('status', 20)->default('available');
            $table->unsignedBigInteger('active_transaction_id')->nullable();
            $table->integer('guest_count')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('transaction_number', 50);
            $table->string('status', 30)->default('held');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('table_reservations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('dining_table_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('reservation_code', 32);
            $table->string('guest_name', 120);
            $table->string('guest_phone', 30)->nullable();
            $table->string('guest_email', 120)->nullable();
            $table->unsignedSmallInteger('guest_count')->default(2);
            $table->timestamp('reserved_at');
            $table->unsignedSmallInteger('duration_minutes')->default(90);
            $table->timestamp('ends_at');
            $table->string('status', 20)->default('confirmed');
            $table->decimal('deposit_amount', 15, 2)->default(0);
            $table->string('deposit_status', 20)->default('none');
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('sales_transaction_id')->nullable();
            $table->timestamp('seated_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('table_waitlists', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('dining_table_id')->nullable();
            $table->string('queue_number', 20);
            $table->string('guest_name', 120);
            $table->string('guest_phone', 30)->nullable();
            $table->unsignedSmallInteger('guest_count')->default(2);
            $table->unsignedSmallInteger('estimated_wait_minutes')->nullable();
            $table->string('status', 20)->default('waiting');
            $table->string('notes', 255)->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('seated_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    private function seedFixtures(): void
    {
        $now = Carbon::now('UTC');

        DB::table('merchants')->insert([
            ['id' => 1, 'name' => 'Bistro Nusantara', 'slug' => 'bistro-nusantara', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Resto Kompetitor', 'slug' => 'resto-kompetitor', 'status' => 'active', 'timezone' => 'Asia/Jakarta', 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('modules')->insert([
            ['id' => 1, 'code' => 'sales', 'name' => 'Sales', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'code' => 'table_management', 'name' => 'Table Management', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('merchant_modules')->insert([
            ['merchant_id' => 1, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['merchant_id' => 1, 'module_id' => 2, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['merchant_id' => 2, 'module_id' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['merchant_id' => 2, 'module_id' => 2, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('roles')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'owner', 'guard_name' => 'merchant'],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'owner', 'guard_name' => 'merchant'],
        ]);

        DB::table('users')->insert([
            ['id' => 10, 'merchant_id' => 1, 'name' => 'Owner A', 'email' => 'owner@bistro.test', 'password' => Hash::make('secret123'), 'is_active' => true],
            ['id' => 20, 'merchant_id' => 2, 'name' => 'Owner B', 'email' => 'owner@kompetitor.test', 'password' => Hash::make('secret123'), 'is_active' => true],
        ]);

        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => User::class, 'model_id' => 10, 'merchant_id' => 1],
            ['role_id' => 2, 'model_type' => User::class, 'model_id' => 20, 'merchant_id' => 2],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Kemang', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Cabang B', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('dining_areas')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'name' => 'Indoor', 'sort_order' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        DB::table('dining_tables')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'dining_area_id' => 1, 'code' => 'T-01', 'name' => 'Meja 1', 'capacity' => 4, 'status' => 'available', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'merchant_id' => 1, 'branch_id' => 1, 'dining_area_id' => 1, 'code' => 'T-02', 'name' => 'Meja 2', 'capacity' => 6, 'status' => 'available', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'merchant_id' => 2, 'branch_id' => 2, 'dining_area_id' => null, 'code' => 'B-01', 'name' => 'Meja B1', 'capacity' => 4, 'status' => 'available', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }
}
