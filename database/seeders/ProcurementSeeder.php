<?php

namespace Database\Seeders;

use App\Enums\PaymentMethod;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Procurement\GoodsReceiptService;
use App\Services\Procurement\PurchaseOrderService;
use App\Services\Procurement\SupplierInvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProcurementSeeder extends Seeder
{
    private const IDEMPOTENCY_MARKER = 'Demo Ref: M4-PO-01';

    public function run(): void
    {
        DB::transaction(function (): void {
            if (PurchaseOrder::query()->where('notes', 'like', '%'.self::IDEMPOTENCY_MARKER.'%')->exists()) {
                return;
            }

            /** @var PurchaseOrderService $poService */
            $poService = app(PurchaseOrderService::class);
            /** @var GoodsReceiptService $grService */
            $grService = app(GoodsReceiptService::class);
            /** @var SupplierInvoiceService $invoiceService */
            $invoiceService = app(SupplierInvoiceService::class);

            $jkt = Warehouse::query()->where('code', 'WH-JKT-01')->firstOrFail();
            $sby = Warehouse::query()->where('code', 'WH-SBY-01')->firstOrFail();

            $sup1 = Supplier::query()->where('code', 'SUP-001')->firstOrFail();
            $sup2 = Supplier::query()->where('code', 'SUP-002')->firstOrFail();
            $sup3 = Supplier::query()->where('code', 'SUP-003')->firstOrFail();

            $purchasing = User::query()->where('email', 'purchasing@titanium-erp.test')->firstOrFail();
            $manager = User::query()->where('email', 'manager@titanium-erp.test')->firstOrFail();
            $warehouseStaff = User::query()->where('email', 'warehouse@titanium-erp.test')->firstOrFail();
            $finance = User::query()->where('email', 'finance@titanium-erp.test')->firstOrFail();

            /** @var Collection<string, Product> $products */
            $products = Product::query()
                ->where('is_active', true)
                ->get()
                ->keyBy('sku');

            $today = CarbonImmutable::today(config('app.timezone'));

            // PO-1 (received): SUP-001, WH-JKT-01, tax_rate=11.00 (net 30)
            // Safe SKUs in WH-JKT-01: ELK-CBL-NYY425, ELK-MCB-1P16
            $po1 = $poService->createDraft($purchasing, [
                'supplier_id' => $sup1->id,
                'warehouse_id' => $jkt->id,
                'order_date' => $today->subDays(22)->toDateString(),
                'expected_delivery_date' => $today->subDays(15)->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'Quarterly electrical cable and breaker replenishment. '.self::IDEMPOTENCY_MARKER,
                'items' => [
                    [
                        'product_id' => $products->get('ELK-CBL-NYY425')->id,
                        'ordered_qty' => 10,
                        'unit_price' => '1450000.00',
                        'notes' => 'Heavy cable bay restock.',
                    ],
                    [
                        'product_id' => $products->get('ELK-MCB-1P16')->id,
                        'ordered_qty' => 50,
                        'unit_price' => '42000.00',
                        'notes' => 'Standard 1P 16A breaker lot.',
                    ],
                ],
            ]);
            $po1 = $poService->submit($purchasing, $po1);
            $po1 = $poService->approve($manager, $po1);
            $po1Items = $po1->items()->orderBy('id')->get();

            $gr1 = $grService->createDraft($warehouseStaff, [
                'purchase_order_id' => $po1->id,
                'received_date' => $today->subDays(16)->toDateString(),
                'supplier_delivery_note' => 'SJ-KPN-2026-0101',
                'notes' => 'Received complete in good condition at Jakarta Central Warehouse.',
                'items' => $po1Items->map(static fn ($item): array => [
                    'purchase_order_item_id' => $item->id,
                    'quantity' => (int) $item->ordered_qty,
                ])->all(),
            ]);
            $gr1 = $grService->post($warehouseStaff, $gr1);

            $inv1 = $invoiceService->createDraft($finance, [
                'purchase_order_id' => $po1->id,
                'supplier_invoice_number' => 'INV-KPN-2026-0001',
                'invoice_date' => $today->subDays(15)->toDateString(),
                'goods_receipt_ids' => [$gr1->id],
                'notes' => 'Full 3-way match against completed Jakarta replenishment order.',
            ]);
            $inv1 = $invoiceService->post($finance, $inv1);
            $invoiceService->recordPayment($finance, $inv1, [
                'payment_date' => $today->subDays(3)->toDateString(),
                'amount' => bcadd((string) $inv1->grand_total, '0', 2),
                'payment_method' => PaymentMethod::BankTransfer->value,
                'reference_number' => 'TRF-BCA-20260101',
                'notes' => 'Settled in full via corporate bank transfer.',
            ]);

            // PO-2 (partially_received): SUP-002, WH-SBY-01, tax_rate=11.00 (net 14)
            // Safe SKUs in WH-SBY-01: FST-BLT-M12SS, FST-ANC-M10ZN
            $po2 = $poService->createDraft($purchasing, [
                'supplier_id' => $sup2->id,
                'warehouse_id' => $sby->id,
                'order_date' => $today->subDays(32)->toDateString(),
                'expected_delivery_date' => $today->subDays(20)->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'East Java fastener restock in staggered deliveries. Demo Ref: M4-PO-02',
                'items' => [
                    [
                        'product_id' => $products->get('FST-BLT-M12SS')->id,
                        'ordered_qty' => 40,
                        'unit_price' => '285000.00',
                        'notes' => 'Stainless hex bolt boxes.',
                    ],
                    [
                        'product_id' => $products->get('FST-ANC-M10ZN')->id,
                        'ordered_qty' => 30,
                        'unit_price' => '165000.00',
                        'notes' => 'Zinc-plated anchor bolt boxes.',
                    ],
                ],
            ]);
            $po2 = $poService->submit($purchasing, $po2);
            $po2 = $poService->approve($manager, $po2);
            $po2Items = $po2->items()->orderBy('id')->get();
            $po2BoltItem = $po2Items->firstWhere('product_id', $products->get('FST-BLT-M12SS')->id);
            $po2AnchorItem = $po2Items->firstWhere('product_id', $products->get('FST-ANC-M10ZN')->id);

            // Manager has global warehouse access to post Surabaya GRs
            $gr2a = $grService->createDraft($manager, [
                'purchase_order_id' => $po2->id,
                'received_date' => $today->subDays(26)->toDateString(),
                'supplier_delivery_note' => 'SJ-BBP-2026-0201',
                'notes' => 'First partial shipment received at Surabaya Branch Warehouse.',
                'items' => [
                    ['purchase_order_item_id' => $po2BoltItem->id, 'quantity' => 15],
                    ['purchase_order_item_id' => $po2AnchorItem->id, 'quantity' => 10],
                ],
            ]);
            $gr2a = $grService->post($manager, $gr2a);

            // GR-2b deliberately left unbilled for 3-way match demo
            $gr2b = $grService->createDraft($manager, [
                'purchase_order_id' => $po2->id,
                'received_date' => $today->subDays(4)->toDateString(),
                'supplier_delivery_note' => 'SJ-BBP-2026-0202',
                'notes' => 'Second partial shipment received; awaiting supplier invoice.',
                'items' => [
                    ['purchase_order_item_id' => $po2BoltItem->id, 'quantity' => 10],
                ],
            ]);
            $grService->post($manager, $gr2b);

            // invoice_date = today - 25 days with net 14 -> due_date = today - 11 days (dynamically overdue)
            $inv2 = $invoiceService->createDraft($finance, [
                'purchase_order_id' => $po2->id,
                'supplier_invoice_number' => 'INV-BBP-2026-0001',
                'invoice_date' => $today->subDays(25)->toDateString(),
                'goods_receipt_ids' => [$gr2a->id],
                'notes' => 'Billed for first partial delivery; remaining balance overdue.',
            ]);
            $inv2 = $invoiceService->post($finance, $inv2);
            $partialAmount = bcmul(bcadd((string) $inv2->grand_total, '0', 2), '0.40', 2);
            $invoiceService->recordPayment($finance, $inv2, [
                'payment_date' => $today->subDays(5)->toDateString(),
                'amount' => $partialAmount,
                'payment_method' => PaymentMethod::BankTransfer->value,
                'reference_number' => 'TRF-MDR-20260201',
                'notes' => 'Partial 40% down payment remitted; balance scheduled next cycle.',
            ]);

            // PO-3 (approved, received_qty = 0): SUP-003, WH-JKT-01, tax_rate=11.00
            $po3 = $poService->createDraft($purchasing, [
                'supplier_id' => $sup3->id,
                'warehouse_id' => $jkt->id,
                'order_date' => $today->subDays(4)->toDateString(),
                'expected_delivery_date' => $today->addDays(7)->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'Scheduled lubricant drums delivery awaiting warehouse arrival. Demo Ref: M4-PO-03',
                'items' => [
                    [
                        'product_id' => $products->get('LUB-HYD-ISO46')->id,
                        'ordered_qty' => 6,
                        'unit_price' => '4850000.00',
                        'notes' => '200L anti-wear hydraulic oil drums.',
                    ],
                    [
                        'product_id' => $products->get('LUB-GRS-EP2')->id,
                        'ordered_qty' => 4,
                        'unit_price' => '5200000.00',
                        'notes' => 'Replenish low-stock lithium grease.',
                    ],
                ],
            ]);
            $po3 = $poService->submit($purchasing, $po3);
            $poService->approve($manager, $po3);

            // PO-4 (pending_approval): created & submitted by purchasing@titanium-erp.test
            $po4 = $poService->createDraft($purchasing, [
                'supplier_id' => $sup2->id,
                'warehouse_id' => $jkt->id,
                'order_date' => $today->subDay()->toDateString(),
                'expected_delivery_date' => $today->addDays(10)->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'Stainless fastener order pending operational manager sign-off. Demo Ref: M4-PO-04',
                'items' => [
                    [
                        'product_id' => $products->get('FST-BLT-M12SS')->id,
                        'ordered_qty' => 25,
                        'unit_price' => '285000.00',
                        'notes' => 'Buffer stock for Q1 contractor orders.',
                    ],
                ],
            ]);
            $poService->submit($purchasing, $po4);

            // PO-5 (closed): SUP-001, WH-JKT-01, tax_rate=0.00 -> 1 partial posted GR -> closed short -> unpaid invoice
            // Safe SKU in WH-JKT-01: ELK-MCB-1P16
            $po5 = $poService->createDraft($purchasing, [
                'supplier_id' => $sup1->id,
                'warehouse_id' => $jkt->id,
                'order_date' => $today->subDays(12)->toDateString(),
                'expected_delivery_date' => $today->subDays(5)->toDateString(),
                'tax_rate' => '0.00',
                'notes' => 'Tax-exempt bonded project order closed short after partial delivery. Demo Ref: M4-PO-05',
                'items' => [
                    [
                        'product_id' => $products->get('ELK-MCB-1P16')->id,
                        'ordered_qty' => 100,
                        'unit_price' => '42000.00',
                        'notes' => 'Circuit breaker batch allocation.',
                    ],
                ],
            ]);
            $po5 = $poService->submit($purchasing, $po5);
            $po5 = $poService->approve($manager, $po5);
            $po5Item = $po5->items()->firstOrFail();

            $gr5 = $grService->createDraft($warehouseStaff, [
                'purchase_order_id' => $po5->id,
                'received_date' => $today->subDays(2)->toDateString(),
                'supplier_delivery_note' => 'SJ-KPN-2026-0501',
                'notes' => 'Only 60 units available from supplier allocation.',
                'items' => [
                    ['purchase_order_item_id' => $po5Item->id, 'quantity' => 60],
                ],
            ]);
            $gr5 = $grService->post($warehouseStaff, $gr5);

            $poService->closeShort($manager, $po5, 'Remaining 40 units cancelled per supplier stockout notice.');

            $inv5 = $invoiceService->createDraft($finance, [
                'purchase_order_id' => $po5->id,
                'supplier_invoice_number' => 'INV-KPN-2026-0002',
                'invoice_date' => $today->toDateString(),
                'goods_receipt_ids' => [$gr5->id],
                'notes' => 'Unpaid invoice matching the 60 received units prior to short close.',
            ]);
            $invoiceService->post($finance, $inv5);

            // PO-6 (draft): created by purchasing@titanium-erp.test
            $poService->createDraft($purchasing, [
                'supplier_id' => $sup3->id,
                'warehouse_id' => $sby->id,
                'order_date' => $today->toDateString(),
                'expected_delivery_date' => $today->addDays(14)->toDateString(),
                'tax_rate' => '11.00',
                'notes' => 'Draft restock request pending price confirmation. Demo Ref: M4-PO-06',
                'items' => [
                    [
                        'product_id' => $products->get('LUB-HYD-ISO46')->id,
                        'ordered_qty' => 4,
                        'unit_price' => '4850000.00',
                        'notes' => 'Preliminary Surabaya drum allocation.',
                    ],
                ],
            ]);
        });
    }
}
