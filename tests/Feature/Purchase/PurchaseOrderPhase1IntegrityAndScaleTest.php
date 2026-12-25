<?php

declare(strict_types=1);

namespace Tests\Feature\Purchase;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Services\GoodsReceiptService;
use Modules\Purchase\Services\PurchaseDocumentNumberService;
use Modules\Purchase\Services\PurchaseInvoiceService;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\User\Models\User;
use Tests\TestCase;

class PurchaseOrderPhase1IntegrityAndScaleTest extends TestCase
{
    private Merchant $merchantA;

    private User $userA1;

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_po_perf_001_sequence_table_generates_independent_numbers_and_seeds_from_existing_docs(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $numbers = app(PurchaseDocumentNumberService::class);
        $today = now()->format('Ymd');

        // Pre-seed an existing PO-YYYYMMDD-000007 before sequence row exists -> next generated must be 000008
        DB::table('purchase_orders')->insert([
            'merchant_id' => 1,
            'branch_id' => 1,
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'document_number' => "PO-{$today}-000007",
            'order_date' => now()->toDateString(),
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$po1, $po2, $gr1, $pi1] = DB::transaction(function () use ($numbers) {
            return [
                $numbers->generate('purchase_order'),
                $numbers->generate('purchase_order'),
                $numbers->generate('goods_receipt'),
                $numbers->generate('purchase_invoice'),
            ];
        });

        $this->assertSame("PO-{$today}-000008", $po1);
        $this->assertSame("PO-{$today}-000009", $po2);
        $this->assertSame("GR-{$today}-000001", $gr1);
        $this->assertSame("PI-{$today}-000001", $pi1);

        $this->assertSame(
            9,
            (int) DB::table('purchase_document_sequences')
                ->where('merchant_id', 1)
                ->where('document_type', 'purchase_order')
                ->where('period_key', $today)
                ->value('last_sequence')
        );
        $this->assertSame(
            1,
            (int) DB::table('purchase_document_sequences')
                ->where('merchant_id', 1)
                ->where('document_type', 'goods_receipt')
                ->where('period_key', $today)
                ->value('last_sequence')
        );
    }

    public function test_po_be_004_gr_rejects_mismatched_warehouse_and_strict_po_price_variance(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);

        // Create second active warehouse in Merchant A
        DB::table('branches')->insert(['id' => 2, 'merchant_id' => 1, 'name' => 'Cabang 2', 'code' => 'CB2', 'is_active' => true]);
        DB::table('warehouses')->insert(['id' => 2, 'merchant_id' => 1, 'name' => 'Gudang 2', 'code' => 'GD2', 'is_active' => true]);
        DB::table('branch_warehouses')->insert(['merchant_id' => 1, 'branch_id' => 2, 'warehouse_id' => 2, 'is_primary' => true, 'is_active' => true]);

        $po = $poService->approve($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $poItemId = (int) $po->items()->firstOrFail()->id;

        // 1. Mismatched warehouse -> MUST FAIL
        try {
            $grService->create(
                ['branch_id' => 2, 'purchase_order_id' => $po->id, 'supplier_id' => 1, 'warehouse_id' => 2, 'receipt_date' => '2026-12-02'],
                [['purchase_order_item_id' => $poItemId, 'product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000', 'tax_rate' => '0']]
            );
            $this->fail('GR with warehouse different from PO must be rejected.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Gudang penerimaan', $e->getMessage());
        }

        // 2. Enable strict variance blocking (5% tolerance) -> +10% GR price MUST BE BLOCKED
        $this->setPurchaseMeta([
            'price_variance_tolerance_percent' => '5',
            'block_invoice_on_variance_exceeded' => true,
        ]);

        try {
            $grService->create(
                ['branch_id' => 1, 'purchase_order_id' => $po->id, 'supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-02'],
                [['purchase_order_item_id' => $poItemId, 'product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1100', 'tax_rate' => '0']]
            );
            $this->fail('GR price exceeding tolerance when strict blocking is enabled must be rejected.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('toleransi varians harga', $e->getMessage());
        }

        // 3. Within tolerance (+3% = 1030) -> succeeds
        $grOk = $grService->create(
            ['branch_id' => 1, 'purchase_order_id' => $po->id, 'supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-02'],
            [['purchase_order_item_id' => $poItemId, 'product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1030', 'tax_rate' => '0']]
        );
        $this->assertSame(DocumentStatus::Draft, $grOk->status);
    }

    public function test_po_be_004_true_three_way_matching_flags_po_vs_gr_variance_even_without_invoice_overrides(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);

        // Allow GR posting with price variance (strict GR block = false initially)
        $this->setPurchaseMeta([
            'price_variance_tolerance_percent' => '5',
            'block_invoice_on_variance_exceeded' => false,
        ]);

        $po = $poService->approve($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $poItemId = (int) $po->items()->firstOrFail()->id;

        // GR received at 1200/pcs (+20% vs PO price 1000) -> +2000 total variance
        $gr = $grService->post($grService->create(
            ['branch_id' => 1, 'purchase_order_id' => $po->id, 'supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-12-02'],
            [['purchase_order_item_id' => $poItemId, 'product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1200', 'tax_rate' => '0']]
        ));

        // Create invoice with NO item_price_overrides -> 3-Way Matching STILL compares vs PO and catches +2000 variance!
        $invoice = $invService->create(
            [
                'branch_id' => 1,
                'supplier_id' => 1,
                'supplier_invoice_number' => 'SUP-3WM-PO-DRIFT',
                'invoice_date' => '2026-12-03',
            ],
            [$gr->id]
        );

        $this->assertSame('variance_exceeded', $invoice->matching_status);
        $this->assertSame('2000.0000', (string) $invoice->price_variance_total);
        $this->assertSame('12000.0000', (string) $invoice->grand_total);

        // Enable blocking before post -> Invoice post MUST BE BLOCKED
        $this->setPurchaseMeta([
            'price_variance_tolerance_percent' => '5',
            'block_invoice_on_variance_exceeded' => true,
        ]);

        try {
            $invService->post($invoice);
            $this->fail('Invoice with PO-vs-GR variance exceeding tolerance must be blocked on post.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('3-Way Matching', $e->getMessage());
        }
    }

    public function test_po_perf_002_receivable_search_finds_oldest_po_beyond_100_and_gr_options_skips_heavy_list(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);

        $oldestNumber = null;
        for ($i = 1; $i <= 115; $i++) {
            $po = $poService->approve($poService->create(
                ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-12-01'],
                [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '2', 'unit_price' => '1000', 'tax_rate' => '0']]
            ));
            if ($i === 1) {
                $oldestNumber = $po->document_number;
            }
        }

        // Without search, default cap is <= 50
        $defaultBatch = $poService->getReceivable();
        $this->assertCount(50, $defaultBatch);
        $this->assertFalse($defaultBatch->contains('document_number', $oldestNumber));

        // Searching specifically for PO #1 finds it immediately despite > 100 open POs!
        $found = $poService->getReceivable(search: $oldestNumber);
        $this->assertCount(1, $found);
        $this->assertSame($oldestNumber, $found->first()->document_number);

        // GoodsReceipt options no longer eagerly loads 100 PO rows, returning fast boolean instead
        $options = $grService->getOptions();
        $this->assertTrue($options['has_receivable_orders']);
        $this->assertSame([], $options['orders']);
    }

    private function setPurchaseMeta(array $purchaseMeta): void
    {
        $meta = $this->merchantA->metadata ?? [];
        $meta['purchase'] = array_merge($meta['purchase'] ?? [], $purchaseMeta);
        $this->merchantA->update(['metadata' => $meta]);
        $this->merchantA = $this->merchantA->fresh();
        MerchantContext::set($this->merchantA);
    }

    private function seedFixtures(): void
    {
        DB::table('merchants')->insert([
            'id' => 1,
            'name' => 'Merchant A',
            'status' => 'active',
            'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('users')->insert([
            'id' => 1,
            'merchant_id' => 1,
            'name' => 'User A1',
            'email' => 'a1@test.local',
            'password' => 'secret',
            'is_all_branches' => true,
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->userA1 = User::query()->findOrFail(1);
        MerchantContext::set($this->merchantA);

        DB::table('branches')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang 1', 'code' => 'CB1', 'is_active' => true]);
        DB::table('warehouses')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Gudang 1', 'code' => 'GD1', 'is_active' => true]);
        DB::table('branch_warehouses')->insert(['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_primary' => true, 'is_active' => true]);
        DB::table('suppliers')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Supplier A', 'code' => 'SUP-A', 'payment_term_days' => 14, 'is_active' => true]);
        DB::table('products')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Produk 1', 'type' => 'product', 'track_stock' => true, 'tax_rate' => 0, 'is_active' => true]);
        DB::table('product_variants')->insert(['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Varian 1', 'sku' => 'SKU-1', 'is_active' => true]);
        DB::table('units')->insert(['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true]);
        DB::table('product_variant_units')->insert([
            'merchant_id' => 1,
            'product_variant_id' => 1,
            'unit_id' => 1,
            'is_base' => true,
            'cost' => 1000,
            'is_active' => true,
        ]);
        DB::table('product_unit_conversions')->insert([
            'merchant_id' => 1,
            'product_id' => 1,
            'unit_id' => 1,
            'conversion_value' => 1,
            'is_base' => true,
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('active');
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
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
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
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->integer('payment_term_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('track_stock')->default(true);
            $table->boolean('track_expiry')->default(false);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('can_be_purchased')->default(true);
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_supplier', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('supplier_sku', 100)->nullable();
            $table->decimal('contract_price', 18, 4)->nullable();
            $table->decimal('last_purchase_price', 18, 4)->nullable();
            $table->timestamp('last_purchased_at')->nullable();
            $table->decimal('min_order_qty', 15, 4)->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->boolean('is_preferred')->default(false);
            $table->timestamps();
        });
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->boolean('is_base')->default(true);
            $table->decimal('cost', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(false);
        });
        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('avg_cost', 15, 4)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'warehouse_id', 'product_variant_id']);
        });
        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type', 50);
            $table->decimal('quantity', 15, 4);
            $table->decimal('quantity_before', 15, 4);
            $table->decimal('quantity_after', 15, 4);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->decimal('avg_cost_after', 15, 4)->default(0);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 50)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('purchase_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_type', 32);
            $table->string('period_key', 16);
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->timestamps();
            $table->unique(['merchant_id', 'document_type', 'period_key'], 'purchase_doc_sequences_unique');
        });
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('document_number', 50);
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->string('status', 30)->default('draft');
            $table->boolean('is_tax_inclusive')->default(false);
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->string('reject_reason', 255)->nullable();
            $table->text('revision_notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 18, 4);
            $table->decimal('conversion_rate', 18, 6)->default(1);
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('received_base_quantity', 18, 4)->default(0);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('allocated_discount_amount', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->unsignedBigInteger('purchase_invoice_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('document_number', 50);
            $table->date('receipt_date');
            $table->string('delivery_note_number', 100)->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_tax_inclusive')->default(false);
            $table->boolean('tax_in_cost')->default(false);
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('landed_cost_amount', 18, 4)->default(0);
            $table->string('landed_cost_allocation_method', 20)->default('value');
            $table->string('landed_cost_notes', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('goods_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedBigInteger('purchase_order_item_id')->nullable();
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 18, 4);
            $table->decimal('conversion_rate', 18, 6)->default(1);
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('allocated_discount_amount', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->decimal('cost_amount', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->decimal('allocated_landed_cost', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('goods_receipt_item_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_item_id');
            $table->string('batch_number', 80);
            $table->date('expiry_date')->nullable();
            $table->decimal('unit_quantity', 15, 4);
            $table->decimal('base_quantity', 15, 4);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });
        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('invoice_type', 20)->default('goods');
            $table->unsignedBigInteger('supplier_id');
            $table->string('document_number', 50);
            $table->string('supplier_invoice_number', 100)->nullable();
            $table->string('tax_invoice_number', 50)->nullable();
            $table->date('tax_invoice_date')->nullable();
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('payment_status', 20)->default('unpaid');
            $table->string('matching_status', 30)->default('matched');
            $table->decimal('price_variance_total', 18, 4)->default(0);
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('rounding_amount', 18, 4)->default(0);
            $table->string('withholding_tax_type', 20)->nullable();
            $table->decimal('withholding_tax_rate', 5, 2)->default(0);
            $table->decimal('withholding_tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('paid_amount', 18, 4)->default(0);
            $table->decimal('balance_amount', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_invoice_id');
            $table->unsignedBigInteger('goods_receipt_id')->nullable();
            $table->unsignedBigInteger('goods_receipt_item_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->string('description', 255)->nullable();
            $table->string('expense_category', 60)->nullable();
            $table->decimal('unit_quantity', 18, 4)->default(1);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->decimal('receipt_unit_price', 18, 4)->default(0);
            $table->decimal('price_variance_amount', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('allocated_discount_amount', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->timestamps();
        });
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedBigInteger('purchase_invoice_id')->nullable();
            $table->string('settlement_method', 30)->nullable();
            $table->string('status', 20)->default('draft');
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_approval_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('document_type', 32);
            $table->unsignedSmallInteger('level')->default(1);
            $table->string('name', 100);
            $table->decimal('min_amount', 15, 2)->nullable();
            $table->decimal('max_amount', 15, 2)->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('approvable_type', 32);
            $table->unsignedBigInteger('approvable_id');
            $table->unsignedBigInteger('approval_rule_id')->nullable();
            $table->unsignedSmallInteger('cycle')->default(1);
            $table->unsignedSmallInteger('level')->default(1);
            $table->string('label', 100);
            $table->unsignedBigInteger('role_id')->nullable();
            $table->string('role_name', 100)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('status', 24)->default('waiting');
            $table->unsignedBigInteger('acted_by')->nullable();
            $table->timestamp('acted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }
}
