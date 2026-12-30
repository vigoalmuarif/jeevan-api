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
use Tests\TestCase;

class ProductTypeChangeTest extends TestCase
{
    private Merchant $merchantA;

    private ProductService $productService;

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();
        Cache::flush();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();

        DB::table('merchants')->insert([
            'id' => 1,
            'name' => 'Merchant A',
            'metadata' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('users')->insert([
            'id' => 1,
            'merchant_id' => 1,
            'name' => 'Owner A',
            'email' => 'owner@a.test',
            'password' => 'secret',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('units')->insert([
            'id' => 1,
            'merchant_id' => 1,
            'name' => 'Pcs',
            'code' => 'pcs',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('suppliers')->insert([
            'id' => 1,
            'merchant_id' => 1,
            'code' => 'SUP-01',
            'name' => 'Supplier Utama',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        MerchantContext::set($this->merchantA);
        $this->actingAs(User::query()->findOrFail(1), 'merchant');

        $this->productService = app(ProductService::class);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        Cache::flush();
        parent::tearDown();
    }

    public function test_unused_product_can_change_type_including_to_service(): void
    {
        $created = $this->productService->create([
            'type' => 'product',
            'name' => 'Teh Celup',
            'sku' => 'TEH-001',
            'base_unit_id' => 1,
            'supplier_ids' => [1],
            'track_stock' => true,
            'can_be_sold' => true,
            'can_be_purchased' => true,
            'default_price' => 10000,
        ]);

        $resource = (new ProductResource($created))->toArray(request());
        $this->assertTrue($resource['can_change_type']);
        $this->assertNull($resource['type_lock_reason']);

        // product -> raw_material
        $asRaw = $this->productService->update($created->id, [
            'type' => 'raw_material',
            'can_be_sold' => false,
        ]);
        $this->assertSame('raw_material', $asRaw->type);
        $this->assertTrue((bool) $asRaw->can_change_type);

        // raw_material -> service (otomatis track_stock = false & suppliers dilepas)
        $asService = $this->productService->update($created->id, [
            'type' => 'service',
            'can_be_sold' => true,
            'can_be_purchased' => false,
        ]);
        $this->assertSame('service', $asService->type);
        $this->assertFalse((bool) $asService->track_stock);
        $this->assertCount(0, $asService->suppliers);
    }

    public function test_product_with_stock_mutation_cannot_change_type(): void
    {
        $created = $this->productService->create([
            'type' => 'raw_material',
            'name' => 'Gula Pasir',
            'sku' => 'GULA-01',
            'base_unit_id' => 1,
        ]);
        $variantId = (int) $created->variants->first()->id;

        DB::table('stock_mutations')->insert([
            'merchant_id' => 1,
            'product_variant_id' => $variantId,
        ]);

        $found = $this->productService->find($created->id);
        $this->assertFalse((bool) $found->can_change_type);
        $this->assertStringContainsString('mutasi stok', (string) $found->type_lock_reason);

        $this->expectException(ValidationException::class);
        $this->productService->update($created->id, ['type' => 'product']);
    }

    public function test_product_with_recipe_or_sales_or_purchase_cannot_change_type(): void
    {
        // 1. Produk punya resep
        $menu = $this->productService->create([
            'type' => 'product',
            'name' => 'Minuman Teh',
            'sku' => 'M-TEH-01',
            'base_unit_id' => 1,
        ]);
        DB::table('product_recipes')->insert([
            'merchant_id' => 1,
            'product_variant_id' => (int) $menu->variants->first()->id,
            'is_active' => true,
        ]);
        $this->assertNotNull($this->productService->resolveTypeChangeLockReason($menu->id, 1));

        // 2. Produk dipakai sebagai bahan baku di resep
        $bahan = $this->productService->create([
            'type' => 'raw_material',
            'name' => 'Teh Tubruk',
            'sku' => 'RM-TEH-01',
            'base_unit_id' => 1,
        ]);
        $bahanUnitId = (int) $bahan->variants->first()->units->first()->id;
        DB::table('product_recipe_items')->insert([
            'merchant_id' => 1,
            'product_recipe_id' => 1,
            'ingredient_variant_unit_id' => $bahanUnitId,
        ]);
        $this->assertNotNull($this->productService->resolveTypeChangeLockReason($bahan->id, 1));

        // 3. Produk tercatat di PO
        $poItem = $this->productService->create([
            'type' => 'product',
            'name' => 'Air Mineral',
            'sku' => 'AIR-01',
            'base_unit_id' => 1,
        ]);
        DB::table('purchase_order_items')->insert([
            'merchant_id' => 1,
            'product_variant_id' => (int) $poItem->variants->first()->id,
        ]);
        $this->assertNotNull($this->productService->resolveTypeChangeLockReason($poItem->id, 1));

        // 4. Produk tercatat di transaksi POS
        $posItem = $this->productService->create([
            'type' => 'product',
            'name' => 'Kopi Hitam',
            'sku' => 'KOPI-01',
            'base_unit_id' => 1,
        ]);
        DB::table('sales_transaction_items')->insert([
            'merchant_id' => 1,
            'product_variant_id' => (int) $posItem->variants->first()->id,
        ]);
        $this->assertNotNull($this->productService->resolveTypeChangeLockReason($posItem->id, 1));
    }

    public function test_unit_conversion_can_be_edited_before_transactions_and_locks_after(): void
    {
        DB::table('units')->insert([
            'id' => 2,
            'merchant_id' => 1,
            'name' => 'Kilogram',
            'code' => 'kg',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $raw = $this->productService->create([
            'type' => 'raw_material',
            'name' => 'Teh Tubruk',
            'sku' => 'RM-TEH-99',
            'base_unit_id' => 1,
            'cost' => 150,
        ]);
        $variantId = (int) $raw->variants->first()->id;

        $unitService = app(ProductVariantUnitService::class);
        $kgUnit = $unitService->create($variantId, [
            'unit_id' => 2,
            'conversion_value' => 1000,
            'cost' => 150000,
            'default_price' => 0,
        ]);

        $beforeTx = $this->productService->find($raw->id);
        $this->assertTrue((bool) $beforeTx->can_edit_unit_conversion);

        // Sebelum ada transaksi -> rasio konversi boleh diubah (1000 -> 500)
        $updated = $unitService->update($kgUnit->id, [
            'conversion_value' => 500,
            'cost' => 80000,
            'default_price' => 0,
        ]);
        $this->assertSame(500.0, (float) $updated->conversion_value);
        $this->assertSame(80000.0, (float) $updated->cost);

        // Setelah ada transaksi PO -> ubah harga beli masih boleh, ubah rasio ditolak
        DB::table('purchase_order_items')->insert([
            'merchant_id' => 1,
            'product_variant_id' => $variantId,
        ]);

        $afterTx = $this->productService->find($raw->id);
        $this->assertFalse((bool) $afterTx->can_edit_unit_conversion);
        $this->assertNotNull($afterTx->unit_conversion_lock_reason);

        $costOnly = $unitService->update($kgUnit->id, [
            'conversion_value' => 500,
            'cost' => 85000,
            'default_price' => 0,
        ]);
        $this->assertSame(85000.0, (float) $costOnly->cost);

        $this->expectException(ValidationException::class);
        $unitService->update($kgUnit->id, [
            'conversion_value' => 1000,
            'cost' => 85000,
            'default_price' => 0,
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('units', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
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
            $table->unsignedBigInteger('tax_id')->nullable();
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->decimal('min_stock', 15, 4)->nullable();
            $table->decimal('weight', 12, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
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
            $table->boolean('is_base')->default(true);
            $table->timestamps();
        });
        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('sku')->nullable();
            $table->string('name')->nullable();
            $table->boolean('is_default')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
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
            $table->boolean('is_base')->default(true);
            $table->string('barcode')->nullable();
            $table->decimal('cost', 15, 2)->default(0);
            $table->decimal('default_price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_prices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->decimal('min_qty', 15, 4)->default(1);
            $table->decimal('max_qty', 15, 4)->nullable();
            $table->string('pricing_mode')->default('fixed');
            $table->decimal('price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branch_active_products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('source')->default('assortment');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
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
            $table->timestamps();
        });
        Schema::create('branch_product_overrides', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('override_type')->default('include');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('stock_mutations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
        });
        Schema::create('warehouse_stocks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
        });
        Schema::create('product_recipes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('product_recipe_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_recipe_id');
            $table->unsignedBigInteger('ingredient_variant_unit_id');
        });
        Schema::create('sales_transaction_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
        });
        Schema::create('purchase_order_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
        });
    }
}
