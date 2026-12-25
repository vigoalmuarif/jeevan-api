<?php

namespace Tests\Feature\Operational;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Region;
use Modules\Operational\Models\Warehouse;
use Modules\Operational\Services\BranchService;
use Modules\Operational\Services\WarehouseService;
use Tests\TestCase;

class WarehouseBranchValidationTest extends TestCase
{
    private Merchant $merchant;

    private Region $regionJateng;

    private Region $regionJatim;

    private Branch $branchSemarang;

    private WarehouseService $warehouseService;

    private BranchService $branchService;

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();

        $this->createSchema();

        DB::table('merchants')->insert([
            'id' => 1,
            'name' => 'Merchant Test',
            'status' => 'active',
            'metadata' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->merchant = Merchant::query()->findOrFail(1);
        MerchantContext::set($this->merchant);

        $this->regionJateng = Region::create([
            'merchant_id' => $this->merchant->id,
            'name' => 'Jawa Tengah',
            'code' => 'JTG',
            'type' => 'province',
            'is_active' => true,
        ]);

        $this->regionJatim = Region::create([
            'merchant_id' => $this->merchant->id,
            'name' => 'Jawa Timur',
            'code' => 'JTM',
            'type' => 'province',
            'is_active' => true,
        ]);

        $this->warehouseService = app(WarehouseService::class);
        $this->branchService = app(BranchService::class);

        $this->branchSemarang = $this->branchService->create([
            'name' => 'Cabang Semarang',
            'code' => 'SMG',
            'region_id' => $this->regionJateng->id,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_can_create_independent_warehouse_without_branch(): void
    {
        $warehouse = $this->warehouseService->create([
            'name' => 'Gudang Pusat Jateng',
            'code' => 'WH-PST-01',
            'region_ids' => [$this->regionJateng->id],
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('warehouses', ['id' => $warehouse->id, 'name' => 'Gudang Pusat Jateng']);
        $this->assertDatabaseMissing('branch_warehouses', ['warehouse_id' => $warehouse->id]);
    }

    public function test_can_create_warehouse_assigned_to_branch(): void
    {
        $warehouse = $this->warehouseService->create([
            'name' => 'Gudang Cadangan Semarang',
            'code' => 'WH-SMG-02',
            'region_ids' => [$this->regionJateng->id],
            'branch_id' => $this->branchSemarang->id,
            'is_primary' => false,
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('branch_warehouses', [
            'branch_id' => $this->branchSemarang->id,
            'warehouse_id' => $warehouse->id,
            'is_primary' => false,
        ]);
    }

    public function test_rejects_creating_warehouse_for_branch_if_region_does_not_match(): void
    {
        $this->expectException(ValidationException::class);

        $this->warehouseService->create([
            'name' => 'Gudang Nyasar',
            'code' => 'WH-NYS-01',
            'region_ids' => [$this->regionJatim->id],
            'branch_id' => $this->branchSemarang->id,
            'is_active' => true,
        ]);
    }

    public function test_cannot_deactivate_primary_warehouse_of_active_branch(): void
    {
        $primaryWarehouse = $this->branchSemarang->mainWarehouse;
        $this->assertNotNull($primaryWarehouse);

        $this->expectException(ValidationException::class);

        $this->warehouseService->update($primaryWarehouse, [
            'name' => $primaryWarehouse->name,
            'code' => $primaryWarehouse->code,
            'region_ids' => [$this->regionJateng->id],
            'is_active' => false,
        ]);
    }

    public function test_rejects_moving_primary_warehouse_in_branch_sync_if_region_mismatch(): void
    {
        $warehouseJatim = $this->warehouseService->create([
            'name' => 'Gudang Surabaya',
            'code' => 'WH-SBY-01',
            'region_ids' => [$this->regionJatim->id],
            'is_active' => true,
        ]);

        $this->expectException(ValidationException::class);

        $this->branchService->update($this->branchSemarang, [
            'name' => $this->branchSemarang->name,
            'code' => $this->branchSemarang->code,
            'region_id' => $this->branchSemarang->region_id,
            'is_active' => true,
            'warehouse_ids' => [$this->branchSemarang->primary_warehouse_id, $warehouseJatim->id],
            'primary_warehouse_id' => $warehouseJatim->id,
        ]);
    }

    public function test_cannot_delete_warehouse_with_remaining_stock(): void
    {
        $warehouse = $this->warehouseService->create([
            'name' => 'Gudang Stok Ada',
            'code' => 'WH-STK-01',
            'region_ids' => [$this->regionJateng->id],
            'is_active' => true,
        ]);

        DB::table('warehouse_stocks')->insert([
            'merchant_id' => $this->merchant->id,
            'warehouse_id' => $warehouse->id,
            'product_variant_id' => 999,
            'quantity' => 15,
            'avg_cost' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(ValidationException::class);

        $this->warehouseService->delete($warehouse);
    }

    public function test_cannot_delete_warehouse_with_active_transfer(): void
    {
        $warehouse = $this->warehouseService->create([
            'name' => 'Gudang Transfer Aktif',
            'code' => 'WH-TRF-01',
            'region_ids' => [$this->regionJateng->id],
            'is_active' => true,
        ]);

        DB::table('stock_transfers')->insert([
            'merchant_id' => $this->merchant->id,
            'from_warehouse_id' => $warehouse->id,
            'to_warehouse_id' => $this->branchSemarang->primary_warehouse_id,
            'status' => 'shipped',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(ValidationException::class);

        $this->warehouseService->delete($warehouse);
    }

    public function test_branch_creation_creates_system_outlet_hidden_from_warehouse_listing(): void
    {
        $systemOutlet = $this->branchSemarang->mainWarehouse;
        $this->assertNotNull($systemOutlet);
        $this->assertTrue($systemOutlet->isSystemOutlet());
        $this->assertSame('Cabang Semarang', $systemOutlet->name);
        $this->assertSame('OUT-SMG', $systemOutlet->code);

        // Daftar Master Gudang harus 0 karena merchant belum membuat gudang fisik
        $paginated = $this->warehouseService->getPaginated(new Request);
        $this->assertSame(0, $paginated->total());
        $this->assertSame(0, $this->warehouseService->countPhysicalWarehouses());

        // Jika dibuat 1 gudang fisik, hanya gudang fisik yang muncul di Master Gudang
        $physical = $this->warehouseService->create([
            'name' => 'Gudang Belakang SMG',
            'code' => 'WH-SMG-01',
            'region_ids' => [$this->regionJateng->id],
            'branch_id' => $this->branchSemarang->id,
            'is_primary' => false,
            'is_active' => true,
        ]);

        $paginatedAfter = $this->warehouseService->getPaginated(new Request);
        $this->assertSame(1, $paginatedAfter->total());
        $this->assertSame($physical->id, $paginatedAfter->items()[0]->id);
        $this->assertSame(1, $this->warehouseService->countPhysicalWarehouses());
    }

    public function test_rejects_direct_update_or_delete_of_system_outlet(): void
    {
        $systemOutlet = $this->branchSemarang->mainWarehouse;
        $this->assertNotNull($systemOutlet);

        try {
            $this->warehouseService->update($systemOutlet, [
                'name' => 'Ubah Paksa',
                'code' => $systemOutlet->code,
                'region_ids' => [$this->regionJateng->id],
                'is_active' => true,
            ]);
            $this->fail('Seharusnya menolak edit langsung lokasi sistem outlet.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('warehouse', $e->errors());
        }

        $this->expectException(ValidationException::class);
        $this->warehouseService->delete($systemOutlet);
    }

    public function test_branch_update_syncs_system_outlet_and_supports_pos_override_to_physical_warehouse(): void
    {
        $physical = $this->warehouseService->create([
            'name' => 'Gudang Toko Bangunan',
            'code' => 'WH-TB-01',
            'region_ids' => [$this->regionJateng->id],
            'branch_id' => $this->branchSemarang->id,
            'is_primary' => false,
            'is_active' => true,
        ]);

        // Update nama cabang & alihkan titik potong POS ke gudang fisik
        $updated = $this->branchService->update($this->branchSemarang, [
            'name' => 'Cabang Semarang Barat',
            'code' => 'SMG',
            'region_id' => $this->regionJateng->id,
            'is_active' => true,
            'primary_warehouse_id' => $physical->id,
        ]);

        $this->assertSame($physical->id, (int) $updated->primary_warehouse_id);

        // Lokasi sistem outlet tetap terikat, tersinkron namanya, dan tetap tidak bocor ke Master Gudang
        $systemOutlet = $updated->warehouses->first(fn ($w) => (bool) $w->is_system_outlet);
        $this->assertNotNull($systemOutlet);
        $this->assertSame('Cabang Semarang Barat', $systemOutlet->name);

        $paginated = $this->warehouseService->getPaginated(new Request);
        $this->assertSame(1, $paginated->total());
        $this->assertSame($physical->id, $paginated->items()[0]->id);

        // Gudang fisik yang menjadi primary POS cabang aktif tidak boleh dinonaktifkan
        $this->expectException(ValidationException::class);
        $this->warehouseService->update($physical->fresh(), [
            'name' => $physical->name,
            'code' => $physical->code,
            'region_ids' => [$this->regionJateng->id],
            'is_active' => false,
        ]);
    }

    public function test_branch_delete_checks_system_outlet_stock_and_soft_deletes_outlet_when_empty(): void
    {
        $branchKedua = $this->branchService->create([
            'name' => 'Cabang Solo',
            'code' => 'SLO',
            'region_id' => $this->regionJateng->id,
            'is_active' => true,
        ]);
        $outletSolo = $branchKedua->mainWarehouse;
        $this->assertNotNull($outletSolo);

        DB::table('warehouse_stocks')->insert([
            'merchant_id' => $this->merchant->id,
            'warehouse_id' => $outletSolo->id,
            'product_variant_id' => 101,
            'quantity' => 5,
            'avg_cost' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->branchService->delete($branchKedua);
            $this->fail('Seharusnya menolak hapus cabang saat Stok Outlet masih memiliki saldo.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('branch', $e->errors());
        }

        // Kosongkan stok -> hapus cabang -> sistem outlet ikut ter-soft-delete
        DB::table('warehouse_stocks')->where('warehouse_id', $outletSolo->id)->update(['quantity' => 0]);
        $this->branchService->delete($branchKedua);

        $this->assertSoftDeleted('branches', ['id' => $branchKedua->id]);
        $this->assertSoftDeleted('warehouses', ['id' => $outletSolo->id]);
    }

    public function test_cross_merchant_isolation_prevents_assigning_other_merchant_warehouse(): void
    {
        DB::table('merchants')->insert([
            'id' => 2,
            'name' => 'Merchant Lain',
            'status' => 'active',
            'metadata' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $otherRegion = Region::withoutGlobalScopes()->create([
            'merchant_id' => 2,
            'name' => 'Jabar',
            'code' => 'JBR',
            'type' => 'province',
            'is_active' => true,
        ]);

        $otherWarehouse = Warehouse::withoutGlobalScopes()->create([
            'merchant_id' => 2,
            'name' => 'Gudang Merchant 2',
            'slug' => 'gudang-m2',
            'code' => 'WH-M2-01',
            'type' => 'storage',
            'is_system_outlet' => false,
            'is_active' => true,
        ]);
        DB::table('warehouse_regions')->insert([
            'merchant_id' => 2,
            'warehouse_id' => $otherWarehouse->id,
            'region_id' => $otherRegion->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(ValidationException::class);

        $this->branchService->update($this->branchSemarang, [
            'name' => $this->branchSemarang->name,
            'code' => $this->branchSemarang->code,
            'region_id' => $this->branchSemarang->region_id,
            'is_active' => true,
            'warehouse_ids' => [$this->branchSemarang->primary_warehouse_id, $otherWarehouse->id],
            'primary_warehouse_id' => $this->branchSemarang->primary_warehouse_id,
        ]);
    }

    public function test_max_warehouses_limit_counts_only_physical_warehouses_not_system_outlets(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_public')->default(true);
            $table->timestamps();
        });
        Schema::create('plan_limits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('limit_key');
            $table->string('limit_value')->nullable();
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

        $planId = DB::table('plans')->insertGetId([
            'code' => 'basic',
            'name' => 'Basic',
            'is_active' => true,
            'is_public' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('plan_limits')->insert([
            'plan_id' => $planId,
            'limit_key' => 'max_warehouses',
            'limit_value' => '1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subscriptions')->insert([
            'merchant_id' => $this->merchant->id,
            'plan_id' => $planId,
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Tambah cabang kedua -> sistem outlet bertambah jadi 2, tapi gudang fisik masih 0
        $this->branchService->create([
            'name' => 'Cabang Solo',
            'code' => 'SLO',
            'region_id' => $this->regionJateng->id,
            'is_active' => true,
        ]);
        $this->assertSame(0, $this->warehouseService->countPhysicalWarehouses());

        // Gudang fisik pertama HARUS berhasil meski sudah ada 2 cabang (2 system outlet)
        $firstPhysical = $this->warehouseService->create([
            'name' => 'Gudang Fisik 1',
            'code' => 'WH-PHY-01',
            'region_ids' => [$this->regionJateng->id],
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('warehouses', ['id' => $firstPhysical->id]);
        $this->assertSame(1, $this->warehouseService->countPhysicalWarehouses());

        // Gudang fisik kedua HARUS ditolak karena max_warehouses = 1
        try {
            $this->warehouseService->create([
                'name' => 'Gudang Fisik 2',
                'code' => 'WH-PHY-02',
                'region_ids' => [$this->regionJateng->id],
                'is_active' => true,
            ]);
            $this->fail('Seharusnya menolak pembuatan gudang fisik kedua karena batas max_warehouses = 1.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('warehouse', $e->errors());
        } finally {
            Schema::dropIfExists('subscriptions');
            Schema::dropIfExists('plan_limits');
            Schema::dropIfExists('plans');
        }
    }

    private function createSchema(): void
    {
        foreach (['user_branches', 'users', 'stock_transfers', 'stock_adjustments', 'warehouse_stocks', 'warehouse_regions', 'branch_warehouses', 'warehouses', 'branches', 'regions', 'merchants'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('regions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('province');
            $table->unsignedBigInteger('parent_region_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('slug');
            $table->string('code');
            $table->string('type')->nullable();
            $table->boolean('is_system_outlet')->default(false);
            $table->string('address')->nullable();
            $table->string('phone')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('primary_warehouse_id')->nullable();
            $table->unsignedBigInteger('region_id')->nullable();
            $table->string('name');
            $table->string('slug');
            $table->string('code');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->text('address')->nullable();
            $table->string('village_code')->nullable();
            $table->string('district_code')->nullable();
            $table->string('regency_code')->nullable();
            $table->string('province_code')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('logo')->nullable();
            $table->text('receipt_header')->nullable();
            $table->text('receipt_footer')->nullable();
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouse_regions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('region_id');
            $table->timestamps();
        });

        Schema::create('branch_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 18, 4)->default(0);
            $table->decimal('avg_cost', 18, 4)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('from_warehouse_id');
            $table->unsignedBigInteger('to_warehouse_id');
            $table->string('status')->default('draft');
            $table->timestamps();
        });

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('status')->default('draft');
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
    }
}
