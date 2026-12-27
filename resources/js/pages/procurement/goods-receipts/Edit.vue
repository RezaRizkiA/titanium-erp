<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency } from '@/lib/formatters';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface EditableLine {
    purchase_order_item_id: number;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    ordered_qty: number;
    received_qty: number;
    remaining_qty: number;
    unit_price: string;
    selected: boolean;
    quantity: number | string;
    notes: string;
}

interface EditableGoodsReceipt {
    id: number;
    receipt_number: string;
    po_number: string;
    supplier_name: string;
    warehouse_code: string;
    warehouse_name: string;
    received_date: string;
    supplier_delivery_note: string;
    notes: string;
    lines: EditableLine[];
}

const props = defineProps<{
    goodsReceipt: EditableGoodsReceipt;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Goods Receipts',
        href: '/procurement/goods-receipts',
    },
    {
        title: props.goodsReceipt.receipt_number,
        href: `/procurement/goods-receipts/${props.goodsReceipt.id}`,
    },
    {
        title: 'Edit Draft',
        href: `/procurement/goods-receipts/${props.goodsReceipt.id}/edit`,
    },
];

const page = usePage<SharedData>();
const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');

const rows = ref<EditableLine[]>(props.goodsReceipt.lines.map((line) => ({ ...line })));

const form = useForm({
    received_date: props.goodsReceipt.received_date,
    supplier_delivery_note: props.goodsReceipt.supplier_delivery_note,
    notes: props.goodsReceipt.notes,
    items: [] as Array<{ purchase_order_item_id: number; quantity: number | string; notes: string }>,
});

const fieldErrors = computed(() => form.errors as Record<string, string | undefined>);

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

const rowLineTotalCents = (row: EditableLine): bigint => {
    if (!row.selected) {
        return 0n;
    }
    const qty = Number(row.quantity);
    if (!Number.isInteger(qty) || qty <= 0) {
        return 0n;
    }
    return BigInt(qty) * parseToHundredths(row.unit_price);
};

const selectedRowsCount = computed(() => rows.value.filter((row) => row.selected).length);

const totalQty = computed(() =>
    rows.value.reduce((acc, row) => {
        if (!row.selected) {
            return acc;
        }
        const qty = Number(row.quantity);
        return acc + (Number.isInteger(qty) && qty > 0 ? qty : 0);
    }, 0),
);

const totalDppCents = computed(() => rows.value.reduce((acc, row) => acc + rowLineTotalCents(row), 0n));

const selectedItemErrors = computed(() => {
    return Object.entries(fieldErrors.value)
        .filter(([key, value]) => key.startsWith('items.') && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
});

const submit = (): void => {
    form.transform((data) => ({
        received_date: data.received_date,
        supplier_delivery_note: data.supplier_delivery_note,
        notes: data.notes,
        items: rows.value
            .filter((row) => row.selected)
            .map((row) => ({
                purchase_order_item_id: row.purchase_order_item_id,
                quantity: row.quantity === '' ? '' : Number(row.quantity),
                notes: row.notes,
            })),
    })).put(route('procurement.goods-receipts.update', { goodsReceipt: props.goodsReceipt.id }));
};
</script>

<template>
    <Head :title="`Edit Draft ${goodsReceipt.receipt_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Edit Draft {{ goodsReceipt.receipt_number }}</h1>
                <p class="text-sm text-muted-foreground">
                    Update delivery date, supplier delivery note, or received quantities for
                    <span class="font-mono font-medium">{{ goodsReceipt.po_number }}</span> ({{ goodsReceipt.supplier_name }}) at
                    <span class="font-mono font-medium">{{ goodsReceipt.warehouse_code }}</span
                    >.
                </p>
            </div>

            <form class="flex flex-col gap-6" @submit.prevent="submit">
                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Receipt Header</CardTitle>
                        <CardDescription>Parent purchase order and warehouse are locked from draft creation.</CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-4 md:grid-cols-2">
                        <div class="grid gap-1.5">
                            <Label for="gr-edit-received-date">Received Date</Label>
                            <Input id="gr-edit-received-date" v-model="form.received_date" type="date" required />
                            <InputError :message="fieldErrors.received_date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="gr-edit-delivery-note">Supplier Delivery Note (Optional)</Label>
                            <Input id="gr-edit-delivery-note" v-model="form.supplier_delivery_note" maxlength="100" placeholder="e.g. SJ-2026-0042" />
                            <InputError :message="fieldErrors.supplier_delivery_note" />
                        </div>

                        <div class="grid gap-1.5 md:col-span-2">
                            <Label for="gr-edit-notes">Notes (Optional)</Label>
                            <textarea
                                id="gr-edit-notes"
                                v-model="form.notes"
                                rows="3"
                                maxlength="1000"
                                placeholder="Inspection remarks, package condition, or receiving notes..."
                                class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            />
                            <InputError :message="fieldErrors.notes" />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Items to Receive</CardTitle>
                        <CardDescription>Unit costs are locked to the purchase order DPP price (excluding tax).</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4">
                        <InputError :message="fieldErrors.items" />
                        <ul v-if="selectedItemErrors.length > 0" class="list-disc space-y-0.5 pl-5 text-sm text-destructive">
                            <li v-for="(msg, index) in selectedItemErrors" :key="index">{{ msg }}</li>
                        </ul>

                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                    <tr>
                                        <th class="w-12 px-3 py-2.5 text-center">Incl.</th>
                                        <th class="min-w-[220px] px-3 py-2.5">SKU &amp; Product</th>
                                        <th class="px-3 py-2.5 text-right">Ordered</th>
                                        <th class="px-3 py-2.5 text-right">Received</th>
                                        <th class="px-3 py-2.5 text-right">Remaining</th>
                                        <th class="w-32 px-3 py-2.5 text-right">Receive Qty</th>
                                        <th class="w-40 px-3 py-2.5 text-right">Unit Cost (DPP)</th>
                                        <th class="w-40 px-3 py-2.5 text-right">Line Value</th>
                                        <th class="min-w-[180px] px-3 py-2.5">Line Notes</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr
                                        v-for="row in rows"
                                        :key="row.purchase_order_item_id"
                                        :class="['align-top', !row.selected ? 'opacity-50' : '']"
                                    >
                                        <td class="px-3 py-4 text-center">
                                            <input
                                                v-model="row.selected"
                                                type="checkbox"
                                                :aria-label="`Include ${row.sku}`"
                                                class="h-4 w-4 rounded border-input text-primary focus:ring-ring"
                                            />
                                        </td>
                                        <td class="px-3 py-3">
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
                                            <div class="text-xs text-muted-foreground">UoM: {{ row.uom_code }}</div>
                                        </td>
                                        <td class="px-3 py-4 text-right font-mono tabular-nums">{{ row.ordered_qty }}</td>
                                        <td class="px-3 py-4 text-right font-mono tabular-nums text-muted-foreground">{{ row.received_qty }}</td>
                                        <td class="px-3 py-4 text-right font-mono font-semibold tabular-nums">{{ row.remaining_qty }}</td>
                                        <td class="px-3 py-3">
                                            <Input
                                                v-model="row.quantity"
                                                type="number"
                                                min="1"
                                                :max="row.remaining_qty"
                                                step="1"
                                                :disabled="!row.selected"
                                                :required="row.selected"
                                                :aria-label="`Receive quantity for ${row.sku}`"
                                                class="text-right tabular-nums"
                                            />
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-4 text-right font-mono tabular-nums text-muted-foreground">
                                            {{ formatCurrency(row.unit_price, currencyCode) }}
                                            <div class="text-[10px] uppercase tracking-wider">Locked PO DPP</div>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-4 text-right font-mono font-medium tabular-nums">
                                            {{ formatCurrency(centsToDecimal(rowLineTotalCents(row)), currencyCode) }}
                                        </td>
                                        <td class="px-3 py-3">
                                            <Input v-model="row.notes" maxlength="255" :disabled="!row.selected" placeholder="Optional note..." />
                                        </td>
                                    </tr>
                                </tbody>
                                <tfoot class="border-t bg-muted/20 text-sm">
                                    <tr>
                                        <td colspan="5" class="px-3 py-3 text-right text-xs font-semibold uppercase">Selected Totals</td>
                                        <td class="px-3 py-3 text-right font-mono font-semibold tabular-nums">{{ totalQty }}</td>
                                        <td class="px-3 py-3 text-right text-xs uppercase text-muted-foreground">DPP Value</td>
                                        <td class="px-3 py-3 text-right font-mono text-base font-semibold tabular-nums">
                                            {{ formatCurrency(centsToDecimal(totalDppCents), currencyCode) }}
                                        </td>
                                        <td />
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </CardContent>
                </Card>

                <div class="flex items-center justify-end gap-3">
                    <Button as-child variant="outline">
                        <Link :href="route('procurement.goods-receipts.show', { goodsReceipt: goodsReceipt.id })">Cancel</Link>
                    </Button>
                    <Button type="submit" :disabled="form.processing || selectedRowsCount === 0">Save Changes</Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
