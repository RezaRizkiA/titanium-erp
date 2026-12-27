<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency, formatPaymentTerms } from '@/lib/formatters';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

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

interface MatchableGoodsReceipt {
    id: number;
    receipt_number: string;
    received_date: string | null;
    supplier_delivery_note: string | null;
    total_quantity: number;
    total_dpp_value: string;
    items: GrItemLine[];
}

interface PurchaseOrderRef {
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
    goods_receipts: MatchableGoodsReceipt[];
}

interface EditableInvoice {
    id: number;
    invoice_number: string;
    supplier_invoice_number: string;
    invoice_date: string;
    due_date: string;
    notes: string;
    selected_gr_ids: number[];
    purchase_order: PurchaseOrderRef;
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
    invoice: EditableInvoice;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Supplier Invoices',
        href: '/procurement/supplier-invoices',
    },
    {
        title: props.invoice.invoice_number,
        href: `/procurement/supplier-invoices/${props.invoice.id}`,
    },
    {
        title: 'Edit Draft',
        href: `/procurement/supplier-invoices/${props.invoice.id}/edit`,
    },
];

const page = usePage<SharedData>();
const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');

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
    supplier_invoice_number: props.invoice.supplier_invoice_number,
    invoice_date: props.invoice.invoice_date,
    due_date: props.invoice.due_date,
    goods_receipt_ids: [...props.invoice.selected_gr_ids],
    notes: props.invoice.notes,
});

const fieldErrors = computed(() => form.errors as Record<string, string | undefined>);
const selectedGrIds = ref<number[]>([...props.invoice.selected_gr_ids]);

const toggleGr = (grId: number): void => {
    if (selectedGrIds.value.includes(grId)) {
        selectedGrIds.value = selectedGrIds.value.filter((id) => id !== grId);
    } else {
        selectedGrIds.value = [...selectedGrIds.value, grId];
    }
};

const aggregatedRows = computed<AggregatedRow[]>(() => {
    const map = new Map<number, AggregatedRow>();

    for (const gr of props.invoice.purchase_order.goods_receipts) {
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
const taxCents = computed(() => computeTaxCents(subtotalCents.value, props.invoice.purchase_order.tax_rate));
const grandTotalCents = computed(() => subtotalCents.value + taxCents.value);

const grErrorMessages = computed(() => {
    return Object.entries(fieldErrors.value)
        .filter(([key, value]) => key.startsWith('goods_receipt_ids') && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
});

const submit = (): void => {
    form.transform((data) => ({
        supplier_invoice_number: data.supplier_invoice_number,
        invoice_date: data.invoice_date,
        due_date: data.due_date,
        goods_receipt_ids: selectedGrIds.value,
        notes: data.notes,
    })).put(route('procurement.supplier-invoices.update', { supplierInvoice: props.invoice.id }));
};
</script>

<template>
    <Head :title="`Edit Supplier Invoice ${invoice.invoice_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">
                    Edit Draft <span class="font-mono">{{ invoice.invoice_number }}</span>
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ invoice.purchase_order.po_number }} — {{ invoice.purchase_order.supplier_name }} ({{ invoice.purchase_order.warehouse_code }})
                    • {{ formatPaymentTerms(invoice.purchase_order.payment_terms_days) }} • Tax / PPN {{ invoice.purchase_order.tax_rate }}%
                </p>
            </div>

            <form class="flex flex-col gap-6" @submit.prevent="submit">
                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Invoice Header</CardTitle>
                        <CardDescription>Update the physical invoice number, dates, or remarks while this invoice remains a draft.</CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                        <div class="grid gap-1.5 md:col-span-2">
                            <Label for="sinv-edit-supplier-number">Supplier Invoice Number</Label>
                            <Input id="sinv-edit-supplier-number" v-model="form.supplier_invoice_number" maxlength="100" required />
                            <InputError :message="fieldErrors.supplier_invoice_number" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="sinv-edit-invoice-date">Invoice Date</Label>
                            <Input id="sinv-edit-invoice-date" v-model="form.invoice_date" type="date" required />
                            <InputError :message="fieldErrors.invoice_date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="sinv-edit-due-date">Due Date</Label>
                            <Input id="sinv-edit-due-date" v-model="form.due_date" type="date" :min="form.invoice_date" required />
                            <InputError :message="fieldErrors.due_date" />
                        </div>

                        <div class="grid gap-1.5 md:col-span-2 lg:col-span-4">
                            <Label for="sinv-edit-notes">Notes (Optional)</Label>
                            <textarea
                                id="sinv-edit-notes"
                                v-model="form.notes"
                                rows="2"
                                maxlength="1000"
                                class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            />
                            <InputError :message="fieldErrors.notes" />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Linked Goods Receipts</CardTitle>
                        <CardDescription>
                            Add or remove posted goods receipts from {{ invoice.purchase_order.po_number }}. Removing a GR releases its claim upon
                            saving.
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4">
                        <ul v-if="grErrorMessages.length > 0" class="list-disc space-y-0.5 pl-5 text-sm text-destructive">
                            <li v-for="(msg, index) in grErrorMessages" :key="index">{{ msg }}</li>
                        </ul>

                        <div class="overflow-x-auto">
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
                                        v-for="gr in invoice.purchase_order.goods_receipts"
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
                        <CardDescription>Computed from selected goods receipts and locked PO DPP unit prices.</CardDescription>
                    </CardHeader>
                    <CardContent class="p-0">
                        <div v-if="aggregatedRows.length === 0" class="px-4 py-8 text-center text-sm text-muted-foreground">
                            Select at least one goods receipt to preview aggregated line items.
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
                                            Tax / PPN ({{ invoice.purchase_order.tax_rate }}%)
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
                        <Link :href="route('procurement.supplier-invoices.show', { supplierInvoice: invoice.id })">Cancel</Link>
                    </Button>
                    <Button type="submit" :disabled="form.processing || selectedGrIds.length === 0">Save Changes</Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
