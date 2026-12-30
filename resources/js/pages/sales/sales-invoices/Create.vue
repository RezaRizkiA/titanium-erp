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

interface DoItemLine {
    sales_order_item_id: number;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    quantity: number;
    unit_price: string;
    cogs_total: string | null;
}

interface UnbilledDeliveryOrder {
    id: number;
    delivery_number: string;
    delivery_date: string | null;
    recipient_name: string | null;
    vehicle_number: string | null;
    total_quantity: number;
    total_dpp_value: string;
    total_cogs: string | null;
    items: DoItemLine[];
}

interface BillableSalesOrder {
    id: number;
    so_number: string;
    customer_po_number: string | null;
    status: string;
    status_label: string;
    customer_id: number;
    customer_code: string;
    customer_name: string;
    customer_is_active: boolean;
    warehouse_code: string;
    warehouse_name: string;
    payment_terms_days: number;
    tax_rate: string;
    delivery_orders: UnbilledDeliveryOrder[];
}

interface AggregatedRow {
    sales_order_item_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    quantity: number;
    unit_price: string;
    line_total_cents: bigint;
    cogs_total_cents: bigint;
}

const props = defineProps<{
    canViewMargin: boolean;
    salesOrders: BillableSalesOrder[];
    selectedSalesOrderId: number | null;
    defaultInvoiceDate: string;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Sales Invoices',
        href: '/sales/sales-invoices',
    },
    {
        title: 'New Sales Invoice',
        href: '/sales/sales-invoices/create',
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
    const negative = cents < 0n;
    const abs = negative ? -cents : cents;
    const intPart = abs / 100n;
    const fracPart = String(abs % 100n).padStart(2, '0');
    return `${negative ? '-' : ''}${intPart}.${fracPart}`;
};

const computeTaxCents = (subtotalCents: bigint, taxRate: string): bigint => {
    const basisPoints = parseToHundredths(taxRate);
    const numerator = subtotalCents * basisPoints;
    const quotient = numerator / 10000n;
    const remainder = numerator % 10000n;
    return remainder * 2n >= 10000n ? quotient + 1n : quotient;
};

const form = useForm({
    sales_order_id: props.selectedSalesOrderId ? String(props.selectedSalesOrderId) : '',
    invoice_date: props.defaultInvoiceDate,
    due_date: props.defaultInvoiceDate,
    delivery_order_ids: [] as number[],
    notes: '',
});

const fieldErrors = computed(() => form.errors as Record<string, string | undefined>);
const dueDateManuallyEdited = ref(false);
const selectedDoIds = ref<number[]>([]);

const selectedSalesOrder = computed<BillableSalesOrder | null>(() => {
    const id = Number(form.sales_order_id);
    if (!id) {
        return null;
    }
    return props.salesOrders.find((so) => so.id === id) ?? null;
});

const isCod = computed(() => (selectedSalesOrder.value?.payment_terms_days ?? 0) === 0);

const syncDefaultDueDate = (): void => {
    if (!selectedSalesOrder.value) {
        return;
    }

    if (isCod.value) {
        form.due_date = form.invoice_date;
        dueDateManuallyEdited.value = false;
        return;
    }

    if (!dueDateManuallyEdited.value) {
        form.due_date = addDaysToIsoDate(form.invoice_date, selectedSalesOrder.value.payment_terms_days);
    }
};

watch(
    () => form.sales_order_id,
    () => {
        selectedDoIds.value = [];
        form.delivery_order_ids = [];
        dueDateManuallyEdited.value = false;
        syncDefaultDueDate();
    },
    { immediate: true },
);

watch(
    () => form.invoice_date,
    () => {
        syncDefaultDueDate();
    },
);

const toggleDo = (doId: number): void => {
    const index = selectedDoIds.value.indexOf(doId);
    if (index === -1) {
        selectedDoIds.value = [...selectedDoIds.value, doId];
    } else {
        selectedDoIds.value = selectedDoIds.value.filter((id) => id !== doId);
    }
};

const selectAllDos = (): void => {
    if (!selectedSalesOrder.value) {
        return;
    }
    selectedDoIds.value = selectedSalesOrder.value.delivery_orders.map((d) => d.id);
};

const clearAllDos = (): void => {
    selectedDoIds.value = [];
};

const aggregatedRows = computed<AggregatedRow[]>(() => {
    const so = selectedSalesOrder.value;
    if (!so || selectedDoIds.value.length === 0) {
        return [];
    }

    const bySoItem = new Map<number, AggregatedRow>();

    for (const doRow of so.delivery_orders) {
        if (!selectedDoIds.value.includes(doRow.id)) {
            continue;
        }

        for (const item of doRow.items) {
            const existing = bySoItem.get(item.sales_order_item_id);
            const itemCogsCents = props.canViewMargin && item.cogs_total !== null ? parseToHundredths(item.cogs_total) : 0n;

            if (existing) {
                existing.quantity += item.quantity;
                existing.line_total_cents = BigInt(existing.quantity) * parseToHundredths(existing.unit_price);
                existing.cogs_total_cents += itemCogsCents;
            } else {
                bySoItem.set(item.sales_order_item_id, {
                    sales_order_item_id: item.sales_order_item_id,
                    sku: item.sku,
                    product_name: item.product_name,
                    product_is_active: item.product_is_active,
                    uom_code: item.uom_code,
                    quantity: item.quantity,
                    unit_price: item.unit_price,
                    line_total_cents: BigInt(item.quantity) * parseToHundredths(item.unit_price),
                    cogs_total_cents: itemCogsCents,
                });
            }
        }
    }

    return Array.from(bySoItem.values());
});

const subtotalCents = computed(() => aggregatedRows.value.reduce((sum, row) => sum + row.line_total_cents, 0n));
const taxCents = computed(() => (selectedSalesOrder.value ? computeTaxCents(subtotalCents.value, selectedSalesOrder.value.tax_rate) : 0n));
const grandTotalCents = computed(() => subtotalCents.value + taxCents.value);
const totalCogsCents = computed(() => aggregatedRows.value.reduce((sum, row) => sum + row.cogs_total_cents, 0n));
const grossProfitCents = computed(() => subtotalCents.value - totalCogsCents.value);

const idempotency = useIdempotencyKey();

const submit = (): void => {
    form.delivery_order_ids = [...selectedDoIds.value];
    if (isCod.value) {
        form.due_date = form.invoice_date;
    }

    form.post(route('sales.sales-invoices.store'), {
        preserveScroll: true,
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
    <Head title="New Sales Invoice" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">New Sales Invoice</h1>
                    <p class="text-sm text-muted-foreground">
                        Link one or more unbilled posted delivery orders from a sales order. Unit prices are locked to the sales order.
                    </p>
                </div>
                <Button as-child variant="outline">
                    <Link :href="route('sales.sales-invoices.index')">Cancel</Link>
                </Button>
            </div>

            <form class="space-y-6" @submit.prevent="submit">
                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Invoice Header</CardTitle>
                        <CardDescription>Select a billable sales order (including closed short orders with unbilled posted DOs).</CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                        <div class="grid gap-1.5 md:col-span-2">
                            <Label for="si-so">Sales Order</Label>
                            <select
                                id="si-so"
                                v-model="form.sales_order_id"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                required
                            >
                                <option value="">Select billable sales order...</option>
                                <option v-for="so in salesOrders" :key="so.id" :value="String(so.id)">
                                    {{ so.so_number }} — {{ so.customer_name }} ({{ so.delivery_orders.length }} unbilled DO{{
                                        so.delivery_orders.length === 1 ? '' : 's'
                                    }}){{ so.status === 'closed' ? ' [Closed Short]' : '' }}
                                </option>
                            </select>
                            <InputError :message="fieldErrors.sales_order_id" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="si-invoice-date">Invoice Date</Label>
                            <Input id="si-invoice-date" v-model="form.invoice_date" type="date" required />
                            <InputError :message="fieldErrors.invoice_date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="si-due-date">
                                Due Date
                                <span v-if="isCod && selectedSalesOrder" class="ml-1 text-xs font-normal text-amber-600 dark:text-amber-400">
                                    (Locked for COD)
                                </span>
                            </Label>
                            <Input
                                id="si-due-date"
                                v-model="form.due_date"
                                type="date"
                                :min="form.invoice_date"
                                :disabled="isCod && !!selectedSalesOrder"
                                required
                                @input="dueDateManuallyEdited = true"
                            />
                            <InputError :message="fieldErrors.due_date" />
                        </div>

                        <div
                            v-if="selectedSalesOrder"
                            class="grid gap-3 rounded-lg border bg-muted/30 p-3 text-xs md:col-span-2 lg:col-span-4 lg:grid-cols-4"
                        >
                            <div>
                                <div class="font-medium uppercase tracking-wider text-muted-foreground">Customer</div>
                                <div class="mt-0.5 font-medium">
                                    {{ selectedSalesOrder.customer_code }} — {{ selectedSalesOrder.customer_name }}
                                    <span v-if="!selectedSalesOrder.customer_is_active" class="ml-1 text-muted-foreground">(Inactive)</span>
                                </div>
                            </div>
                            <div>
                                <div class="font-medium uppercase tracking-wider text-muted-foreground">Warehouse / Customer PO</div>
                                <div class="mt-0.5 font-mono">
                                    {{ selectedSalesOrder.warehouse_code }}
                                    <span v-if="selectedSalesOrder.customer_po_number"> • PO: {{ selectedSalesOrder.customer_po_number }}</span>
                                </div>
                            </div>
                            <div>
                                <div class="font-medium uppercase tracking-wider text-muted-foreground">Payment Terms</div>
                                <div class="mt-0.5 font-medium">{{ formatPaymentTerms(selectedSalesOrder.payment_terms_days) }}</div>
                            </div>
                            <div>
                                <div class="font-medium uppercase tracking-wider text-muted-foreground">Tax Rate (PPN)</div>
                                <div class="mt-0.5 font-mono font-medium">{{ selectedSalesOrder.tax_rate }}%</div>
                            </div>
                        </div>

                        <div class="grid gap-1.5 md:col-span-2 lg:col-span-4">
                            <Label for="si-notes">Notes (Optional)</Label>
                            <textarea
                                id="si-notes"
                                v-model="form.notes"
                                rows="2"
                                maxlength="1000"
                                class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                placeholder="Optional billing notes or instructions..."
                            />
                            <InputError :message="fieldErrors.notes" />
                        </div>
                    </CardContent>
                </Card>

                <Card v-if="selectedSalesOrder">
                    <CardHeader class="flex flex-row items-center justify-between gap-4 space-y-0">
                        <div>
                            <CardTitle class="text-base">Select Posted Delivery Orders</CardTitle>
                            <CardDescription>Choose one or more unbilled posted delivery orders to aggregate into this invoice.</CardDescription>
                        </div>
                        <div class="flex items-center gap-2">
                            <Button type="button" variant="outline" size="sm" @click="selectAllDos">Select All</Button>
                            <Button type="button" variant="ghost" size="sm" @click="clearAllDos">Clear</Button>
                        </div>
                    </CardHeader>
                    <CardContent class="p-0">
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                    <tr>
                                        <th class="w-12 px-4 py-3">Link</th>
                                        <th class="px-4 py-3">DO #</th>
                                        <th class="px-4 py-3">Delivery Date</th>
                                        <th class="px-4 py-3">Recipient / Vehicle</th>
                                        <th class="px-4 py-3 text-right">Qty</th>
                                        <th class="px-4 py-3 text-right">DPP Value</th>
                                        <th v-if="canViewMargin" class="px-4 py-3 text-right">COGS</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr
                                        v-for="doRow in selectedSalesOrder.delivery_orders"
                                        :key="doRow.id"
                                        class="cursor-pointer hover:bg-muted/20"
                                        @click="toggleDo(doRow.id)"
                                    >
                                        <td class="px-4 py-3" @click.stop>
                                            <input
                                                type="checkbox"
                                                :checked="selectedDoIds.includes(doRow.id)"
                                                class="h-4 w-4 rounded border-input accent-primary"
                                                @change="toggleDo(doRow.id)"
                                            />
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 font-mono text-xs font-medium">
                                            {{ doRow.delivery_number }}
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ doRow.delivery_date || '—' }}</td>
                                        <td class="px-4 py-3 text-xs">
                                            <div>{{ doRow.recipient_name || '—' }}</div>
                                            <div v-if="doRow.vehicle_number" class="font-mono text-[11px] text-muted-foreground">
                                                {{ doRow.vehicle_number }}
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">{{ doRow.total_quantity }}</td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums">
                                            {{ formatCurrency(doRow.total_dpp_value, currencyCode) }}
                                        </td>
                                        <td v-if="canViewMargin" class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">
                                            {{ doRow.total_cogs !== null ? formatCurrency(doRow.total_cogs, currencyCode) : '—' }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div v-if="fieldErrors.delivery_order_ids" class="border-t px-4 py-3">
                            <InputError :message="fieldErrors.delivery_order_ids" />
                        </div>
                    </CardContent>
                </Card>

                <Card v-if="aggregatedRows.length > 0 && selectedSalesOrder">
                    <CardHeader>
                        <CardTitle class="text-base">Aggregated Line Items Preview</CardTitle>
                        <CardDescription>Server recalculates exact totals and COGS on save.</CardDescription>
                    </CardHeader>
                    <CardContent class="p-0">
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                    <tr>
                                        <th class="px-4 py-3">SKU &amp; Product</th>
                                        <th class="px-4 py-3">UoM</th>
                                        <th class="px-4 py-3 text-right">Qty</th>
                                        <th class="px-4 py-3 text-right">Locked Unit Price</th>
                                        <th class="px-4 py-3 text-right">Line Total (DPP)</th>
                                        <th v-if="canViewMargin" class="px-4 py-3 text-right">COGS Total</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr v-for="row in aggregatedRows" :key="row.sales_order_item_id">
                                        <td class="px-4 py-3">
                                            <div class="font-mono text-xs font-medium">{{ row.sku }}</div>
                                            <div>{{ row.product_name }}</div>
                                        </td>
                                        <td class="px-4 py-3 font-mono text-xs">{{ row.uom_code }}</td>
                                        <td class="px-4 py-3 text-right font-mono tabular-nums">{{ row.quantity }}</td>
                                        <td class="px-4 py-3 text-right font-mono tabular-nums">
                                            {{ formatCurrency(row.unit_price, currencyCode) }}
                                        </td>
                                        <td class="px-4 py-3 text-right font-mono font-medium tabular-nums">
                                            {{ formatCurrency(centsToDecimal(row.line_total_cents), currencyCode) }}
                                        </td>
                                        <td v-if="canViewMargin" class="px-4 py-3 text-right font-mono tabular-nums">
                                            {{ formatCurrency(centsToDecimal(row.cogs_total_cents), currencyCode) }}
                                        </td>
                                    </tr>
                                </tbody>
                                <tfoot class="border-t bg-muted/20 text-sm">
                                    <tr>
                                        <td :colspan="4" class="px-4 py-2 text-right text-muted-foreground">Subtotal (DPP)</td>
                                        <td class="px-4 py-2 text-right font-mono font-medium tabular-nums">
                                            {{ formatCurrency(centsToDecimal(subtotalCents), currencyCode) }}
                                        </td>
                                        <td v-if="canViewMargin" class="px-4 py-2 text-right font-mono tabular-nums text-muted-foreground">
                                            {{ formatCurrency(centsToDecimal(totalCogsCents), currencyCode) }}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td :colspan="4" class="px-4 py-2 text-right text-muted-foreground">
                                            Tax (PPN {{ selectedSalesOrder.tax_rate }}%)
                                        </td>
                                        <td class="px-4 py-2 text-right font-mono tabular-nums">
                                            {{ formatCurrency(centsToDecimal(taxCents), currencyCode) }}
                                        </td>
                                        <td v-if="canViewMargin" class="px-4 py-2 text-right text-xs text-muted-foreground">Gross Profit (DPP)</td>
                                    </tr>
                                    <tr>
                                        <td :colspan="4" class="px-4 py-3 text-right text-xs font-semibold uppercase">Grand Total</td>
                                        <td class="px-4 py-3 text-right font-mono text-base font-bold tabular-nums">
                                            {{ formatCurrency(centsToDecimal(grandTotalCents), currencyCode) }}
                                        </td>
                                        <td
                                            v-if="canViewMargin"
                                            :class="[
                                                'px-4 py-3 text-right font-mono font-semibold tabular-nums',
                                                grossProfitCents < 0n ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-700 dark:text-emerald-400',
                                            ]"
                                        >
                                            {{ formatCurrency(centsToDecimal(grossProfitCents), currencyCode) }}
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </CardContent>
                </Card>

                <div class="flex items-center justify-end gap-3">
                    <Button as-child variant="outline">
                        <Link :href="route('sales.sales-invoices.index')">Cancel</Link>
                    </Button>
                    <Button type="submit" :disabled="form.processing || !selectedSalesOrder || selectedDoIds.length === 0">
                        {{ form.processing ? 'Saving...' : 'Save Draft Invoice' }}
                    </Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
