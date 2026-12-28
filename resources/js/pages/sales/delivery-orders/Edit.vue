<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { AlertTriangle } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface EditableLine {
    sales_order_item_id: number;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    ordered_qty: number;
    delivered_qty: number;
    remaining_qty: number;
    qty_on_hand: number;
    selected: boolean;
    quantity: number | string;
    notes: string;
}

interface EditableDeliveryOrder {
    id: number;
    delivery_number: string;
    so_number: string;
    customer_po_number: string;
    customer_name: string;
    warehouse_code: string;
    warehouse_name: string;
    delivery_date: string;
    recipient_name: string;
    shipping_address: string;
    vehicle_number: string;
    notes: string;
    lines: EditableLine[];
}

const props = defineProps<{
    deliveryOrder: EditableDeliveryOrder;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Delivery Orders',
        href: '/sales/delivery-orders',
    },
    {
        title: props.deliveryOrder.delivery_number,
        href: `/sales/delivery-orders/${props.deliveryOrder.id}`,
    },
    {
        title: 'Edit Draft',
        href: `/sales/delivery-orders/${props.deliveryOrder.id}/edit`,
    },
];

const rows = ref<EditableLine[]>(props.deliveryOrder.lines.map((line) => ({ ...line })));

const form = useForm({
    delivery_date: props.deliveryOrder.delivery_date,
    recipient_name: props.deliveryOrder.recipient_name,
    shipping_address: props.deliveryOrder.shipping_address,
    vehicle_number: props.deliveryOrder.vehicle_number,
    notes: props.deliveryOrder.notes,
    items: [] as Array<{ sales_order_item_id: number; quantity: number | string; notes: string }>,
});

const fieldErrors = computed(() => form.errors as Record<string, string | undefined>);

const isExceedingStock = (row: EditableLine): boolean => {
    if (!row.selected) {
        return false;
    }
    const qty = Number(row.quantity);
    return Number.isInteger(qty) && qty > row.qty_on_hand;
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

const selectedItemErrors = computed(() => {
    return Object.entries(fieldErrors.value)
        .filter(([key, value]) => key.startsWith('items.') && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
});

const submit = (): void => {
    form.transform((data) => ({
        delivery_date: data.delivery_date,
        recipient_name: data.recipient_name,
        shipping_address: data.shipping_address,
        vehicle_number: data.vehicle_number,
        notes: data.notes,
        items: rows.value
            .filter((row) => row.selected)
            .map((row) => ({
                sales_order_item_id: row.sales_order_item_id,
                quantity: row.quantity === '' ? '' : Number(row.quantity),
                notes: row.notes,
            })),
    })).put(route('sales.delivery-orders.update', { deliveryOrder: props.deliveryOrder.id }));
};
</script>

<template>
    <Head :title="`Edit Draft ${deliveryOrder.delivery_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Edit Draft {{ deliveryOrder.delivery_number }}</h1>
                <p class="text-sm text-muted-foreground">
                    Update dispatch details or quantities for
                    <span class="font-mono font-medium">{{ deliveryOrder.so_number }}</span> ({{ deliveryOrder.customer_name }})
                    <span v-if="deliveryOrder.customer_po_number" class="font-mono"> • PO: {{ deliveryOrder.customer_po_number }}</span> at
                    <span class="font-mono font-medium">{{ deliveryOrder.warehouse_code }}</span
                    >.
                </p>
            </div>

            <form class="flex flex-col gap-6" @submit.prevent="submit">
                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Delivery Header</CardTitle>
                        <CardDescription>Parent sales order and warehouse are locked from draft creation.</CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-4 md:grid-cols-3">
                        <div class="grid gap-1.5">
                            <Label for="do-edit-delivery-date">Delivery Date</Label>
                            <Input id="do-edit-delivery-date" v-model="form.delivery_date" type="date" required />
                            <InputError :message="fieldErrors.delivery_date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="do-edit-recipient">Recipient Name (Optional)</Label>
                            <Input id="do-edit-recipient" v-model="form.recipient_name" maxlength="150" placeholder="e.g. Andi Receiving" />
                            <InputError :message="fieldErrors.recipient_name" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="do-edit-vehicle">Vehicle Number (Optional)</Label>
                            <Input id="do-edit-vehicle" v-model="form.vehicle_number" maxlength="50" placeholder="e.g. B 1234 XYZ" />
                            <InputError :message="fieldErrors.vehicle_number" />
                        </div>

                        <div class="grid gap-1.5 md:col-span-3">
                            <Label for="do-edit-shipping-address">Shipping Address (Optional)</Label>
                            <textarea
                                id="do-edit-shipping-address"
                                v-model="form.shipping_address"
                                rows="2"
                                maxlength="1000"
                                placeholder="Delivery destination address..."
                                class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            />
                            <InputError :message="fieldErrors.shipping_address" />
                        </div>

                        <div class="grid gap-1.5 md:col-span-3">
                            <Label for="do-edit-notes">Notes (Optional)</Label>
                            <textarea
                                id="do-edit-notes"
                                v-model="form.notes"
                                rows="3"
                                maxlength="1000"
                                placeholder="Driver instructions, packing list notes, or dock schedule..."
                                class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            />
                            <InputError :message="fieldErrors.notes" />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Items to Deliver</CardTitle>
                        <CardDescription>
                            Outbound unit cost (COGS) is snapshotted automatically from the warehouse moving average cost on posting.
                        </CardDescription>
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
                                        <th class="px-3 py-2.5 text-right">On-Hand</th>
                                        <th class="px-3 py-2.5 text-right">Ordered</th>
                                        <th class="px-3 py-2.5 text-right">Delivered</th>
                                        <th class="px-3 py-2.5 text-right">Remaining</th>
                                        <th class="w-32 px-3 py-2.5 text-right">Deliver Qty</th>
                                        <th class="min-w-[200px] px-3 py-2.5">Line Notes</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr v-for="row in rows" :key="row.sales_order_item_id" :class="['align-top', !row.selected ? 'opacity-50' : '']">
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
                                            <div
                                                v-if="isExceedingStock(row)"
                                                class="mt-1 inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                                            >
                                                <AlertTriangle class="h-3 w-3" />
                                                Exceeds current stock ({{ row.qty_on_hand }} on hand)
                                            </div>
                                        </td>
                                        <td class="px-3 py-4 text-right font-mono tabular-nums text-muted-foreground">{{ row.qty_on_hand }}</td>
                                        <td class="px-3 py-4 text-right font-mono tabular-nums">{{ row.ordered_qty }}</td>
                                        <td class="px-3 py-4 text-right font-mono tabular-nums text-muted-foreground">{{ row.delivered_qty }}</td>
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
                                                :aria-label="`Delivery quantity for ${row.sku}`"
                                                class="text-right tabular-nums"
                                            />
                                        </td>
                                        <td class="px-3 py-3">
                                            <Input v-model="row.notes" maxlength="255" :disabled="!row.selected" placeholder="Optional note..." />
                                        </td>
                                    </tr>
                                </tbody>
                                <tfoot class="border-t bg-muted/20 text-sm">
                                    <tr>
                                        <td colspan="6" class="px-3 py-3 text-right text-xs font-semibold uppercase">Selected Total Qty</td>
                                        <td class="px-3 py-3 text-right font-mono text-base font-semibold tabular-nums">{{ totalQty }}</td>
                                        <td />
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </CardContent>
                </Card>

                <div class="flex items-center justify-end gap-3">
                    <Button as-child variant="outline">
                        <Link :href="route('sales.delivery-orders.show', { deliveryOrder: deliveryOrder.id })">Cancel</Link>
                    </Button>
                    <Button type="submit" :disabled="form.processing || selectedRowsCount === 0">Save Changes</Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
