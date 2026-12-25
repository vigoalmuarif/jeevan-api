<?php

declare(strict_types=1);

namespace Tests\Feature\Product;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Product\Services\ProductService;
use Modules\Product\Services\ProductVariantUnitService;
use Modules\Product\Transformers\ProductResource;
use Modules\User\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProductCreateEditAuditTest extends TestCase
{
    private Merchant $merchantA;

    private Merchant $merchantB;

    private User $ownerA;

    private User $staffNoPermA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();
        Cache::flush();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    public function test_unauthenticated_and_unauthorized_requests_are_rejected(): void
    {
        $this->getJson('/api/products')->assertUnauthorized();
        $this->postJson('/api/products', [])->assertUnauthorized();

        $this->actingAs($this->staffNoPermA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Produk Tanpa Izin',
                'sku' => 'NO-PERM-1',
                'base_unit_id' => 1,
            ])
            ->assertForbidden();

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Kopi Susu',
                'sku' => 'KS-001',
                'base_unit_id' => 1,
                'default_price' => 20000,
            ])
            ->assertCreated();

        $productId = (int) DB::table('products')->where('merchant_id', 1)->value('id');

        $this->actingAs($this->staffNoPermA, 'merchant')
            ->patchJson("/api/products/{$productId}", ['name' => 'Diubah Tanpa Izin'])
            ->assertForbidden();
    }

    public function test_create_product_with_atomic_modifier_groups_and_rollback_on_invalid_modifier(): void
    {
        $response = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'type' => 'product',
                'name' => 'Es Kopi Susu Aren',
                'sku' => 'KSA-01',
                'base_unit_id' => 1,
                'cost' => 8000,
                'default_price' => 22000,
                'modifier_group_ids' => [1],
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Es Kopi Susu Aren')
            ->assertJsonPath('data.modifier_groups.0.id', 1)
            ->assertJsonPath('data.modifier_groups.0.name', 'Level Gula');

        $this->assertDatabaseHas('product_modifier_groups', [
            'merchant_id' => 1,
            'modifier_group_id' => 1,
        ]);

        // Cross-merchant modifier_group_id (id=2 milik Merchant B) harus gagal 422 dan rollback transaksi
        $beforeCount = DB::table('products')->where('merchant_id', 1)->count();

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'type' => 'product',
                'name' => 'Produk Gagal Modifier',
                'sku' => 'FAIL-MOD-01',
                'base_unit_id' => 1,
                'modifier_group_ids' => [2],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['modifier_group_ids.0']);

        $this->assertSame($beforeCount, DB::table('products')->where('merchant_id', 1)->count());
        $this->assertDatabaseMissing('product_variants', ['sku' => 'FAIL-MOD-01']);

        // Uji atomic rollback langsung pada service layer juga
        MerchantContext::set($this->merchantA);
        try {
            app(ProductService::class)->create([
                'name' => 'Produk Gagal Service',
                'sku' => 'FAIL-SVC-01',
                'base_unit_id' => 1,
                'modifier_group_ids' => [2],
            ]);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('modifier_group_ids', $e->errors());
        }
        $this->assertDatabaseMissing('products', ['name' => 'Produk Gagal Service']);
    }

    public function test_sku_can_be_reused_after_soft_delete_while_active_duplicate_fails(): void
    {
        $createRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Matcha Latte',
                'sku' => 'MATCHA-01',
                'base_unit_id' => 1,
                'default_price' => 25000,
            ])
            ->assertCreated();

        $productId = (int) $createRes->json('data.id');

        // Duplikat SKU saat produk masih aktif harus ditolak 422
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Matcha Latte Duplicate',
                'sku' => 'MATCHA-01',
                'base_unit_id' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sku']);

        // Soft-delete produk pertama
        $this->actingAs($this->ownerA, 'merchant')
            ->deleteJson("/api/products/{$productId}")
            ->assertNoContent();

        // Reuse SKU yang sama setelah soft-delete harus berhasil 201
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Matcha Latte Reborn',
                'sku' => 'MATCHA-01',
                'base_unit_id' => 1,
                'default_price' => 26000,
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Matcha Latte Reborn')
            ->assertJsonPath('data.variants.0.sku', 'MATCHA-01');
    }

    public function test_update_guards_type_immutability_description_clearing_and_tax_rate(): void
    {
        $createRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'type' => 'product',
                'name' => 'Roti Bakar',
                'description' => 'Roti panggang isi cokelat',
                'is_taxable' => true,
                'tax_rate' => 11,
                'sku' => 'ROTI-01',
                'base_unit_id' => 1,
                'default_price' => 15000,
            ])
            ->assertCreated();

        $productId = (int) $createRes->json('data.id');

        // Mengubah type harus ditolak 422
        $this->actingAs($this->ownerA, 'merchant')
            ->patchJson("/api/products/{$productId}", [
                'type' => 'service',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type']);

        // Mengaktifkan pajak tanpa tax_rate (kosong/null) harus ditolak 422
        $this->actingAs($this->ownerA, 'merchant')
            ->patchJson("/api/products/{$productId}", [
                'is_taxable' => true,
                'tax_rate' => null,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tax_rate']);

        // Mengosongkan description dan mematikan is_taxable harus membersihkan tax_rate ke null
        $updateRes = $this->actingAs($this->ownerA, 'merchant')
            ->patchJson("/api/products/{$productId}", [
                'description' => null,
                'is_taxable' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.is_taxable', false)
            ->assertJsonPath('data.tax_rate', null);

        $this->assertSame('product', $updateRes->json('data.type'));
    }

    public function test_variant_update_and_default_promotion_and_last_default_guard(): void
    {
        $createRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'type' => 'product',
                'name' => 'Americano',
                'variants' => [
                    [
                        'sku' => 'AMR-HOT',
                        'name' => 'Hot',
                        'is_default' => true,
                        'base_unit_id' => 1,
                        'default_price' => 18000,
                    ],
                    [
                        'sku' => 'AMR-ICE',
                        'name' => 'Iced',
                        'is_default' => false,
                        'base_unit_id' => 1,
                        'default_price' => 20000,
                    ],
                ],
            ])
            ->assertCreated();

        $productId = (int) $createRes->json('data.id');
        $variants = collect($createRes->json('data.variants'));
        $hotId = (int) $variants->firstWhere('sku', 'AMR-HOT')['id'];
        $iceId = (int) $variants->firstWhere('sku', 'AMR-ICE')['id'];

        // Update SKU dan nama varian + audit updated_by
        $this->actingAs($this->ownerA, 'merchant')
            ->patchJson("/api/products/{$productId}/variants/{$iceId}", [
                'sku' => 'AMR-ICED-L',
                'name' => 'Iced Large',
            ])
            ->assertOk();

        $this->assertDatabaseHas('product_variants', [
            'id' => $iceId,
            'sku' => 'AMR-ICED-L',
            'name' => 'Iced Large',
            'updated_by' => $this->ownerA->id,
        ]);

        // Nonaktifkan varian default pertama -> varian kedua otomatis dipromosikan menjadi default
        $this->actingAs($this->ownerA, 'merchant')
            ->patchJson("/api/products/{$productId}/variants/{$hotId}", [
                'is_active' => false,
            ])
            ->assertOk();

        $this->assertDatabaseHas('product_variants', [
            'id' => $hotId,
            'is_active' => false,
            'is_default' => false,
        ]);
        $this->assertDatabaseHas('product_variants', [
            'id' => $iceId,
            'is_active' => true,
            'is_default' => true,
        ]);

        // Varian default terakhir tidak boleh dinonaktifkan
        $this->actingAs($this->ownerA, 'merchant')
            ->patchJson("/api/products/{$productId}/variants/{$iceId}", [
                'is_active' => false,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active']);
    }

    public function test_variant_unit_restore_avoids_barcode_collision_and_blocks_recipe_in_use_delete(): void
    {
        $createRes = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'type' => 'product',
                'name' => 'Air Mineral',
                'variants' => [
                    [
                        'sku' => 'AIR-1',
                        'name' => '600ml',
                        'is_default' => true,
                        'base_unit_id' => 1,
                        'additional_units' => [
                            ['unit_id' => 2, 'conversion_value' => 24, 'barcode' => 'BC-DUS-OLD', 'default_price' => 45000],
                        ],
                    ],
                    [
                        'sku' => 'AIR-2',
                        'name' => '1500ml',
                        'is_default' => false,
                        'base_unit_id' => 1,
                        'additional_units' => [
                            ['unit_id' => 2, 'conversion_value' => 24, 'barcode' => 'BC-DUS-SIBLING', 'default_price' => 60000],
                        ],
                    ],
                ],
            ])
            ->assertCreated();

        $variants = collect($createRes->json('data.variants'));
        $var1 = $variants->firstWhere('sku', 'AIR-1');
        $var2 = $variants->firstWhere('sku', 'AIR-2');
        $var1BoxUnitId = (int) collect($var1['units'])->firstWhere('is_base', false)['id'];

        // Hapus satuan tambahan (soft-delete pada semua varian produk ini)
        $this->actingAs($this->ownerA, 'merchant')
            ->deleteJson("/api/variant-units/{$var1BoxUnitId}")
            ->assertNoContent();

        // Pakai barcode lama milik sibling pada produk baru (valid karena sebelumnya sudah soft-deleted)
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Produk Baru Pakai Barcode Lama',
                'sku' => 'NEW-BC-1',
                'base_unit_id' => 1,
                'barcode' => 'BC-DUS-SIBLING',
            ])
            ->assertCreated();

        // Tambahkan kembali unit_id=2 ke varian 1 -> sibling unit ter-restore tanpa 500 & barcode bentrok dinull-kan
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson("/api/variants/{$var1['id']}/units", [
                'unit_id' => 2,
                'conversion_value' => 24,
                'barcode' => 'BC-DUS-NEW',
                'default_price' => 46000,
            ])
            ->assertCreated();

        $restoredSibling = DB::table('product_variant_units')
            ->where('product_variant_id', $var2['id'])
            ->where('unit_id', 2)
            ->whereNull('deleted_at')
            ->first();

        $this->assertNotNull($restoredSibling);
        $this->assertNull($restoredSibling->barcode);

        // Jika satuan dipakai pada product_recipe_items -> penghapusan harus diblokir 422
        $newVar1BoxUnitId = (int) DB::table('product_variant_units')
            ->where('product_variant_id', $var1['id'])
            ->where('unit_id', 2)
            ->whereNull('deleted_at')
            ->value('id');

        DB::table('product_recipe_items')->insert([
            'merchant_id' => 1,
            'product_recipe_id' => 1,
            'ingredient_variant_unit_id' => $newVar1BoxUnitId,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->ownerA, 'merchant')
            ->deleteJson("/api/variant-units/{$newVar1BoxUnitId}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unit']);

        DB::table('product_recipe_items')->truncate();

        // Jika satuan dipakai pada modifier_option_recipes -> penghapusan juga harus diblokir 422
        DB::table('modifier_option_recipes')->insert([
            'merchant_id' => 1,
            'modifier_option_id' => 1,
            'ingredient_variant_unit_id' => $newVar1BoxUnitId,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->ownerA, 'merchant')
            ->deleteJson("/api/variant-units/{$newVar1BoxUnitId}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unit']);
    }

    public function test_cross_merchant_isolation_for_references_and_mutations(): void
    {
        // Merchant A mencoba pakai resource milik Merchant B -> 422
        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Cross Brand',
                'sku' => 'CROSS-1',
                'base_unit_id' => 1,
                'brand_id' => 2, // milik Merchant B
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['brand_id']);

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Cross Category',
                'sku' => 'CROSS-2',
                'base_unit_id' => 1,
                'category_ids' => [2], // milik Merchant B
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category_ids.0']);

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Cross Supplier',
                'sku' => 'CROSS-3',
                'base_unit_id' => 1,
                'supplier_ids' => [2], // milik Merchant B
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['supplier_ids.0']);

        $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Cross Unit',
                'sku' => 'CROSS-4',
                'base_unit_id' => 3, // milik Merchant B
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['base_unit_id']);

        // Merchant A membuat produk valid
        $created = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Produk Milik A',
                'sku' => 'OWN-A-1',
                'base_unit_id' => 1,
                'default_price' => 10000,
            ])
            ->assertCreated()
            ->json('data');

        $productId = (int) $created['id'];
        $variantId = (int) $created['variants'][0]['id'];
        $variantUnitId = (int) $created['variants'][0]['units'][0]['id'];

        // Merchant B tidak boleh baca, ubah, atau hapus produk/varian/unit milik Merchant A
        $this->actingAs($this->ownerB, 'merchant')
            ->getJson("/api/products/{$productId}")
            ->assertNotFound();

        $this->actingAs($this->ownerB, 'merchant')
            ->patchJson("/api/products/{$productId}", ['name' => 'Hack B'])
            ->assertNotFound();

        $this->actingAs($this->ownerB, 'merchant')
            ->deleteJson("/api/products/{$productId}")
            ->assertNotFound();

        $this->actingAs($this->ownerB, 'merchant')
            ->patchJson("/api/products/{$productId}/variants/{$variantId}", ['name' => 'Hack Variant'])
            ->assertNotFound();

        $this->actingAs($this->ownerB, 'merchant')
            ->patchJson("/api/variant-units/{$variantUnitId}", ['default_price' => 1])
            ->assertNotFound();
    }

    public function test_product_resource_handles_missing_unit_relation_without_error(): void
    {
        $created = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => 'Produk Unit Terhapus',
                'sku' => 'NULL-UNIT-1',
                'base_unit_id' => 10,
            ])
            ->assertCreated();

        $productId = (int) $created->json('data.id');

        // Simulasikan unit hilang di DB sehingga relasi unit bernilai null
        DB::table('units')->where('id', 10)->delete();

        MerchantContext::set($this->merchantA);
        $product = app(ProductService::class)->find($productId);
        $payload = (new ProductResource($product))->resolve();

        $this->assertNull($payload['units'][0]['unit']);
        $this->assertNull($payload['variants'][0]['units'][0]['unit']);
    }

    public function test_create_multi_variant_product_with_categories_and_branch_overrides_avoids_n_plus_one(): void
    {
        MerchantContext::set($this->merchantA);
        $this->actingAs($this->ownerA, 'merchant');

        $variantsPayload = [];
        for ($i = 1; $i <= 5; $i++) {
            $variantsPayload[] = [
                'sku' => "N1-VAR-{$i}",
                'name' => "Varian {$i}",
                'is_default' => $i === 1,
                'base_unit_id' => 1,
                'cost' => 1000 * $i,
                'default_price' => 2000 * $i,
                'additional_units' => [
                    ['unit_id' => 2, 'conversion_value' => 12, 'cost' => 11000, 'default_price' => 22000],
                    ['unit_id' => 11, 'conversion_value' => 24, 'cost' => 21000, 'default_price' => 42000],
                ],
            ];
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $product = app(ProductService::class)->create([
            'type' => 'product',
            'name' => 'Produk Anti N+1',
            'can_be_sold' => true,
            'category_ids' => [1, 11, 12, 13],
            'variants' => $variantsPayload,
            'branch_overrides' => [
                ['branch_id' => 1, 'override_type' => 'include'],
                ['branch_id' => 2, 'override_type' => 'include'],
                ['branch_id' => 3, 'override_type' => 'exclude'],
            ],
        ]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(5, $product->variants);
        $this->assertSame(3, DB::table('product_unit_conversions')->where('product_id', $product->id)->count());
        $this->assertSame(15, DB::table('product_variant_units')->where('merchant_id', 1)->count());
        $this->assertSame(15, DB::table('branch_product_overrides')->where('merchant_id', 1)->count());
        $this->assertSame(10, DB::table('branch_active_products')->where('merchant_id', 1)->count());

        $countMatching = static fn (string $needle): int => collect($queries)
            ->filter(static fn (array $q): bool => str_contains(strtolower($q['query']), $needle))
            ->count();

        $this->assertLessThanOrEqual(2, $countMatching('from "categories"'));
        $this->assertLessThanOrEqual(3, $countMatching('from "units"'));
        $this->assertLessThanOrEqual(1, $countMatching('from "branches"'));
        $this->assertSame(1, $countMatching('insert into "product_unit_conversions"'));
        $this->assertLessThanOrEqual(5, $countMatching('insert into "product_variant_units"'));
        $this->assertSame(1, $countMatching('into "branch_product_overrides"'));
    }

    public function test_add_variant_unit_on_multi_variant_product_avoids_n_plus_one(): void
    {
        MerchantContext::set($this->merchantA);
        $this->actingAs($this->ownerA, 'merchant');

        $variantsPayload = [];
        for ($i = 1; $i <= 5; $i++) {
            $variantsPayload[] = [
                'sku' => "VU-BATCH-{$i}",
                'name' => "Varian {$i}",
                'is_default' => $i === 1,
                'base_unit_id' => 1,
                'cost' => 1000,
                'default_price' => 2000,
            ];
        }

        $product = app(ProductService::class)->create([
            'type' => 'product',
            'name' => 'Produk Tambah Satuan Batch',
            'variants' => $variantsPayload,
        ]);

        $defaultVariantId = (int) $product->variants->firstWhere('is_default', true)->id;

        DB::flushQueryLog();
        DB::enableQueryLog();

        $createdUnit = app(ProductVariantUnitService::class)->create($defaultVariantId, [
            'unit_id' => 2,
            'conversion_value' => 12,
            'default_price' => 22000,
        ]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($defaultVariantId, (int) $createdUnit->product_variant_id);
        $this->assertSame(5, DB::table('product_variant_units')->where('unit_id', 2)->whereNull('deleted_at')->count());

        $selectVariantUnitQueries = collect($queries)
            ->filter(static fn (array $q): bool => str_contains(strtolower($q['query']), 'select')
                && str_contains(strtolower($q['query']), '"product_variant_units"'))
            ->count();
        $insertVariantUnitQueries = collect($queries)
            ->filter(static fn (array $q): bool => str_contains(strtolower($q['query']), 'insert into "product_variant_units"'))
            ->count();

        $this->assertLessThanOrEqual(1, $selectVariantUnitQueries);
        $this->assertLessThanOrEqual(2, $insertVariantUnitQueries);
    }

    public function test_product_index_pagination_does_not_lazy_load_heavy_relations(): void
    {
        MerchantContext::set($this->merchantA);
        $this->actingAs($this->ownerA, 'merchant');

        for ($i = 1; $i <= 3; $i++) {
            $p = app(ProductService::class)->create([
                'type' => 'product',
                'name' => "Produk Index {$i}",
                'sku' => "IDX-{$i}",
                'base_unit_id' => 1,
                'category_ids' => [1],
                'supplier_ids' => [1],
                'default_price' => 15000,
            ]);

            DB::table('product_images')->insert([
                'merchant_id' => 1,
                'product_id' => $p->id,
                'path' => "merchants/1/products/{$p->id}/img.jpg",
                'sort_order' => 0,
            ]);
            $variant = $p->variants->first();
            DB::table('product_variant_images')->insert([
                'merchant_id' => 1,
                'product_variant_id' => $variant->id,
                'path' => "merchants/1/products/{$p->id}/variants/{$variant->id}/img.jpg",
                'sort_order' => 0,
            ]);
            DB::table('product_prices')->insert([
                'merchant_id' => 1,
                'product_variant_unit_id' => $variant->units->first()->id,
                'min_qty' => 2,
                'price' => 14000,
                'pricing_mode' => 'fixed',
                'is_active' => true,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->actingAs($this->ownerA, 'merchant')
            ->getJson('/api/products?per_page=10')
            ->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(3, $res->json('data'));
        $this->assertSame('Minuman', $res->json('data.0.categories.0.name'));
        $this->assertSame('Supplier A', $res->json('data.0.suppliers.0.name'));
        $this->assertSame('PCS', $res->json('data.0.variants.0.units.0.unit.code'));

        foreach (['product_images', 'product_variant_images', 'product_unit_conversions', 'product_prices'] as $heavyTable) {
            $hits = collect($queries)
                ->filter(static fn (array $q): bool => str_contains(strtolower($q['query']), $heavyTable))
                ->count();
            $this->assertSame(0, $hits, "Heavy table {$heavyTable} should not be queried on index pagination.");
        }
    }

    public function test_product_validation_errors_return_human_readable_indonesian_messages(): void
    {
        $response = $this->actingAs($this->ownerA, 'merchant')
            ->postJson('/api/products', [
                'name' => '',
                'variants' => [
                    [
                        'sku' => '',
                        'base_unit_id' => '',
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'variants.0.sku', 'variants.0.base_unit_id']);

        $errors = $response->json('errors');
        $this->assertSame('Nama produk wajib diisi.', $errors['name'][0] ?? null);
        $this->assertSame('Kode SKU varian wajib diisi.', $errors['variants.0.sku'][0] ?? null);
        $this->assertSame('Satuan dasar wajib dipilih.', $errors['variants.0.base_unit_id'][0] ?? null);

        $summary = (string) $response->json('message');
        $this->assertStringNotContainsString('field is required', $summary);
        $this->assertStringNotContainsString('more error', $summary);
        $this->assertStringContainsString('dan 2 kesalahan lainnya', $summary);
    }

    private function seedFixtures(): void
    {
        DB::table('merchants')->insert([
            [
                'id' => 1,
                'name' => 'Merchant A',
                'slug' => 'merchant-a',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Merchant B',
                'slug' => 'merchant-b',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);

        DB::table('users')->insert([
            [
                'id' => 1,
                'merchant_id' => 1,
                'name' => 'Owner A',
                'email' => 'owner-a@test.local',
                'username' => 'owner_a',
                'password' => 'secret',
                'is_active' => true,
                'is_owner' => true,
            ],
            [
                'id' => 2,
                'merchant_id' => 1,
                'name' => 'Staff No Perm A',
                'email' => 'staff-a@test.local',
                'username' => 'staff_a',
                'password' => 'secret',
                'is_active' => true,
                'is_owner' => false,
            ],
            [
                'id' => 3,
                'merchant_id' => 2,
                'name' => 'Owner B',
                'email' => 'owner-b@test.local',
                'username' => 'owner_b',
                'password' => 'secret',
                'is_active' => true,
                'is_owner' => true,
            ],
        ]);

        $this->ownerA = User::query()->findOrFail(1);
        $this->staffNoPermA = User::query()->findOrFail(2);
        $this->ownerB = User::query()->findOrFail(3);

        foreach (['product.view', 'product.create', 'product.update', 'product.delete'] as $permName) {
            Permission::query()->create(['name' => $permName, 'guard_name' => 'merchant']);
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId(1);
        $ownerRoleA = Role::query()->create(['merchant_id' => 1, 'name' => 'owner', 'guard_name' => 'merchant']);
        $this->ownerA->assignRole($ownerRoleA);

        app(PermissionRegistrar::class)->setPermissionsTeamId(2);
        $ownerRoleB = Role::query()->create(['merchant_id' => 2, 'name' => 'owner', 'guard_name' => 'merchant']);
        $this->ownerB->assignRole($ownerRoleB);

        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true],
            ['id' => 2, 'merchant_id' => null, 'name' => 'Dus', 'code' => 'DUS', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Unit B', 'code' => 'UNB', 'is_active' => true],
            ['id' => 10, 'merchant_id' => 1, 'name' => 'Temp Unit', 'code' => 'TMP', 'is_active' => true],
            ['id' => 11, 'merchant_id' => 1, 'name' => 'Karton', 'code' => 'KRT', 'is_active' => true],
            ['id' => 12, 'merchant_id' => 1, 'name' => 'Pack', 'code' => 'PCK', 'is_active' => true],
        ]);

        DB::table('brands')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Brand A', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Brand B', 'is_active' => true],
        ]);

        DB::table('categories')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Minuman', 'code' => 'MIN', 'slug' => 'minuman', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Kategori B', 'code' => 'KATB', 'slug' => 'kategori-b', 'is_active' => true],
            ['id' => 11, 'merchant_id' => 1, 'name' => 'Kopi', 'code' => 'KOP', 'slug' => 'kopi', 'is_active' => true],
            ['id' => 12, 'merchant_id' => 1, 'name' => 'Signature', 'code' => 'SIG', 'slug' => 'signature', 'is_active' => true],
            ['id' => 13, 'merchant_id' => 1, 'name' => 'Dingin', 'code' => 'DGN', 'slug' => 'dingin', 'is_active' => true],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Pusat', 'code' => 'HQ', 'is_main' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang Timur', 'code' => 'TMR', 'is_main' => false, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Cabang Barat', 'code' => 'BRT', 'is_main' => false, 'is_active' => true],
        ]);

        DB::table('suppliers')->insert([
            ['id' => 1, 'merchant_id' => 1, 'code' => 'SUP-A', 'name' => 'Supplier A', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'code' => 'SUP-B', 'name' => 'Supplier B', 'is_active' => true],
        ]);

        DB::table('modifier_groups')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Level Gula', 'selection_type' => 'single', 'is_required' => false, 'min_select' => 0, 'max_select' => 1, 'sort_order' => 0, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Topping B', 'selection_type' => 'multiple', 'is_required' => false, 'min_select' => 0, 'max_select' => null, 'sort_order' => 0, 'is_active' => true],
        ]);
    }

    private function createSchema(): void
    {
        foreach ([
            'modifier_option_recipes',
            'product_recipe_items',
            'product_modifier_groups',
            'modifier_options',
            'modifier_groups',
            'branch_active_products',
            'branch_product_overrides',
            'branch_assortment_groups',
            'assortment_group_products',
            'assortment_groups',
            'branches',
            'product_prices',
            'product_variant_images',
            'product_variant_units',
            'product_variants',
            'product_unit_conversions',
            'product_images',
            'product_supplier',
            'product_categories',
            'products',
            'suppliers',
            'categories',
            'brands',
            'units',
            'model_has_permissions',
            'model_has_roles',
            'role_has_permissions',
            'permissions',
            'roles',
            'users',
            'merchants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('merchants', function (Blueprint $table): void {
            $table->id();
            $table->string('ulid')->nullable()->unique();
            $table->string('name');
            $table->string('slug')->nullable()->unique();
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('username')->nullable();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_owner')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('merchant_id')->default(1);
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('merchant_id')->default(1);
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('units', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('brands', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('slug')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->string('type')->default('product');
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->boolean('track_stock')->default(true);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('can_be_purchased')->default(true);
            $table->boolean('is_taxable')->default(false);
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->decimal('min_stock', 15, 4)->nullable();
            $table->decimal('weight', 10, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['merchant_id', 'slug'], 'products_merchant_id_slug_unique');
        });

        Schema::create('product_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('product_supplier', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->timestamps();
        });

        Schema::create('product_images', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('product_unit_conversions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(false);
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('sku');
            $table->string('name')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('CREATE UNIQUE INDEX product_variants_active_sku_unique ON product_variants (merchant_id, sku) WHERE deleted_at IS NULL');

        Schema::create('product_variant_images', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('product_variant_units', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(false);
            $table->string('barcode')->nullable();
            $table->decimal('cost', 15, 2)->default(0);
            $table->decimal('default_price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('CREATE UNIQUE INDEX product_variant_units_active_barcode_unique ON product_variant_units (merchant_id, barcode) WHERE barcode IS NOT NULL AND deleted_at IS NULL');

        Schema::create('product_prices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->decimal('min_qty', 15, 4)->default(1);
            $table->decimal('price', 15, 2)->default(0);
            $table->string('pricing_mode')->default('fixed');
            $table->string('reason')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('assortment_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('assortment_group_products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('assortment_group_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->timestamps();
        });

        Schema::create('branch_assortment_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('assortment_group_id');
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->timestamps();
        });

        Schema::create('branch_product_overrides', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('override_type');
            $table->string('reason')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'product_variant_id'], 'branch_product_override_unique');
        });

        Schema::create('branch_active_products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('source');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('modifier_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('selection_type')->default('single');
            $table->boolean('is_required')->default(false);
            $table->unsignedSmallInteger('min_select')->default(0);
            $table->unsignedSmallInteger('max_select')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('modifier_options', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('modifier_group_id');
            $table->string('name');
            $table->decimal('price_adjustment', 15, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_modifier_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('modifier_group_id');
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('product_recipe_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_recipe_id');
            $table->unsignedBigInteger('ingredient_variant_unit_id');
            $table->decimal('quantity', 15, 4)->default(1);
            $table->timestamps();
        });

        Schema::create('modifier_option_recipes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('modifier_option_id');
            $table->unsignedBigInteger('ingredient_variant_unit_id');
            $table->decimal('quantity', 15, 4)->default(1);
            $table->timestamps();
        });
    }
}
