<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Services\StockOpnameService;
use Modules\Inventory\Services\StockService;
use Modules\Merchant\Models\Merchant;
use Modules\User\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class StockOpnameTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private StockOpnameService $opnameService;

    private StockService $stockService;

    protected function setUp(): void
    {
        parent::setUp();
        StockService::resetSchemaCache();
        MerchantContext::clear();
        auth('merchant')->logout();
        Carbon::setTestNow();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        $this->seedBaselineData();

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
        MerchantContext::set($this->merchantA);

        $this->opnameService = app(StockOpnameService::class);
        $this->stockService = app(StockService::class);
    }

    protected function tearDown(): void
    {
        StockService::resetSchemaCache();
        Carbon::setTestNow();
        auth('merchant')->logout();
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_http_auth_permission_entitlement_and_cross_merchant_isolation(): void
    {
        // 1. Unauthenticated -> 401
        $this->getJson('/api/stock-opnames')->assertStatus(401);

        // 2. Authenticated without permission -> 403
        $noPermUser = $this->createMerchantUser(1, 'noperm@a.test', true, []);
        $this->actingAs($noPermUser, 'merchant');
        $this->getJson('/api/stock-opnames')->assertStatus(403);

        // 3. Disabled inventory module -> 403 MODULE_NOT_ENTITLED
        $counterA = $this->createMerchantUser(1, 'counter@a.test', true, ['inventory.opname.view', 'inventory.opname.create', 'inventory.opname.count']);
        $this->actingAs($counterA, 'merchant');
        DB::table('merchant_modules')->where('merchant_id', 1)->update(['is_active' => false]);
        Cache::forget('merchant:1:entitlements');
        $this->getJson('/api/stock-opnames')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MODULE_NOT_ENTITLED');

        // Re-enable module
        DB::table('merchant_modules')->where('merchant_id', 1)->update(['is_active' => true]);
        Cache::forget('merchant:1:entitlements');

        // 4. Cross-merchant isolation -> Merchant B cannot view/mutate Merchant A opname
        $ownerA = $this->createMerchantUser(1, 'owner@a.test', true, [], 'owner');
        $this->actingAs($ownerA, 'merchant');
        MerchantContext::set($this->merchantA);

        $created = $this->opnameService->create([
            'warehouse_id' => 1,
            'opname_date' => '2026-12-14',
            'opname_type' => 'full',
            'count_mode' => 'guided',
            'reconciliation_mode' => 'delta_from_count_time',
            'auto_start' => false,
        ]);
        $opnameIdA = $created['primary']['id'];

        $ownerB = $this->createMerchantUser(2, 'owner@b.test', true, [], 'owner');
        $this->actingAs($ownerB, 'merchant');
        MerchantContext::set($this->merchantB);
        $this->getJson("/api/stock-opnames/{$opnameIdA}")->assertStatus(404);

        // 5. Branch-restricted user (branch 1 only) cannot access branch 2 warehouse (wh 3)
        $branch1User = $this->createMerchantUser(1, 'b1@a.test', false, ['inventory.opname.view', 'inventory.opname.create']);
        DB::table('user_branches')->insert(['merchant_id' => 1, 'user_id' => $branch1User->id, 'branch_id' => 1]);
        $this->actingAs($branch1User, 'merchant');
        MerchantContext::set($this->merchantA);

        $this->postJson('/api/stock-opnames', [
            'warehouse_id' => 3, // Cabang 2 Etalase
            'opname_date' => '2026-12-14',
            'opname_type' => 'full',
            'count_mode' => 'guided',
        ])->assertStatus(403);
    }

    public function test_blind_count_masks_system_quantities_and_cost_at_server_layer(): void
    {
        $counter = $this->createMerchantUser(1, 'blind@a.test', true, [
            'inventory.opname.view',
            'inventory.opname.create',
            'inventory.opname.count',
        ]);
        $this->actingAs($counter, 'merchant');

        $created = $this->opnameService->create([
            'warehouse_id' => 1,
            'opname_date' => '2026-12-14',
            'opname_type' => 'full',
            'count_mode' => 'blind',
            'reconciliation_mode' => 'delta_from_count_time',
            'auto_start' => true,
        ]);
        $opnameId = $created['primary']['id'];

        $res = $this->getJson("/api/stock-opnames/{$opnameId}/items")->assertStatus(200);
        $items = $res->json('data.data');
        $this->assertNotEmpty($items);

        foreach ($items as $item) {
            $this->assertNull($item['system_quantity']);
            $this->assertNull($item['variance_base_quantity']);
            $this->assertNull($item['system_avg_cost']);
            $this->assertNull($item['variance_value']);
            $this->assertFalse($item['has_batch_drift']);
            foreach ($item['batches'] as $batch) {
                $this->assertNull($batch['system_quantity']);
                $this->assertNull($batch['variance_quantity']);
            }
        }
    }

    public function test_enterprise_workflow_recount_immutable_posted_and_zero_variance(): void
    {
        $owner = $this->createMerchantUser(1, 'owner-ent@a.test', true, [], 'owner');
        $this->actingAs($owner, 'merchant');

        // Spot check 1 item (Variant 1, non-batch, stock = 20 Pcs, multi-unit Dus = 12 Pcs)
        $created = $this->opnameService->create([
            'warehouse_id' => 1,
            'opname_date' => '2026-12-14',
            'opname_type' => 'partial',
            'count_mode' => 'blind',
            'reconciliation_mode' => 'delta_from_count_time',
            'scope_filters' => ['product_variant_ids' => [1]],
            'auto_start' => true,
        ]);
        $opnameId = $created['primary']['id'];

        $page = $this->opnameService->getItems($opnameId, new Request);
        $item = $page['data'][0];
        $this->assertNull($item['system_quantity']); // Masked during blind in_progress

        // Hitung dalam satuan Dus (unit_id = 2, conversion = 12): 2 Dus = 24 Pcs (selisih +4)
        $this->opnameService->saveCounts($opnameId, [[
            'id' => $item['id'],
            'unit_id' => 2,
            'counted_unit_quantity' => 2,
        ]]);

        $submitted = $this->opnameService->submit($opnameId);
        $this->assertSame('in_review', $submitted['status']);

        // Supervisor minta hitung ulang
        $recounted = $this->opnameService->requestRecount($opnameId, [$item['id']], 'Cek ulang rak atas');
        $this->assertSame('in_progress', $recounted['status']);

        // Hitung ulang: tepat 20 Pcs (unit_id = 1) -> Zero Variance!
        $this->opnameService->saveCounts($opnameId, [[
            'id' => $item['id'],
            'unit_id' => 1,
            'counted_unit_quantity' => 20,
        ]]);

        $this->opnameService->submit($opnameId);
        $posted = $this->opnameService->post($opnameId);
        $this->assertSame('posted', $posted['status']);

        // Zero-variance opname tetap diposting tanpa membuat mutasi 0
        $mutCount = DB::table('stock_mutations')
            ->where('merchant_id', 1)
            ->where('reference_type', 'stock_opname')
            ->where('reference_id', $opnameId)
            ->count();
        $this->assertSame(0, $mutCount);

        // Immutability check: Posted tidak dapat dibatalkan!
        $this->expectException(ValidationException::class);
        $this->opnameService->cancel($opnameId, 'Salah input');
    }

    public function test_independent_etalase_vs_gudang_and_branch_bundle(): void
    {
        $owner = $this->createMerchantUser(1, 'owner-ind@a.test', true, [], 'owner');
        $this->actingAs($owner, 'merchant');

        // Buat Paket Cabang 1 (WH 1 = Etalase Cabang 1, WH 2 = Gudang Cabang 1)
        $bundle = $this->opnameService->create([
            'create_for_branch_locations' => true,
            'branch_id' => 1,
            'opname_date' => '2026-12-14',
            'opname_type' => 'partial',
            'count_mode' => 'guided',
            'reconciliation_mode' => 'delta_from_count_time',
            'scope_filters' => ['product_variant_ids' => [1]],
            'auto_start' => true,
        ]);

        $this->assertCount(2, $bundle['created_opnames']);
        $etalaseOp = collect($bundle['created_opnames'])->firstWhere('warehouse_id', 1);
        $gudangOp = collect($bundle['created_opnames'])->firstWhere('warehouse_id', 2);

        $this->assertNotNull($etalaseOp);
        $this->assertNotNull($gudangOp);
        $this->assertNotNull($etalaseOp['session_group_code']);
        $this->assertSame($etalaseOp['session_group_code'], $gudangOp['session_group_code']);
        $this->assertTrue($etalaseOp['is_system_outlet']);
        $this->assertFalse($gudangOp['is_system_outlet']);

        // Hitung & Fast-Track Posting HANYA Etalase: stok awal Etalase = 20 -> fisik = 15 (-5)
        $etItems = $this->opnameService->getItems($etalaseOp['id'], new Request)['data'];
        $this->opnameService->saveCounts($etalaseOp['id'], [[
            'id' => $etItems[0]['id'],
            'unit_id' => 1,
            'counted_unit_quantity' => 15,
        ]]);
        $this->opnameService->post($etalaseOp['id'], true);

        // Pastikan Etalase jadi 15, sedangkan Gudang Cabang tetap 50 (100% independen)
        $etStock = (float) DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->value('quantity');
        $gdStock = (float) DB::table('warehouse_stocks')->where('warehouse_id', 2)->where('product_variant_id', 1)->value('quantity');
        $this->assertSame(15.0, $etStock);
        $this->assertSame(50.0, $gdStock);
    }

    public function test_batch_expiry_reconciliation_new_batch_and_auto_writeoff(): void
    {
        $owner = $this->createMerchantUser(1, 'owner-batch@a.test', true, [], 'owner');
        $this->actingAs($owner, 'merchant');

        // Variant 2 (Susu UHT, track_expiry = true) di Etalase WH 1:
        // warehouse_stocks = 20
        // Batch 101 (exp 2026-12-01 - EXPIRED): 3
        // Batch 102 (exp 2027-01-15): 10
        // Batch 103 (exp 2027-04-20): 7
        $created = $this->opnameService->create([
            'warehouse_id' => 1,
            'opname_date' => '2026-12-14',
            'opname_type' => 'expiry',
            'count_mode' => 'guided',
            'reconciliation_mode' => 'delta_from_count_time',
            'auto_start' => true,
        ]);
        $opnameId = $created['primary']['id'];

        $items = $this->opnameService->getItems($opnameId, new Request)['data'];
        $milk = collect($items)->firstWhere('product_variant_id', 2);
        $this->assertNotNull($milk);
        $this->assertTrue($milk['is_batch_tracked']);
        $this->assertCount(3, $milk['batches']);

        // Hitung per batch:
        // - Exp 2026-12-01: sistem 3 -> fisik 2 (-1 selisih opname), lalu tandai write_off_on_post (-2 write-off)
        // - Exp 2027-01-15: sistem 10 -> fisik 10 (cocok)
        // - Exp 2027-04-20: sistem 7 -> fisik 5 (-2 selisih opname, bukan FEFO acak!)
        // - Temuan baru Exp 2027-06-01: sistem 0 -> fisik 4 (+4)
        $b1 = collect($milk['batches'])->firstWhere('expiry_date', '2026-12-01');
        $b2 = collect($milk['batches'])->firstWhere('expiry_date', '2027-01-15');
        $b3 = collect($milk['batches'])->firstWhere('expiry_date', '2027-04-20');

        $this->opnameService->saveCounts($opnameId, [[
            'id' => $milk['id'],
            'unit_id' => 1,
            'batches' => [
                ['id' => $b1['id'], 'stock_batch_id' => $b1['stock_batch_id'], 'batch_number' => 'LOT-EXP', 'expiry_date' => '2026-12-01', 'counted_quantity' => 2, 'expired_action' => 'write_off_on_post'],
                ['id' => $b2['id'], 'stock_batch_id' => $b2['stock_batch_id'], 'batch_number' => 'LOT-A', 'expiry_date' => '2027-01-15', 'counted_quantity' => 10, 'expired_action' => 'keep_expired'],
                ['id' => $b3['id'], 'stock_batch_id' => $b3['stock_batch_id'], 'batch_number' => 'LOT-B', 'expiry_date' => '2027-04-20', 'counted_quantity' => 5, 'expired_action' => 'keep_expired'],
                ['batch_number' => 'LOT-NEW', 'expiry_date' => '2027-06-01', 'counted_quantity' => 4, 'expired_action' => 'keep_expired'],
            ],
        ]]);

        $this->opnameService->submit($opnameId);
        $review = $this->opnameService->getVarianceReview($opnameId);
        $this->assertCount(1, $review['scheduled_writeoffs']);

        $this->opnameService->post($opnameId);

        // Total opname delta = (-1) + 0 + (-2) + (+4) = +1 -> 21, lalu auto writeoff -2 -> 19!
        $finalQty = (float) DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 2)->value('quantity');
        $this->assertSame(19.0, $finalQty);

        // Pastikan batch spesifik terpotong dan ter-writeoff akurat (0 drift)
        $batchesAfter = DB::table('stock_batches')
            ->where('warehouse_id', 1)
            ->where('product_variant_id', 2)
            ->get(['expiry_date', 'qty_remaining'])
            ->mapWithKeys(fn ($b) => [Carbon::parse((string) $b->expiry_date)->toDateString() => (float) $b->qty_remaining]);
        $this->assertSame(0.0, $batchesAfter['2026-12-01']);
        $this->assertSame(10.0, $batchesAfter['2027-01-15']);
        $this->assertSame(5.0, $batchesAfter['2027-04-20']);
        $this->assertSame(4.0, $batchesAfter['2027-06-01']);

        // Pastikan mutasi stock_opname (+1) dan expiry_writeoff (-2) tercatat terpisah
        $opnameMut = DB::table('stock_mutations')->where('reference_type', 'stock_opname')->where('reference_id', $opnameId)->first();
        $woMut = DB::table('stock_mutations')->where('mutation_type', 'expiry_writeoff')->first();
        $this->assertNotNull($opnameMut);
        $this->assertSame(1.0, (float) $opnameMut->quantity);
        $this->assertNotNull($woMut);
        $this->assertSame(-2.0, (float) $woMut->quantity);
    }

    public function test_live_pos_sale_during_opname_is_preserved_in_delta_mode(): void
    {
        $owner = $this->createMerchantUser(1, 'owner-live@a.test', true, [], 'owner');
        $this->actingAs($owner, 'merchant');

        Carbon::setTestNow('2026-12-14 09:00:00');
        $created = $this->opnameService->create([
            'warehouse_id' => 1,
            'opname_date' => '2026-12-14',
            'opname_type' => 'partial',
            'count_mode' => 'guided',
            'reconciliation_mode' => 'delta_from_count_time',
            'scope_filters' => ['product_variant_ids' => [1]],
            'auto_start' => true,
        ]);
        $opnameId = $created['primary']['id'];
        $item = $this->opnameService->getItems($opnameId, new Request)['data'][0];

        // Hitung pukul 09:10: sistem 20, fisik 18 (selisih -2)
        Carbon::setTestNow('2026-12-14 09:10:00');
        $this->opnameService->saveCounts($opnameId, [[
            'id' => $item['id'],
            'unit_id' => 1,
            'counted_unit_quantity' => 18,
        ]]);

        // Pukul 09:15: Kasir POS menjual 3 pcs (saldo live menjadi 17)
        Carbon::setTestNow('2026-12-14 09:15:00');
        DB::transaction(function (): void {
            $this->stockService->recordMutation(
                warehouseId: 1,
                productVariantId: 1,
                baseQuantity: -3,
                mutationType: 'sales_out',
                referenceType: 'pos_order',
                referenceNumber: 'POS-LIVE-001',
            );
        });

        // Pukul 09:30: Submit & Review mendeteksi mutasi live, lalu Post delta murni (-2)
        Carbon::setTestNow('2026-12-14 09:30:00');
        $this->opnameService->submit($opnameId);
        $review = $this->opnameService->getVarianceReview($opnameId);
        $this->assertCount(1, $review['movements_during_count_items']);

        $this->opnameService->post($opnameId);

        // Saldo akhir harus 17 + (-2) = 15 (penjualan kasir 3 pcs tidak terhapus!)
        $finalQty = (float) DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->value('quantity');
        $this->assertSame(15.0, $finalQty);
    }

    public function test_csv_worksheet_export_hides_system_qty_on_blind_and_imports_counts(): void
    {
        $owner = $this->createMerchantUser(1, 'owner-csv@a.test', true, [], 'owner');
        $this->actingAs($owner, 'merchant');

        $created = $this->opnameService->create([
            'warehouse_id' => 1,
            'opname_date' => '2026-12-14',
            'opname_type' => 'partial',
            'count_mode' => 'blind',
            'reconciliation_mode' => 'delta_from_count_time',
            'scope_filters' => ['product_variant_ids' => [1]],
            'auto_start' => true,
        ]);
        $opnameId = $created['primary']['id'];

        $stream = $this->opnameService->streamExportWorksheetCsv($opnameId);
        $this->assertInstanceOf(StreamedResponse::class, $stream);

        ob_start();
        $stream->sendContent();
        $csvOutput = (string) ob_get_clean();

        // Blind mode: header tidak boleh memuat kolom "Stok Sistem"
        $this->assertStringNotContainsString('Stok Sistem', $csvOutput);
        $this->assertStringContainsString('SKU-001', $csvOutput);

        // Import CSV dengan hitungan 22 Pcs
        $csvImport = "SKU,Nama Produk,Varian,Satuan,Lacak Batch,No Batch,Tanggal Expired (YYYY-MM-DD),Jumlah Hitung Fisik,Aksi Expired (keep_expired/write_off_on_post),Catatan\n"
            ."SKU-001,Air Mineral,600ml,PCS,TIDAK,,,22,keep_expired,Hasil hitung CSV\n";
        $file = UploadedFile::fake()->createWithContent('opname.csv', $csvImport);

        $imported = $this->opnameService->importWorksheetCsv($opnameId, $file);
        $this->assertSame(1, $imported['imported_items_count']);

        $this->opnameService->submit($opnameId);
        $this->opnameService->post($opnameId);

        $finalQty = (float) DB::table('warehouse_stocks')->where('warehouse_id', 1)->where('product_variant_id', 1)->value('quantity');
        $this->assertSame(22.0, $finalQty);
    }

    // =========================================================================
    // Test Helpers & In-Memory SQLite Schema
    // =========================================================================

    private function createMerchantUser(int $merchantId, string $email, bool $allBranches, array $permissions, ?string $roleName = null): User
    {
        $userId = DB::table('users')->insertGetId([
            'merchant_id' => $merchantId,
            'name' => explode('@', $email)[0],
            'email' => $email,
            'password' => bcrypt('secret'),
            'is_all_branches' => $allBranches,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /** @var User $user */
        $user = User::withoutGlobalScopes()->findOrFail($userId);

        app(PermissionRegistrar::class)->setPermissionsTeamId($merchantId);
        if ($roleName !== null) {
            $role = Role::query()->firstOrCreate([
                'name' => $roleName,
                'guard_name' => 'merchant',
                'merchant_id' => $merchantId,
            ]);
            $user->assignRole($role);
        }

        foreach ($permissions as $permName) {
            $perm = Permission::query()->firstOrCreate([
                'name' => $permName,
                'guard_name' => 'merchant',
            ]);
            $user->givePermissionTo($perm);
        }

        return $user;
    }

    private function seedBaselineData(): void
    {
        DB::table('merchants')->insert([
            [
                'id' => 1,
                'name' => 'Merchant A',
                'status' => 'active',
                'timezone' => 'Asia/Jakarta',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Merchant B',
                'status' => 'active',
                'timezone' => 'Asia/Jakarta',
                'metadata' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('modules')->insert([
            ['id' => 1, 'code' => 'inventory', 'name' => 'Inventory', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('merchant_modules')->insert([
            ['merchant_id' => 1, 'module_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => 2, 'module_id' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Pusat', 'code' => 'HO', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang Selatan', 'code' => 'CS', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Etalase Cabang Pusat', 'code' => 'OUT-HO', 'type' => 'storage', 'is_system_outlet' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Gudang Cabang Pusat', 'code' => 'WH-HO', 'type' => 'storage', 'is_system_outlet' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Etalase Cabang Selatan', 'code' => 'OUT-CS', 'type' => 'storage', 'is_system_outlet' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 2, 'is_primary' => false, 'is_active' => true],
            ['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 3, 'is_primary' => true, 'is_active' => true],
        ]);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true],
            ['id' => 2, 'merchant_id' => null, 'name' => 'Dus', 'code' => 'DUS', 'is_active' => true],
        ]);

        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Air Mineral', 'type' => 'product', 'track_stock' => true, 'track_expiry' => false, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Susu UHT 1L', 'type' => 'product', 'track_stock' => true, 'track_expiry' => true, 'is_active' => true],
        ]);

        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => '600ml', 'sku' => 'SKU-001', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'product_id' => 2, 'name' => 'Full Cream', 'sku' => 'SKU-002', 'is_active' => true],
        ]);

        DB::table('product_variant_units')->insert([
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 3000, 'barcode' => '899001', 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 2, 'is_base' => false, 'conversion_value' => 12, 'cost' => 36000, 'barcode' => '899002', 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 2, 'unit_id' => 1, 'is_base' => true, 'conversion_value' => 1, 'cost' => 15000, 'barcode' => '899003', 'is_active' => true],
        ]);

        DB::table('warehouse_stocks')->insert([
            ['merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 1, 'quantity' => 20, 'avg_cost' => 3000, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => 1, 'warehouse_id' => 2, 'product_variant_id' => 1, 'quantity' => 50, 'avg_cost' => 3000, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 2, 'quantity' => 20, 'avg_cost' => 15000, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('stock_batches')->insert([
            ['merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 2, 'batch_number' => 'LOT-EXP', 'expiry_date' => '2026-12-01', 'qty_received' => 3, 'qty_remaining' => 3, 'unit_cost' => 15000, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 2, 'batch_number' => 'LOT-A', 'expiry_date' => '2027-01-15', 'qty_received' => 10, 'qty_remaining' => 10, 'unit_cost' => 15000, 'created_at' => now(), 'updated_at' => now()],
            ['merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 2, 'batch_number' => 'LOT-B', 'expiry_date' => '2027-04-20', 'qty_received' => 7, 'qty_remaining' => 7, 'unit_cost' => 15000, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function createSchema(): void
    {
        foreach ([
            'stock_opname_item_batches', 'stock_opname_items', 'stock_opnames',
            'stock_expiry_writeoff_items', 'stock_expiry_writeoffs',
            'stock_mutation_batches', 'stock_batches', 'stock_mutations', 'warehouse_stocks',
            'product_unit_conversions', 'product_variant_units', 'product_variants', 'product_categories', 'categories', 'products', 'units',
            'branch_warehouses', 'warehouses', 'user_branches', 'branches',
            'model_has_permissions', 'model_has_roles', 'role_has_permissions', 'permissions', 'roles',
            'merchant_modules', 'plan_modules', 'subscriptions', 'modules', 'users', 'merchants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('ulid')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('status')->default('active');
            $table->string('timezone')->default('Asia/Jakarta');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->boolean('is_all_branches')->default(true);
            $table->boolean('is_active')->default(true);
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
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('module_id');
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('merchant');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name')->default('merchant');
            $table->timestamps();
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id');
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_system_outlet')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branch_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('track_stock')->default(true);
            $table->boolean('track_expiry')->default(false);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->boolean('is_base')->default(false);
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->decimal('cost', 18, 4)->nullable();
            $table->string('barcode')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('product_unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4);
        });

        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('avg_cost', 18, 4)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'warehouse_id', 'product_variant_id']);
        });

        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type', 40);
            $table->decimal('quantity', 15, 4);
            $table->decimal('quantity_before', 15, 4);
            $table->decimal('quantity_after', 15, 4);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->decimal('avg_cost_after', 18, 4)->default(0);
            $table->string('reference_type', 100)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 50)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->useCurrent();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('batch_number', 80)->nullable();
            $table->date('expiry_date');
            $table->decimal('qty_received', 15, 4)->default(0);
            $table->decimal('qty_remaining', 15, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->string('source_type', 100)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->unique(['product_variant_id', 'warehouse_id', 'expiry_date']);
        });

        Schema::create('stock_mutation_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('stock_mutation_id');
            $table->unsignedBigInteger('stock_batch_id');
            $table->decimal('quantity', 15, 4);
            $table->timestamps();
        });

        Schema::create('stock_expiry_writeoffs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('reference_no')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stock_expiry_writeoff_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_expiry_writeoff_id');
            $table->unsignedBigInteger('stock_batch_id');
            $table->decimal('quantity', 15, 4);
            $table->timestamps();
        });

        $migration = require base_path('Modules/Inventory/database/migrations/2026_12_14_100000_create_stock_opnames_tables.php');
        $migration->up();
    }
}
