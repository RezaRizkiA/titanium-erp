<?php

namespace Database\Seeders;

use App\Enums\PaymentMethod;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Sales\DeliveryOrderService;
use App\Services\Sales\SalesInvoiceService;
use App\Services\Sales\SalesOrderService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SalesSeeder extends Seeder
{
    private const IDEMPOTENCY_MARKER = 'Demo Ref: M5-SO-01';

    public function run(): void
    {
        DB::transaction(function (): void {
            if (SalesOrder::query()->where('notes', 'like', '%'.self::IDEMPOTENCY_MARKER.'%')->exists()) {
                return;
            }

            /** @var SalesOrderService $soService */
            $soService = app(SalesOrderService::class);
            /** @var DeliveryOrderService $doService */
            $doService = app(DeliveryOrderService::class);
            /** @var SalesInvoiceService $invoiceService */
            $invoiceService = app(SalesInvoiceService::class);

            $jkt = Warehouse::query()->where('code', 'WH-JKT-01')->firstOrFail();
            $sby = Warehouse::query()->where('code', 'WH-SBY-01')->firstOrFail();

            $cust1 = Customer::query()->where('code', 'CUST-001')->firstOrFail();
            $cust2 = Customer::query()->where('code', 'CUST-002')->firstOrFail();
            $cust3 = Customer::query()->where('code', 'CUST-003')->firstOrFail();
            $cust4 = Customer::query()->where('code', 'CUST-004')->firstOrFail();

            $sales = User::query()->where('email', 'sales@titanium-erp.test')->firstOrFail();
            $warehouseStaff = User::query()->where('email', 'warehouse@titanium-erp.test')->firstOrFail();
            $manager = User::query()->where('email', 'manager@titanium-erp.test')->firstOrFail();
            $finance = User::query()->where('email', 'finance@titanium-erp.test')->firstOrFail();

            /** @var Collection<string, Product> $products */
            $products = Product::query()
                ->where('is_active', true)
                ->get()
                ->keyBy('sku');

            $today = CarbonImmutable::today(config('app.timezone'));
            $twoMonthsAgo = $today->subMonthsNoOverflow(2);
            $oneMonthAgo = $today->subMonthNoOverflow();

            // SO-1 (delivered, T-2 months): CUST-001, WH-JKT-01, tax_rate=11.00 (net 60)
            // Safe SKUs in WH-JKT-01: ELK-CBL-NYY425, ELK-MCB-1P16
            $so1MonthStart = $twoMonthsAgo->startOfMonth();
            $so1 = $soService->createDraft($sales, [
                'customer_id' => $cust1->id,
                'warehouse_id' => $jkt->id,
                'customer_po_number' => 'PO-SA-2026-0101',
                'order_date' => $so1MonthStart->addDays(2)->toDateString(),
                'expected_delivery_date' => $so1MonthStart->addDays(5)->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'B2B power cable and circuit breaker project order. '.self::IDEMPOTENCY_MARKER,
                'items' => [
                    [
                        'product_id' => $products->get('ELK-CBL-NYY425')->id,
                        'ordered_qty' => 6,
                        'unit_price' => '1720000.00',
                        'notes' => 'Heavy-duty feeder cable lot.',
                    ],
                    [
                        'product_id' => $products->get('ELK-MCB-1P16')->id,
                        'ordered_qty' => 80,
                        'unit_price' => '58000.00',
                        'notes' => 'Panel distribution breakers.',
                    ],
                ],
            ]);
            $so1 = $soService->confirm($sales, $so1);
            $so1Items = $so1->items()->orderBy('id')->get();

            $do1 = $doService->createDraft($warehouseStaff, [
                'sales_order_id' => $so1->id,
                'delivery_date' => $so1MonthStart->addDays(4)->toDateString(),
                'recipient_name' => 'Irwan Setiawan',
                'shipping_address' => $cust1->address,
                'vehicle_number' => 'B 9120 TJD',
                'notes' => 'Full dispatch from Jakarta Central Warehouse.',
                'items' => $so1Items->map(static fn ($item): array => [
                    'sales_order_item_id' => $item->id,
                    'quantity' => (int) $item->ordered_qty,
                ])->all(),
            ]);
            $do1 = $doService->post($warehouseStaff, $do1);

            $inv1 = $invoiceService->createDraft($finance, [
                'sales_order_id' => $so1->id,
                'invoice_date' => $so1MonthStart->addDays(6)->toDateString(),
                'delivery_order_ids' => [$do1->id],
                'notes' => 'Full sales invoice for completed T-2 month project delivery.',
            ]);
            $inv1 = $invoiceService->post($finance, $inv1);
            $invoiceService->recordPayment($finance, $inv1, [
                'payment_date' => $so1MonthStart->addDays(19)->toDateString(),
                'amount' => bcadd((string) $inv1->grand_total, '0', 2),
                'payment_method' => PaymentMethod::BankTransfer->value,
                'reference_number' => 'RCP-BCA-M5-0001',
                'notes' => 'Settled in full via corporate bank transfer.',
            ]);

            // SO-2 (partially_delivered, T-1 month): CUST-002, WH-JKT-01, tax_rate=11.00 (net 30)
            // Safe SKUs in WH-JKT-01: ELK-CBL-NYY425, FST-BLT-M12SS
            $so2MonthStart = $oneMonthAgo->startOfMonth();
            $so2InvoiceDate = $so2MonthStart;
            $defaultSo2DueDate = $so2InvoiceDate->addDays((int) $cust2->payment_terms_days);
            $so2DueDate = $defaultSo2DueDate->lt($today) ? $defaultSo2DueDate : $today->subDay();

            $so2 = $soService->createDraft($sales, [
                'customer_id' => $cust2->id,
                'warehouse_id' => $jkt->id,
                'customer_po_number' => 'PO-DP-2026-0201',
                'order_date' => $so2MonthStart->subDays(3)->toDateString(),
                'expected_delivery_date' => $so2MonthStart->addDays(15)->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'Staggered fastener and heavy cable supply order. Demo Ref: M5-SO-02',
                'items' => [
                    [
                        'product_id' => $products->get('ELK-CBL-NYY425')->id,
                        'ordered_qty' => 5,
                        'unit_price' => '1720000.00',
                        'notes' => 'Production line power upgrade.',
                    ],
                    [
                        'product_id' => $products->get('FST-BLT-M12SS')->id,
                        'ordered_qty' => 10,
                        'unit_price' => '345000.00',
                        'notes' => 'Stainless assembly bolts.',
                    ],
                ],
            ]);
            $so2 = $soService->confirm($sales, $so2);
            $so2Items = $so2->items()->orderBy('id')->get();
            $so2CableItem = $so2Items->firstWhere('product_id', $products->get('ELK-CBL-NYY425')->id);
            $so2BoltItem = $so2Items->firstWhere('product_id', $products->get('FST-BLT-M12SS')->id);

            $do2a = $doService->createDraft($warehouseStaff, [
                'sales_order_id' => $so2->id,
                'delivery_date' => $so2MonthStart->toDateString(),
                'recipient_name' => 'Maya Puspita',
                'shipping_address' => $cust2->address,
                'vehicle_number' => 'B 9345 TJD',
                'notes' => 'First partial shipment for Delta Presisi.',
                'items' => [
                    ['sales_order_item_id' => $so2CableItem->id, 'quantity' => 2],
                    ['sales_order_item_id' => $so2BoltItem->id, 'quantity' => 4],
                ],
            ]);
            $do2a = $doService->post($warehouseStaff, $do2a);

            // DO-2b deliberately left unbilled to populate the unbilled posted DO queue
            $do2b = $doService->createDraft($warehouseStaff, [
                'sales_order_id' => $so2->id,
                'delivery_date' => $so2MonthStart->addDays(10)->toDateString(),
                'recipient_name' => 'Maya Puspita',
                'shipping_address' => $cust2->address,
                'vehicle_number' => 'B 9345 TJD',
                'notes' => 'Second partial shipment awaiting billing.',
                'items' => [
                    ['sales_order_item_id' => $so2CableItem->id, 'quantity' => 1],
                    ['sales_order_item_id' => $so2BoltItem->id, 'quantity' => 2],
                ],
            ]);
            $doService->post($warehouseStaff, $do2b);

            $inv2 = $invoiceService->createDraft($finance, [
                'sales_order_id' => $so2->id,
                'invoice_date' => $so2InvoiceDate->toDateString(),
                'due_date' => $so2DueDate->toDateString(),
                'delivery_order_ids' => [$do2a->id],
                'notes' => 'Billed for first partial delivery; remaining balance overdue.',
            ]);
            $inv2 = $invoiceService->post($finance, $inv2);
            $partialAmount = bcmul(bcadd((string) $inv2->grand_total, '0', 2), '0.50', 2);
            $invoiceService->recordPayment($finance, $inv2, [
                'payment_date' => $so2MonthStart->addDays(14)->toDateString(),
                'amount' => $partialAmount,
                'payment_method' => PaymentMethod::BankTransfer->value,
                'reference_number' => 'RCP-MDR-M5-0002',
                'notes' => 'Partial 50% remittance received; balance overdue.',
            ]);

            // SO-3 (delivered, current month): CUST-003, WH-SBY-01, tax_rate=11.00 (net 14)
            // Safe SKUs in WH-SBY-01: ELK-MCB-1P16, FST-BLT-M12SS, FST-ANC-M10ZN
            $so3 = $soService->createDraft($sales, [
                'customer_id' => $cust3->id,
                'warehouse_id' => $sby->id,
                'customer_po_number' => 'PO-SG-2026-0301',
                'order_date' => $today->startOfMonth()->toDateString(),
                'expected_delivery_date' => $today->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'Surabaya regional electrical and anchor restock. Demo Ref: M5-SO-03',
                'items' => [
                    [
                        'product_id' => $products->get('ELK-MCB-1P16')->id,
                        'ordered_qty' => 40,
                        'unit_price' => '58000.00',
                        'notes' => 'Regional reseller stock batch.',
                    ],
                    [
                        'product_id' => $products->get('FST-BLT-M12SS')->id,
                        'ordered_qty' => 12,
                        'unit_price' => '345000.00',
                        'notes' => 'Fastener restock boxes.',
                    ],
                    [
                        'product_id' => $products->get('FST-ANC-M10ZN')->id,
                        'ordered_qty' => 5,
                        'unit_price' => '210000.00',
                        'notes' => 'Concrete anchor bolt boxes.',
                    ],
                ],
            ]);
            $so3 = $soService->confirm($sales, $so3);
            $so3Items = $so3->items()->orderBy('id')->get();

            // Manager has global warehouse access to post Surabaya DOs
            $do3 = $doService->createDraft($manager, [
                'sales_order_id' => $so3->id,
                'delivery_date' => $today->toDateString(),
                'recipient_name' => 'Hadi Susanto',
                'shipping_address' => $cust3->address,
                'vehicle_number' => 'L 8412 TJD',
                'notes' => 'Full dispatch from Surabaya Branch Warehouse.',
                'items' => $so3Items->map(static fn ($item): array => [
                    'sales_order_item_id' => $item->id,
                    'quantity' => (int) $item->ordered_qty,
                ])->all(),
            ]);
            $do3 = $doService->post($manager, $do3);

            $inv3 = $invoiceService->createDraft($finance, [
                'sales_order_id' => $so3->id,
                'invoice_date' => $today->toDateString(),
                'delivery_order_ids' => [$do3->id],
                'notes' => 'Current month unpaid invoice ready for collection tracking.',
            ]);
            $invoiceService->post($finance, $inv3);

            // SO-4 (pending_credit_approval): CUST-002, WH-JKT-01
            // Confirmed after SO-2's overdue invoice is posted -> triggers has_overdue_invoices
            $so4 = $soService->createDraft($sales, [
                'customer_id' => $cust2->id,
                'warehouse_id' => $jkt->id,
                'customer_po_number' => 'PO-DP-2026-0401',
                'order_date' => $today->toDateString(),
                'expected_delivery_date' => $today->addDays(7)->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'Follow-up fastener order held pending overdue AR clearance. Demo Ref: M5-SO-04',
                'items' => [
                    [
                        'product_id' => $products->get('FST-BLT-M12SS')->id,
                        'ordered_qty' => 8,
                        'unit_price' => '345000.00',
                        'notes' => 'Urgent replenishment pending credit override.',
                    ],
                ],
            ]);
            $soService->confirm($sales, $so4);

            // SO-5 (confirmed, COD, delivered_qty = 0): CUST-004, WH-JKT-01
            $so5 = $soService->createDraft($sales, [
                'customer_id' => $cust4->id,
                'warehouse_id' => $jkt->id,
                'customer_po_number' => 'PO-KTM-2026-0501',
                'order_date' => $today->toDateString(),
                'expected_delivery_date' => $today->addDays(3)->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'COD order ready for Jakarta warehouse dispatch. Demo Ref: M5-SO-05',
                'items' => [
                    [
                        'product_id' => $products->get('ELK-MCB-1P16')->id,
                        'ordered_qty' => 30,
                        'unit_price' => '58000.00',
                        'notes' => 'Ready to pick and ship on cash-on-delivery terms.',
                    ],
                ],
            ]);
            $soService->confirm($sales, $so5);

            // SO-6 (closed): CUST-001, WH-JKT-01 -> 1 partial posted DO left unbilled (unbilled_closed_so)
            $so6 = $soService->createDraft($sales, [
                'customer_id' => $cust1->id,
                'warehouse_id' => $jkt->id,
                'customer_po_number' => 'PO-SA-2026-0601',
                'order_date' => $today->subDays(5)->toDateString(),
                'expected_delivery_date' => $today->subDay()->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'Partial project allocation closed short with unbilled delivery order. Demo Ref: M5-SO-06',
                'items' => [
                    [
                        'product_id' => $products->get('ELK-CBL-NYY425')->id,
                        'ordered_qty' => 6,
                        'unit_price' => '1720000.00',
                        'notes' => 'Partial cable allocation prior to schedule revision.',
                    ],
                ],
            ]);
            $so6 = $soService->confirm($sales, $so6);
            $so6Item = $so6->items()->firstOrFail();

            $do6 = $doService->createDraft($warehouseStaff, [
                'sales_order_id' => $so6->id,
                'delivery_date' => $today->subDays(2)->toDateString(),
                'recipient_name' => 'Irwan Setiawan',
                'shipping_address' => $cust1->address,
                'vehicle_number' => 'B 9120 TJD',
                'notes' => 'Partial dispatch left unbilled to demonstrate closed-SO credit exposure.',
                'items' => [
                    ['sales_order_item_id' => $so6Item->id, 'quantity' => 2],
                ],
            ]);
            $doService->post($warehouseStaff, $do6);

            $soService->closeShort($manager, $so6, 'Remaining 4 rolls cancelled by customer project rescheduling.');

            // SO-7 (draft): created by sales@titanium-erp.test
            $soService->createDraft($sales, [
                'customer_id' => $cust3->id,
                'warehouse_id' => $sby->id,
                'customer_po_number' => 'PO-SG-2026-0701',
                'order_date' => $today->toDateString(),
                'expected_delivery_date' => $today->addDays(10)->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'Draft quotation awaiting customer confirmation. Demo Ref: M5-SO-07',
                'items' => [
                    [
                        'product_id' => $products->get('ELK-MCB-1P16')->id,
                        'ordered_qty' => 25,
                        'unit_price' => '58000.00',
                        'notes' => 'Preliminary Surabaya breaker allocation.',
                    ],
                    [
                        'product_id' => $products->get('FST-BLT-M12SS')->id,
                        'ordered_qty' => 5,
                        'unit_price' => '345000.00',
                        'notes' => 'Preliminary fastener bundle.',
                    ],
                ],
            ]);
        });
    }
}
