<?php

namespace Tests\Feature\Core;

use App\Enums\DeliveryOrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\StockMovementType;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\DeliveryOrder;
use App\Models\IdempotencyKey;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoicePayment;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use App\Services\Procurement\GoodsReceiptService;
use App\Services\Procurement\PurchaseOrderService;
use App\Services\Procurement\SupplierInvoiceService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class IdempotencyMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     whJkt: Warehouse,
     *     supplier: Supplier,
     *     customer: Customer,
     *     product: Product,
     *     purchasing: User,
     *     manager: User,
     *     warehouse: User,
     *     sales: User,
     *     finance: User
     * }
     */
    private function seedContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);

        $supplier = Supplier::factory()->create([
            'code' => 'SUP-IDEMP-01',
            'name' => 'PT Baja Idempotent',
            'payment_terms_days' => 30,
            'is_active' => true,
        ]);

        $customer = Customer::factory()->withCredit(50000000.00, 30)->create([
            'code' => 'CUST-IDEMP-01',
            'name' => 'PT Maju Idempotent',
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $product = Product::factory()->create([
            'sku' => 'SKU-IDEMP-01',
            'name' => 'Heavy Steel Plate',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '600000.00',
            'selling_price' => '1000000.00',
            'is_active' => true,
        ]);

        $purchasing = $this->makeUser('Rina Purchasing', SystemRole::Purchasing);
        $manager = $this->makeUser('Maya Manager', SystemRole::OperationalManager);
        $warehouse = $this->makeUser('Budi Warehouse', SystemRole::Warehouse);
        $sales = $this->makeUser('Dina Sales', SystemRole::Sales);
        $finance = $this->makeUser('Farid Finance', SystemRole::Finance);

        return compact(
            'whJkt',
            'supplier',
            'customer',
            'product',
            'purchasing',
            'manager',
            'warehouse',
            'sales',
            'finance',
        );
    }

    private function makeUser(string $name, SystemRole $role): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $user->assignRole($role->value);

        return $user;
    }

    private function seedOpeningStock(Warehouse $warehouse, Product $product, int $qty, string $unitCost, User $actor): void
    {
        app(StockLedgerService::class)->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: $qty,
            unitCost: $unitCost,
            referenceType: 'opening_stock',
            referenceId: $product->id,
            referenceNumber: "OS-{$warehouse->code}-{$product->sku}",
            actorId: $actor->id,
            notes: 'Idempotency test opening stock',
        ));
    }

    /**
     * @param  array{
     *     whJkt: Warehouse,
     *     customer: Customer,
     *     product: Product,
     *     sales: User,
     *     warehouse: User,
     *     finance: User
     * }  $ctx
     */
    private function createSalesInvoice(array $ctx, int $qty = 10, string $unitPrice = '1000000.00'): SalesInvoice
    {
        $invoiceDate = now()->toDateString();

        $this->actingAs($ctx['sales'])->post('/sales/sales-orders', [
            'customer_id' => $ctx['customer']->id,
            'warehouse_id' => $ctx['whJkt']->id,
            'order_date' => $invoiceDate,
            'tax_rate' => '0.00',
            'items' => [
                ['product_id' => $ctx['product']->id, 'ordered_qty' => $qty, 'unit_price' => $unitPrice],
            ],
        ])->assertRedirect();

        $so = SalesOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$so->id}/confirm")
            ->assertRedirect("/sales/sales-orders/{$so->id}");
        $this->assertSame(SalesOrderStatus::Confirmed, $so->fresh()->status);

        $soItem = $so->items()->firstOrFail();

        $this->actingAs($ctx['warehouse'])->post('/sales/delivery-orders', [
            'sales_order_id' => $so->id,
            'delivery_date' => $invoiceDate,
            'recipient_name' => 'Customer Dock',
            'items' => [
                ['sales_order_item_id' => $soItem->id, 'quantity' => $qty],
            ],
        ])->assertRedirect();

        $do = DeliveryOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['warehouse'])
            ->post("/sales/delivery-orders/{$do->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$do->id}");
        $this->assertSame(DeliveryOrderStatus::Posted, $do->fresh()->status);

        $this->actingAs($ctx['finance'])->post('/sales/sales-invoices', [
            'sales_order_id' => $so->id,
            'delivery_order_ids' => [$do->id],
            'invoice_date' => $invoiceDate,
        ])->assertRedirect();

        $invoice = SalesInvoice::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-invoices/{$invoice->id}/post")
            ->assertRedirect("/sales/sales-invoices/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame(SalesInvoiceStatus::Unpaid, $invoice->status);

        return $invoice;
    }

    /**
     * @param  array{
     *     whJkt: Warehouse,
     *     supplier: Supplier,
     *     product: Product,
     *     purchasing: User,
     *     manager: User,
     *     warehouse: User,
     *     finance: User
     * }  $ctx
     */
    private function createSupplierInvoice(array $ctx, int $qty = 10, string $unitPrice = '600000.00'): SupplierInvoice
    {
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);
        $invoiceService = app(SupplierInvoiceService::class);
        $today = now()->toDateString();

        $po = $poService->createDraft($ctx['purchasing'], [
            'supplier_id' => $ctx['supplier']->id,
            'warehouse_id' => $ctx['whJkt']->id,
            'order_date' => $today,
            'tax_rate' => '0.00',
            'items' => [
                [
                    'product_id' => $ctx['product']->id,
                    'ordered_qty' => $qty,
                    'unit_price' => $unitPrice,
                ],
            ],
        ]);
        $poService->submit($ctx['purchasing'], $po);
        $poService->approve($ctx['manager'], $po);
        $po->refresh()->load('items');

        $gr = $grService->createDraft($ctx['warehouse'], [
            'purchase_order_id' => $po->id,
            'received_date' => $today,
            'items' => [
                [
                    'purchase_order_item_id' => $po->items->firstOrFail()->id,
                    'quantity' => $qty,
                ],
            ],
        ]);
        $grService->post($ctx['warehouse'], $gr);

        $invoice = $invoiceService->createDraft($ctx['finance'], [
            'purchase_order_id' => $po->id,
            'goods_receipt_ids' => [$gr->id],
            'supplier_invoice_number' => 'INV-SUP-IDEMP-'.Str::random(5),
            'invoice_date' => $today,
        ]);
        $invoiceService->post($ctx['finance'], $invoice);

        return $invoice->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonicalRequestHash(string $path, array $payload): string
    {
        $canonicalize = function (mixed $value) use (&$canonicalize): mixed {
            if (! is_array($value)) {
                return $value;
            }

            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map($canonicalize, $value);
        };

        return hash(
            'sha256',
            json_encode(
                [
                    'path' => ltrim($path, '/'),
                    'payload' => $canonicalize($payload),
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ),
        );
    }

    public function test_duplicate_partial_customer_payment_with_same_uuid_replays_redirect_and_flash_without_double_recording(): void
    {
        $ctx = $this->seedContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['product'], 50, '600000.00', $ctx['manager']);
        $invoice = $this->createSalesInvoice($ctx);

        $key = (string) Str::uuid();
        $payload = [
            'payment_date' => now()->toDateString(),
            'amount' => '3000000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
            'reference_number' => 'TRF-IDEMP-001',
            'notes' => 'First partial installment',
        ];
        $url = route('sales.sales-invoices.payments.store', $invoice);
        $expectedRedirect = route('sales.sales-invoices.show', $invoice);

        $firstResponse = $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $key)
            ->post($url, $payload);

        $firstResponse->assertStatus(302)->assertRedirect($expectedRedirect);
        $firstFlash = session('success');
        $this->assertIsString($firstFlash);
        $this->assertStringContainsString('recorded.', $firstFlash);

        $invoice->refresh();
        $this->assertSame('3000000.00', (string) $invoice->paid_amount);
        $this->assertSame(1, CustomerPayment::query()->count());

        $secondResponse = $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $key)
            ->post($url, $payload);

        $secondResponse->assertStatus(302)
            ->assertRedirect($expectedRedirect)
            ->assertSessionHas('success', $firstFlash);

        $invoice->refresh();
        $this->assertSame('3000000.00', (string) $invoice->paid_amount);
        $this->assertSame(1, CustomerPayment::query()->count());
        $this->assertDatabaseHas('idempotency_keys', [
            'user_id' => $ctx['finance']->id,
            'route_name' => 'sales.sales-invoices.payments.store',
            'key' => $key,
            'status' => IdempotencyKey::STATUS_COMPLETED,
            'response_status' => 302,
            'redirect_url' => $expectedRedirect,
            'flash_success' => $firstFlash,
        ]);
    }

    public function test_second_identical_partial_payment_with_rotated_uuid_succeeds(): void
    {
        $ctx = $this->seedContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['product'], 50, '600000.00', $ctx['manager']);
        $invoice = $this->createSalesInvoice($ctx);

        $payload = [
            'payment_date' => now()->toDateString(),
            'amount' => '3000000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
            'reference_number' => 'TRF-IDEMP-002',
        ];
        $url = route('sales.sales-invoices.payments.store', $invoice);
        $expectedRedirect = route('sales.sales-invoices.show', $invoice);

        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->post($url, $payload)
            ->assertRedirect($expectedRedirect);

        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->post($url, $payload)
            ->assertRedirect($expectedRedirect);

        $invoice->refresh();
        $this->assertSame('6000000.00', (string) $invoice->paid_amount);
        $this->assertSame(2, CustomerPayment::query()->count());
    }

    public function test_supplier_payment_and_purchase_order_store_replay_safely_on_same_uuid(): void
    {
        $ctx = $this->seedContext();
        $supplierInvoice = $this->createSupplierInvoice($ctx);

        $paymentKey = (string) Str::uuid();
        $paymentPayload = [
            'payment_date' => now()->toDateString(),
            'amount' => '2000000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
            'reference_number' => 'AP-IDEMP-001',
        ];
        $paymentUrl = route('procurement.supplier-invoices.payments.store', $supplierInvoice);
        $paymentRedirect = route('procurement.supplier-invoices.show', $supplierInvoice);

        $firstPayment = $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $paymentKey)
            ->post($paymentUrl, $paymentPayload);
        $firstPayment->assertRedirect($paymentRedirect);
        $paymentFlash = session('success');
        $this->assertIsString($paymentFlash);

        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $paymentKey)
            ->post($paymentUrl, $paymentPayload)
            ->assertRedirect($paymentRedirect)
            ->assertSessionHas('success', $paymentFlash);

        $this->assertSame('2000000.00', (string) $supplierInvoice->fresh()->paid_amount);
        $this->assertSame(1, SupplierInvoicePayment::query()->count());

        $poKey = (string) Str::uuid();
        $poUrl = route('procurement.purchase-orders.store');
        $poPayloadA = [
            'supplier_id' => $ctx['supplier']->id,
            'warehouse_id' => $ctx['whJkt']->id,
            'order_date' => now()->toDateString(),
            'tax_rate' => '11.00',
            'items' => [
                ['product_id' => $ctx['product']->id, 'ordered_qty' => 2, 'unit_price' => '600000.00'],
            ],
        ];
        $poPayloadB = [
            'items' => [
                ['unit_price' => '600000.00', 'ordered_qty' => 2, 'product_id' => $ctx['product']->id],
            ],
            'tax_rate' => '11.00',
            'order_date' => now()->toDateString(),
            'warehouse_id' => $ctx['whJkt']->id,
            'supplier_id' => $ctx['supplier']->id,
        ];

        $initialPoCount = PurchaseOrder::query()->count();

        $firstPo = $this->actingAs($ctx['purchasing'])
            ->withHeader('Idempotency-Key', $poKey)
            ->post($poUrl, $poPayloadA);
        $firstPo->assertRedirect();
        $poRedirect = $firstPo->headers->get('Location');
        $poFlash = session('success');

        $this->actingAs($ctx['purchasing'])
            ->withHeader('Idempotency-Key', $poKey)
            ->post($poUrl, $poPayloadB)
            ->assertRedirect($poRedirect)
            ->assertSessionHas('success', $poFlash);

        $this->assertSame($initialPoCount + 1, PurchaseOrder::query()->count());
    }

    public function test_reused_uuid_with_different_payload_or_path_returns_conflict(): void
    {
        $ctx = $this->seedContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['product'], 50, '600000.00', $ctx['manager']);
        $invoice1 = $this->createSalesInvoice($ctx);
        $invoice2 = $this->createSalesInvoice($ctx);

        $key = (string) Str::uuid();
        $basePayload = [
            'payment_date' => now()->toDateString(),
            'amount' => '3000000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ];

        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $key)
            ->post(route('sales.sales-invoices.payments.store', $invoice1), $basePayload)
            ->assertRedirect(route('sales.sales-invoices.show', $invoice1));

        // Different payload -> JSON 409
        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $key)
            ->postJson(route('sales.sales-invoices.payments.store', $invoice1), [
                ...$basePayload,
                'amount' => '2000000.00',
            ])
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'Idempotency key conflict: please refresh and try again.']);

        // Different payload -> Inertia/web redirect back with flash error
        $this->actingAs($ctx['finance'])
            ->from(route('sales.sales-invoices.show', $invoice1))
            ->withHeaders([
                'Idempotency-Key' => $key,
                'X-Inertia' => 'true',
                'Accept' => 'application/json',
            ])
            ->post(route('sales.sales-invoices.payments.store', $invoice1), [
                ...$basePayload,
                'amount' => '2000000.00',
            ])
            ->assertRedirect(route('sales.sales-invoices.show', $invoice1))
            ->assertSessionHas('error', 'Idempotency key conflict: please refresh and try again.');

        // Same payload on a DIFFERENT invoice URL (same route name) -> JSON 409
        $this->flushHeaders()
            ->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $key)
            ->postJson(route('sales.sales-invoices.payments.store', $invoice2), $basePayload)
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'Idempotency key conflict: please refresh and try again.']);

        $this->assertSame('3000000.00', (string) $invoice1->fresh()->paid_amount);
        $this->assertSame('0.00', (string) $invoice2->fresh()->paid_amount);
        $this->assertSame(1, CustomerPayment::query()->count());
    }

    public function test_in_flight_processing_row_returns_conflict(): void
    {
        $ctx = $this->seedContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['product'], 50, '600000.00', $ctx['manager']);
        $invoice = $this->createSalesInvoice($ctx);

        $key = (string) Str::uuid();
        $payload = [
            'payment_date' => now()->toDateString(),
            'amount' => '3000000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ];
        $url = route('sales.sales-invoices.payments.store', $invoice);
        $path = parse_url($url, PHP_URL_PATH);

        IdempotencyKey::query()->create([
            'user_id' => $ctx['finance']->id,
            'route_name' => 'sales.sales-invoices.payments.store',
            'key' => $key,
            'request_hash' => $this->canonicalRequestHash((string) $path, $payload),
            'status' => IdempotencyKey::STATUS_PROCESSING,
            'expires_at' => now()->addHours(24),
        ]);

        // JSON 409
        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $key)
            ->postJson($url, $payload)
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'This request is already being processed.']);

        // Web/Inertia flash error
        $this->actingAs($ctx['finance'])
            ->from(route('sales.sales-invoices.show', $invoice))
            ->withHeaders([
                'Idempotency-Key' => $key,
                'X-Inertia' => 'true',
                'Accept' => 'application/json',
            ])
            ->post($url, $payload)
            ->assertRedirect(route('sales.sales-invoices.show', $invoice))
            ->assertSessionHas('error', 'This request is already being processed.');

        $this->assertSame(0, CustomerPayment::query()->count());
        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);
    }

    public function test_validation_failure_deletes_processing_row_allowing_resubmit_with_same_uuid(): void
    {
        $ctx = $this->seedContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['product'], 50, '600000.00', $ctx['manager']);
        $invoice = $this->createSalesInvoice($ctx);

        $url = route('sales.sales-invoices.payments.store', $invoice);
        $expectedRedirect = route('sales.sales-invoices.show', $invoice);

        // JSON 422 cleans up row
        $jsonKey = (string) Str::uuid();
        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $jsonKey)
            ->postJson($url, [
                'payment_date' => now()->toDateString(),
                'amount' => '0.00',
                'payment_method' => PaymentMethod::BankTransfer->value,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('idempotency_keys', ['key' => $jsonKey]);

        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $jsonKey)
            ->post($url, [
                'payment_date' => now()->toDateString(),
                'amount' => '3000000.00',
                'payment_method' => PaymentMethod::BankTransfer->value,
            ])
            ->assertRedirect($expectedRedirect);

        $this->assertDatabaseHas('idempotency_keys', [
            'key' => $jsonKey,
            'status' => IdempotencyKey::STATUS_COMPLETED,
        ]);

        // Web redirect 302 with session errors cleans up row
        $webKey = (string) Str::uuid();
        $this->actingAs($ctx['finance'])
            ->from($expectedRedirect)
            ->withHeader('Idempotency-Key', $webKey)
            ->post($url, [
                'payment_date' => now()->toDateString(),
                'amount' => '0.00',
                'payment_method' => PaymentMethod::BankTransfer->value,
            ])
            ->assertRedirect($expectedRedirect)
            ->assertSessionHasErrors('amount');

        $this->assertDatabaseMissing('idempotency_keys', ['key' => $webKey]);

        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $webKey)
            ->post($url, [
                'payment_date' => now()->toDateString(),
                'amount' => '1000000.00',
                'payment_method' => PaymentMethod::BankTransfer->value,
            ])
            ->assertRedirect($expectedRedirect);

        $this->assertSame('4000000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame(2, CustomerPayment::query()->count());
    }

    public function test_invalid_non_uuid_header_returns_422_and_missing_header_passes_through(): void
    {
        $ctx = $this->seedContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['product'], 50, '600000.00', $ctx['manager']);
        $invoice = $this->createSalesInvoice($ctx);

        $url = route('sales.sales-invoices.payments.store', $invoice);
        $payload = [
            'payment_date' => now()->toDateString(),
            'amount' => '3000000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ];

        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', 'not-a-valid-uuid')
            ->post($url, $payload)
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'The Idempotency-Key header must be a valid UUID.']);

        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', '   ')
            ->post($url, $payload)
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'The Idempotency-Key header must be a valid UUID.']);

        $this->assertSame(0, CustomerPayment::query()->count());

        $this->flushHeaders()
            ->actingAs($ctx['finance'])
            ->post($url, $payload)
            ->assertRedirect(route('sales.sales-invoices.show', $invoice));

        $this->assertSame('3000000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame(0, DB::table('idempotency_keys')->count());
    }

    public function test_prune_command_removes_only_expired_rows_and_expired_key_can_be_reused(): void
    {
        $ctx = $this->seedContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['product'], 50, '600000.00', $ctx['manager']);
        $invoice = $this->createSalesInvoice($ctx);

        $expiredKey1 = (string) Str::uuid();
        $expiredKey2 = (string) Str::uuid();
        $activeKey = (string) Str::uuid();

        IdempotencyKey::query()->create([
            'user_id' => $ctx['finance']->id,
            'route_name' => 'sales.sales-invoices.payments.store',
            'key' => $expiredKey1,
            'request_hash' => str_repeat('a', 64),
            'status' => IdempotencyKey::STATUS_COMPLETED,
            'response_status' => 302,
            'expires_at' => now()->subMinute(),
        ]);

        IdempotencyKey::query()->create([
            'user_id' => $ctx['finance']->id,
            'route_name' => 'sales.sales-invoices.payments.store',
            'key' => $expiredKey2,
            'request_hash' => str_repeat('b', 64),
            'status' => IdempotencyKey::STATUS_PROCESSING,
            'expires_at' => now()->subHours(2),
        ]);

        IdempotencyKey::query()->create([
            'user_id' => $ctx['finance']->id,
            'route_name' => 'sales.sales-invoices.payments.store',
            'key' => $activeKey,
            'request_hash' => str_repeat('c', 64),
            'status' => IdempotencyKey::STATUS_COMPLETED,
            'response_status' => 302,
            'expires_at' => now()->addHour(),
        ]);

        $this->artisan('idempotency:prune')
            ->expectsOutputToContain('2')
            ->assertSuccessful();

        $this->assertDatabaseMissing('idempotency_keys', ['key' => $expiredKey1]);
        $this->assertDatabaseMissing('idempotency_keys', ['key' => $expiredKey2]);
        $this->assertDatabaseHas('idempotency_keys', ['key' => $activeKey]);

        // Unpruned expired row is replaced on reuse by the middleware
        $reusableKey = (string) Str::uuid();
        IdempotencyKey::query()->create([
            'user_id' => $ctx['finance']->id,
            'route_name' => 'sales.sales-invoices.payments.store',
            'key' => $reusableKey,
            'request_hash' => str_repeat('d', 64),
            'status' => IdempotencyKey::STATUS_COMPLETED,
            'response_status' => 302,
            'expires_at' => now()->subSecond(),
        ]);

        $this->actingAs($ctx['finance'])
            ->withHeader('Idempotency-Key', $reusableKey)
            ->post(route('sales.sales-invoices.payments.store', $invoice), [
                'payment_date' => now()->toDateString(),
                'amount' => '3000000.00',
                'payment_method' => PaymentMethod::BankTransfer->value,
            ])
            ->assertRedirect(route('sales.sales-invoices.show', $invoice));

        $this->assertSame('3000000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame(1, CustomerPayment::query()->count());
        $this->assertTrue(
            IdempotencyKey::query()
                ->where('key', $reusableKey)
                ->firstOrFail()
                ->expires_at
                ->isFuture(),
        );
    }
}
