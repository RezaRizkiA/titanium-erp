<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { hasFlashError, useIdempotencyKey } from '@/composables/useIdempotencyKey';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency, formatPaymentTerms } from '@/lib/formatters';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

interface GrItemLine {
    purchase_order_item_id: number;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    quantity: number;
    unit_price: string;
}

interface UnbilledGoodsReceipt {
    id: number;
    receipt_number: string;
    received_date: string | null;
    supplier_delivery_note: string | null;
    total_quantity: number;
    total_dpp_value: string;
    items: GrItemLine[];
}

interface BillablePurchaseOrder {
    id: number;
    po_number: string;
    status: string;
    status_label: string;
    supplier_id: number;
    supplier_code: string;
    supplier_name: string;
    supplier_is_active: boolean;
    warehouse_code: string;
    warehouse_name: string;
    payment_terms_days: number;
    tax_rate: string;
    goods_receipts: UnbilledGoodsReceipt[];
}

interface AggregatedRow {
    purchase_order_item_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    quantity: number;
    unit_price: string;
    line_total_cents: bigint;
}

const props = defineProps<{
    purchaseOrders: BillablePurchaseOrder[];
    selectedPurchaseOrderId: number | null;
    defaultInvoiceDate: string;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Supplier Invoices',
        href: '/procurement/supplier-invoices',
    },
    {
        title: 'New Supplier Invoice',
        href: '/procurement/supplier-invoices/create',
    },
];

const page = usePage<SharedData>();
const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');

const addDaysToIsoDate = (isoDate: string, days: number): string => {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(isoDate.trim());
    if (!match) {
        return isoDate;
    }

    const utc = Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]) + Math.max(0, days));
    const date = new Date(utc);
    const y = date.getUTCFullYear();
    const m = String(date.getUTCMonth() + 1).padStart(2, '0');
    const d = String(date.getUTCDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
};

const parseToHundredths = (raw: string | number): bigint => {
    const cleaned = String(raw ?? '').trim();
    if (!/^\d+(?:\.\d+)?$/.test(cleaned)) {
        return 0n;
    }
    const [intPart, fracPart = ''] = cleaned.split('.');
    const padded = (fracPart + '00').slice(0, 2);
    return BigInt(intPart) * 100n + BigInt(padded);
};

const centsToDecimal = (cents: bigint): string => {
    const intPart = cents / 100n;
    const fracPart = String(cents % 100n).padStart(2, '0');
    return `${intPart}.${fracPart}`;
};

const computeTaxCents = (subtotalCents: bigint, taxRate: string): bigint => {
    const basisPoints = parseToHundredths(taxRate);
    const numerator = subtotalCents * basisPoints;
    const quotient = numerator / 10000n;
    const remainder = numerator % 10000n;
    return remainder * 2n >= 10000n ? quotient + 1n : quotient;
};

const form = useForm({
    purchase_order_id: props.selectedPurchaseOrderId ? String(props.selectedPurchaseOrderId) : '',
    supplier_invoice_number: '',
    invoice_date: props.defaultInvoiceDate,
    due_date: props.defaultInvoiceDate,
    goods_receipt_ids: [] as number[],
    notes: '',
});

const fieldErrors = computed(() => form.errors as Record<string, string | undefined>);
const dueDateManuallyEdited = ref(false);
const selectedGrIds = ref<number[]>([]);

const selectedPo = computed(() => {
    return props.purchaseOrders.find((po) => String(po.id) === String(form.purchase_order_id)) ?? null;
});

watch(
    () => form.purchase_order_id,
    () => {
        dueDateManuallyEdited.value = false;
        const po = selectedPo.value;
        selectedGrIds.value = po ? po.goods_receipts.map((gr) => gr.id) : [];
        if (po && form.invoice_date) {
            form.due_date = addDaysToIsoDate(form.invoice_date, po.payment_terms_days);
        } else {
            form.due_date = form.invoice_date;
        }
        form.clearErrors();
    },
    { immediate: true },
);

watch(
    () => form.invoice_date,
    (nextDate) => {
        if (!dueDateManuallyEdited.value && selectedPo.value && nextDate) {
            form.due_date = addDaysToIsoDate(nextDate, selectedPo.value.payment_terms_days);
        }
    },
);

const toggleGr = (grId: number): void => {
    if (selectedGrIds.value.includes(grId)) {
        selectedGrIds.value = selectedGrIds.value.filter((id) => id !== grId);
    } else {
        selectedGrIds.value = [...selectedGrIds.value, grId];
    }
};

const aggregatedRows = computed<AggregatedRow[]>(() => {
    if (!selectedPo.value) {
        return [];
    }

    const map = new Map<number, AggregatedRow>();

    for (const gr of selectedPo.value.goods_receipts) {
        if (!selectedGrIds.value.includes(gr.id)) {
            continue;
        }

        for (const item of gr.items) {
            const existing = map.get(item.purchase_order_item_id);
            if (existing) {
                existing.quantity += item.quantity;
                existing.line_total_cents = BigInt(existing.quantity) * parseToHundredths(existing.unit_price);
            } else {
                map.set(item.purchase_order_item_id, {
                    purchase_order_item_id: item.purchase_order_item_id,
                    sku: item.sku,
                    product_name: item.product_name,
                    product_is_active: item.product_is_active,
                    uom_code: item.uom_code,
                    quantity: item.quantity,
                    unit_price: item.unit_price,
                    line_total_cents: BigInt(item.quantity) * parseToHundredths(item.unit_price),
                });
            }
        }
    }

    return Array.from(map.values()).sort((a, b) => a.purchase_order_item_id - b.purchase_order_item_id);
});

const subtotalCents = computed(() => aggregatedRows.value.reduce((acc, row) => acc + row.line_total_cents, 0n));
const taxCents = computed(() => (selectedPo.value ? computeTaxCents(subtotalCents.value, selectedPo.value.tax_rate) : 0n));
const grandTotalCents = computed(() => subtotalCents.value + taxCents.value);

const grErrorMessages = computed(() => {
    return Object.entries(fieldErrors.value)
        .filter(([key, value]) => key.startsWith('goods_receipt_ids') && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
});

const idempotency = useIdempotencyKey();

const submit = (): void => {
    form.transform((data) => ({
        purchase_order_id: data.purchase_order_id ? Number(data.purchase_order_id) : '',
        supplier_invoice_number: data.supplier_invoice_number,
        invoice_date: data.invoice_date,
        due_date: data.due_date,
        goods_receipt_ids: selectedGrIds.value,
        notes: data.notes,
    })).post(route('procurement.supplier-invoices.store'), {
        headers: idempotency.headers(),
        onSuccess: (page) => {
            if (hasFlashError(page)) {
                return;
            }

            idempotency.rotate();
        },
    });
};
</script>

<template>
    <Head title="New Supplier Invoice" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">New Supplier Invoice</h1>
                <p class="text-sm text-muted-foreground">
                    Match one or more unbilled posted goods receipts against their parent purchase order. Prices and tax rates are locked server-side
                    from the PO (Strict 3-Way Matching).
                </p>
            </div>

            <form class="flex flex-col gap-6" @submit.prevent="submit">
                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Invoice Header</CardTitle>
                        <CardDescription>
                            Select the purchase order with unbilled posted goods receipts and enter the physical supplier invoice details.
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                        <div class="grid gap-1.5 md:col-span-2 lg:col-span-2">
                            <Label for="sinv-po">Purchase Order</Label>
                            <select
                                id="sinv-po"
                                v-model="form.purchase_order_id"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                required
                            >
                                <option value="">Select PO with unbilled posted GR...</option>
                                <option v-for="po in purchaseOrders" :key="po.id" :value="String(po.id)">
                                    {{ po.po_number }} — {{ po.supplier_name }} ({{ po.warehouse_code }}, {{ po.status_label }})
                                </option>
                            </select>
                            <p v-if="selectedPo" class="text-xs text-muted-foreground">
                                Terms: <span class="font-medium">{{ formatPaymentTerms(selectedPo.payment_terms_days) }}</span> • Tax / PPN:
                                <span class="font-mono font-medium">{{ selectedPo.tax_rate }}%</span>
                                <span v-if="!selectedPo.supplier_is_active" class="ml-1.5 text-amber-600 dark:text-amber-400">
                                    • Supplier inactive (billing allowed)
                                </span>
                            </p>
                            <p v-if="purchaseOrders.length === 0" class="text-xs text-amber-600 dark:text-amber-400">
                                No purchase orders currently have unbilled posted goods receipts.
                            </p>
                            <InputError :message="fieldErrors.purchase_order_id" />
                        </div>

                        <div class="grid gap-1.5 md:col-span-2 lg:col-span-2">
                            <Label for="sinv-supplier-number">Supplier Invoice Number</Label>
                            <Input
                                id="sinv-supplier-number"
                                v-model="form.supplier_invoice_number"
                                maxlength="100"
                                required
                                placeholder="e.g. FP-2026-0001"
                            />
                            <p class="text-xs text-muted-foreground">Must be unique (case-insensitive) among active invoices for this supplier.</p>
                            <InputError :message="fieldErrors.supplier_invoice_number" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="sinv-invoice-date">Invoice Date</Label>
                            <Input id="sinv-invoice-date" v-model="form.invoice_date" type="date" required />
                            <InputError :message="fieldErrors.invoice_date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="sinv-due-date">Due Date</Label>
                            <Input
                                id="sinv-due-date"
                                v-model="form.due_date"
                                type="date"
                                :min="form.invoice_date"
                                required
                                @input="dueDateManuallyEdited = true"
                            />
                            <p class="text-xs text-muted-foreground">
                                Defaults to invoice date + {{ selectedPo?.payment_terms_days ?? 0 }} day(s). Customizable while Draft.
                            </p>
                            <InputError :message="fieldErrors.due_date" />
                        </div>

                        <div class="grid gap-1.5 md:col-span-2">
                            <Label for="sinv-notes">Notes (Optional)</Label>
                            <textarea
                                id="sinv-notes"
                                v-model="form.notes"
                                rows="2"
                                maxlength="1000"
                                placeholder="Tax invoice reference, bank instructions, or matching remarks..."
                                class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            />
                            <InputError :message="fieldErrors.notes" />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Select Posted Goods Receipts</CardTitle>
                        <CardDescription>
                            Choose one or more unbilled posted goods receipts belonging to the selected purchase order. Claimed GRs are locked
                            immediately while this invoice is Draft or active.
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4">
                        <ul v-if="grErrorMessages.length > 0" class="list-disc space-y-0.5 pl-5 text-sm text-destructive">
                            <li v-for="(msg, index) in grErrorMessages" :key="index">{{ msg }}</li>
                        </ul>

                        <div v-if="!selectedPo" class="rounded-md border border-dashed px-4 py-8 text-center text-sm text-muted-foreground">
                            Select a purchase order above to load unbilled posted goods receipts.
                        </div>

                        <div v-else class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                    <tr>
                                        <th class="w-12 px-3 py-2.5 text-center">Incl.</th>
                                        <th class="px-3 py-2.5">GR #</th>
                                        <th class="px-3 py-2.5">Received Date</th>
                                        <th class="px-3 py-2.5">Delivery Note</th>
                                        <th class="px-3 py-2.5 text-right">Total Qty</th>
                                        <th class="px-3 py-2.5 text-right">DPP Value</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr
                                        v-for="gr in selectedPo.goods_receipts"
                                        :key="gr.id"
                                        class="cursor-pointer hover:bg-muted/20"
                                        @click="toggleGr(gr.id)"
                                    >
                                        <td class="px-3 py-3 text-center" @click.stop>
                                            <input
                                                :checked="selectedGrIds.includes(gr.id)"
                                                type="checkbox"
                                                :aria-label="`Include ${gr.receipt_number}`"
                                                class="h-4 w-4 rounded border-input text-primary focus:ring-ring"
                                                @change="toggleGr(gr.id)"
                                            />
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-3 font-mono text-xs font-medium">{{ gr.receipt_number }}</td>
                                        <td class="whitespace-nowrap px-3 py-3 font-mono text-xs">{{ gr.received_date || '—' }}</td>
                                        <td class="px-3 py-3 text-xs">{{ gr.supplier_delivery_note || '—' }}</td>
                                        <td class="whitespace-nowrap px-3 py-3 text-right font-mono tabular-nums">{{ gr.total_quantity }}</td>
                                        <td class="whitespace-nowrap px-3 py-3 text-right font-mono font-medium tabular-nums">
                                            {{ formatCurrency(gr.total_dpp_value, currencyCode) }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Aggregated Line Preview (3-Way Matched)</CardTitle>
                        <CardDescription>
                            One line per purchase order item combining quantities across the selected goods receipts at the locked PO DPP unit price.
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="p-0">
                        <div v-if="aggregatedRows.length === 0" class="px-4 py-8 text-center text-sm text-muted-foreground">
                            Select at least one goods receipt to preview aggregated line items and tax calculation.
                        </div>
                        <div v-else class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                    <tr>
                                        <th class="px-4 py-3">SKU &amp; Product</th>
                                        <th class="px-4 py-3">UoM</th>
                                        <th class="px-4 py-3 text-right">Matched Qty</th>
                                        <th class="px-4 py-3 text-right">PO Unit Price (DPP)</th>
                                        <th class="px-4 py-3 text-right">Line Total</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr v-for="row in aggregatedRows" :key="row.purchase_order_item_id">
                                        <td class="px-4 py-3">
                                            <div class="flex items-center gap-1.5">
                                                <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                                    {{ row.sku }}
                                                </span>
                                                <span
                                                    v-if="!row.product_is_active"
                                                    class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                                                >
                                                    Inactive
                                                </span>
                                            </div>
                                            <div class="mt-0.5 font-medium">{{ row.product_name }}</div>
                                        </td>
                                        <td class="px-4 py-3">
                                            <span class="inline-flex rounded-md border bg-muted/60 px-2 py-0.5 font-mono text-xs">
                                                {{ row.uom_code }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-right font-mono font-semibold tabular-nums">{{ row.quantity }}</td>
                                        <td class="px-4 py-3 text-right font-mono tabular-nums">
                                            {{ formatCurrency(row.unit_price, currencyCode) }}
                                        </td>
                                        <td class="px-4 py-3 text-right font-mono font-medium tabular-nums">
                                            {{ formatCurrency(centsToDecimal(row.line_total_cents), currencyCode) }}
                                        </td>
                                    </tr>
                                </tbody>
                                <tfoot class="border-t bg-muted/20 text-sm">
                                    <tr>
                                        <td colspan="4" class="px-4 py-2 text-right text-xs font-medium uppercase text-muted-foreground">
                                            Subtotal (DPP)
                                        </td>
                                        <td class="px-4 py-2 text-right font-mono tabular-nums">
                                            {{ formatCurrency(centsToDecimal(subtotalCents), currencyCode) }}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td colspan="4" class="px-4 py-2 text-right text-xs font-medium uppercase text-muted-foreground">
                                            Tax / PPN ({{ selectedPo?.tax_rate ?? '0.00' }}%)
                                        </td>
                                        <td class="px-4 py-2 text-right font-mono tabular-nums">
                                            {{ formatCurrency(centsToDecimal(taxCents), currencyCode) }}
                                        </td>
                                    </tr>
                                    <tr class="border-t">
                                        <td colspan="4" class="px-4 py-3 text-right text-xs font-semibold uppercase">Grand Total</td>
                                        <td class="px-4 py-3 text-right font-mono text-base font-semibold tabular-nums">
                                            {{ formatCurrency(centsToDecimal(grandTotalCents), currencyCode) }}
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </CardContent>
                </Card>

                <div class="flex items-center justify-end gap-3">
                    <Button as-child variant="outline">
                        <Link :href="route('procurement.supplier-invoices.index')">Cancel</Link>
                    </Button>
                    <Button type="submit" :disabled="form.processing || !selectedPo || selectedGrIds.length === 0">Create Draft Invoice</Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
