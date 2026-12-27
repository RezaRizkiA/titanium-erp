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
import { Plus, Trash2 } from 'lucide-vue-next';
import { computed } from 'vue';

interface SupplierOption {
    id: number;
    code: string;
    name: string;
    payment_terms_days: number;
    is_active: boolean;
}

interface WarehouseOption {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface ProductOption {
    id: number;
    sku: string;
    name: string;
    uom_code: string;
    purchase_price: string;
    is_active: boolean;
}

interface PurchaseOrderItemInput {
    product_id: number;
    ordered_qty: number;
    unit_price: string;
    notes: string;
}

interface PurchaseOrderEditable {
    id: number;
    po_number: string;
    supplier_id: number;
    warehouse_id: number;
    order_date: string;
    expected_delivery_date: string;
    payment_terms_days: number;
    tax_rate: string;
    notes: string;
    items: PurchaseOrderItemInput[];
}

const props = defineProps<{
    suppliers: SupplierOption[];
    warehouses: WarehouseOption[];
    products: ProductOption[];
    purchaseOrder: PurchaseOrderEditable;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Purchase Orders',
        href: '/procurement/purchase-orders',
    },
    {
        title: props.purchaseOrder.po_number,
        href: `/procurement/purchase-orders/${props.purchaseOrder.id}`,
    },
    {
        title: 'Edit Draft',
        href: `/procurement/purchase-orders/${props.purchaseOrder.id}/edit`,
    },
];

const page = usePage<SharedData>();
const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');

const form = useForm({
    supplier_id: String(props.purchaseOrder.supplier_id),
    warehouse_id: String(props.purchaseOrder.warehouse_id),
    order_date: props.purchaseOrder.order_date,
    expected_delivery_date: props.purchaseOrder.expected_delivery_date,
    tax_rate: props.purchaseOrder.tax_rate,
    notes: props.purchaseOrder.notes,
    items: props.purchaseOrder.items.map((item) => ({
        product_id: String(item.product_id),
        ordered_qty: item.ordered_qty as number | string,
        unit_price: item.unit_price,
        notes: item.notes,
    })),
});

const fieldErrors = computed(() => form.errors as Record<string, string | undefined>);

const productMap = computed(() => {
    const map: Record<string, ProductOption> = {};
    for (const product of props.products) {
        map[String(product.id)] = product;
    }
    return map;
});

const selectedSupplier = computed(() => {
    return props.suppliers.find((supplier) => String(supplier.id) === String(form.supplier_id)) ?? null;
});

const supplierChanged = computed(() => String(form.supplier_id) !== String(props.purchaseOrder.supplier_id));

const parseToHundredths = (raw: string | number): bigint => {
    const cleaned = String(raw ?? '').trim();
    if (!/^\d+(?:\.\d+)?$/.test(cleaned)) {
        return 0n;
    }

    const [intPart, fracPart = ''] = cleaned.split('.');
    const padded = (fracPart + '000').slice(0, 3);
    let value = BigInt(intPart) * 100n + BigInt(padded.slice(0, 2));
    if (Number(padded[2]) >= 5) {
        value += 1n;
    }
    return value;
};

const centsToDecimal = (cents: bigint): string => {
    const intPart = cents / 100n;
    const fracPart = String(cents % 100n).padStart(2, '0');
    return `${intPart}.${fracPart}`;
};

const lineTotalCents = (item: { ordered_qty: number | string; unit_price: string }): bigint => {
    const qty = Number(item.ordered_qty);
    if (!Number.isInteger(qty) || qty <= 0) {
        return 0n;
    }
    const unitCents = parseToHundredths(item.unit_price);
    if (unitCents <= 0n) {
        return 0n;
    }
    return BigInt(qty) * unitCents;
};

const subtotalCents = computed(() => form.items.reduce((acc, item) => acc + lineTotalCents(item), 0n));

const taxAmountCents = computed(() => {
    const rateBp = parseToHundredths(form.tax_rate);
    if (rateBp <= 0n || subtotalCents.value <= 0n) {
        return 0n;
    }
    const numerator = subtotalCents.value * rateBp;
    let quotient = numerator / 10000n;
    const remainder = numerator % 10000n;
    if (remainder * 2n >= 10000n) {
        quotient += 1n;
    }
    return quotient;
});

const grandTotalCents = computed(() => subtotalCents.value + taxAmountCents.value);

const isProductTakenElsewhere = (productId: number, currentIndex: number): boolean => {
    const target = String(productId);
    return form.items.some((item, index) => index !== currentIndex && String(item.product_id) === target);
};

const handleProductChange = (index: number): void => {
    const item = form.items[index];
    if (!item || !item.product_id) {
        return;
    }

    const product = productMap.value[String(item.product_id)];
    if (product) {
        item.unit_price = product.purchase_price;
    }
};

const addItemRow = (): void => {
    form.items.push({ product_id: '', ordered_qty: 1, unit_price: '', notes: '' });
};

const removeItemRow = (index: number): void => {
    if (form.items.length <= 1) {
        return;
    }
    form.items.splice(index, 1);
};

const submit = (): void => {
    form.transform((data) => ({
        supplier_id: data.supplier_id ? Number(data.supplier_id) : '',
        warehouse_id: data.warehouse_id ? Number(data.warehouse_id) : '',
        order_date: data.order_date,
        expected_delivery_date: data.expected_delivery_date || null,
        tax_rate: data.tax_rate,
        notes: data.notes,
        items: data.items.map((item) => ({
            product_id: item.product_id ? Number(item.product_id) : '',
            ordered_qty: item.ordered_qty === '' ? '' : Number(item.ordered_qty),
            unit_price: item.unit_price,
            notes: item.notes,
        })),
    })).put(route('procurement.purchase-orders.update', { purchaseOrder: props.purchaseOrder.id }));
};
</script>

<template>
    <Head :title="`Edit Draft ${purchaseOrder.po_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Edit Draft {{ purchaseOrder.po_number }}</h1>
                <p class="text-sm text-muted-foreground">
                    Update supplier, warehouse, dates, tax rate, or line items before submitting for manager approval.
                </p>
            </div>

            <form class="flex flex-col gap-6" @submit.prevent="submit">
                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Order Header</CardTitle>
                        <CardDescription>
                            Current payment terms snapshot: {{ formatPaymentTerms(purchaseOrder.payment_terms_days) }}. Changing the supplier
                            refreshes the snapshot from the new supplier.
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                        <div class="grid gap-1.5">
                            <Label for="po-supplier">Supplier</Label>
                            <select
                                id="po-supplier"
                                v-model="form.supplier_id"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                required
                            >
                                <option value="">Select supplier...</option>
                                <option v-for="supplier in suppliers" :key="supplier.id" :value="String(supplier.id)">
                                    {{ supplier.code }} — {{ supplier.name }} ({{ formatPaymentTerms(supplier.payment_terms_days) }}){{
                                        supplier.is_active ? '' : ' (Inactive)'
                                    }}
                                </option>
                            </select>
                            <p v-if="supplierChanged && selectedSupplier" class="text-xs text-amber-600 dark:text-amber-400">
                                Snapshot will update to {{ formatPaymentTerms(selectedSupplier.payment_terms_days) }}.
                            </p>
                            <InputError :message="fieldErrors.supplier_id" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="po-warehouse">Destination Warehouse</Label>
                            <select
                                id="po-warehouse"
                                v-model="form.warehouse_id"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                required
                            >
                                <option value="">Select warehouse...</option>
                                <option v-for="warehouse in warehouses" :key="warehouse.id" :value="String(warehouse.id)">
                                    {{ warehouse.code }} — {{ warehouse.name }}{{ warehouse.is_active ? '' : ' (Inactive)' }}
                                </option>
                            </select>
                            <InputError :message="fieldErrors.warehouse_id" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="po-tax-rate">Tax Rate / PPN (%)</Label>
                            <Input
                                id="po-tax-rate"
                                v-model="form.tax_rate"
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                                required
                                class="text-right tabular-nums"
                            />
                            <InputError :message="fieldErrors.tax_rate" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="po-order-date">Order Date</Label>
                            <Input id="po-order-date" v-model="form.order_date" type="date" required />
                            <InputError :message="fieldErrors.order_date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="po-expected-delivery">Expected Delivery Date (Optional)</Label>
                            <Input id="po-expected-delivery" v-model="form.expected_delivery_date" type="date" :min="form.order_date" />
                            <InputError :message="fieldErrors.expected_delivery_date" />
                        </div>

                        <div class="grid gap-1.5 md:col-span-2 lg:col-span-3">
                            <Label for="po-notes">Notes (Optional)</Label>
                            <textarea
                                id="po-notes"
                                v-model="form.notes"
                                rows="3"
                                maxlength="1000"
                                placeholder="Delivery instructions, quotation reference, or internal notes..."
                                class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            />
                            <InputError :message="fieldErrors.notes" />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <CardTitle class="text-base">Line Items</CardTitle>
                            <CardDescription>
                                Unit prices represent net purchase cost before tax (DPP) and must be greater than zero. Each SKU may appear once.
                            </CardDescription>
                        </div>
                        <Button type="button" variant="outline" size="sm" @click="addItemRow">
                            <Plus class="mr-1.5 h-4 w-4" />
                            Add Item
                        </Button>
                    </CardHeader>
                    <CardContent class="space-y-4">
                        <InputError :message="fieldErrors.items" />

                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                    <tr>
                                        <th class="min-w-[280px] px-3 py-2.5">Product (SKU)</th>
                                        <th class="w-28 px-3 py-2.5 text-right">Qty</th>
                                        <th class="w-40 px-3 py-2.5 text-right">Unit Price (DPP)</th>
                                        <th class="w-40 px-3 py-2.5 text-right">Line Total</th>
                                        <th class="min-w-[180px] px-3 py-2.5">Line Notes</th>
                                        <th class="w-12 px-3 py-2.5 text-right"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr v-for="(item, index) in form.items" :key="index" class="align-top">
                                        <td class="px-3 py-3">
                                            <Label :for="`po-product-${index}`" class="sr-only">Product for row {{ index + 1 }}</Label>
                                            <select
                                                :id="`po-product-${index}`"
                                                v-model="item.product_id"
                                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                                required
                                                @change="handleProductChange(index)"
                                            >
                                                <option value="">Select product...</option>
                                                <option
                                                    v-for="product in products"
                                                    :key="product.id"
                                                    :value="String(product.id)"
                                                    :disabled="isProductTakenElsewhere(product.id, index)"
                                                >
                                                    {{ product.sku }} — {{ product.name }} ({{ product.uom_code }}){{
                                                        product.is_active ? '' : ' (Inactive)'
                                                    }}
                                                </option>
                                            </select>
                                            <InputError :message="fieldErrors[`items.${index}.product_id`]" class="mt-1" />
                                        </td>

                                        <td class="px-3 py-3">
                                            <Label :for="`po-qty-${index}`" class="sr-only">Quantity for row {{ index + 1 }}</Label>
                                            <Input
                                                :id="`po-qty-${index}`"
                                                v-model="item.ordered_qty"
                                                type="number"
                                                min="1"
                                                step="1"
                                                required
                                                class="text-right tabular-nums"
                                            />
                                            <InputError :message="fieldErrors[`items.${index}.ordered_qty`]" class="mt-1" />
                                        </td>

                                        <td class="px-3 py-3">
                                            <Label :for="`po-price-${index}`" class="sr-only">Unit price for row {{ index + 1 }}</Label>
                                            <Input
                                                :id="`po-price-${index}`"
                                                v-model="item.unit_price"
                                                type="number"
                                                min="0.01"
                                                step="0.01"
                                                required
                                                placeholder="0.00"
                                                class="text-right tabular-nums"
                                            />
                                            <InputError :message="fieldErrors[`items.${index}.unit_price`]" class="mt-1" />
                                        </td>

                                        <td class="whitespace-nowrap px-3 py-5 text-right font-mono font-medium tabular-nums">
                                            {{ formatCurrency(centsToDecimal(lineTotalCents(item)), currencyCode) }}
                                        </td>

                                        <td class="px-3 py-3">
                                            <Label :for="`po-notes-${index}`" class="sr-only">Line notes for row {{ index + 1 }}</Label>
                                            <Input :id="`po-notes-${index}`" v-model="item.notes" maxlength="255" placeholder="Optional note..." />
                                            <InputError :message="fieldErrors[`items.${index}.notes`]" class="mt-1" />
                                        </td>

                                        <td class="px-3 py-3 text-right">
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                :disabled="form.items.length <= 1"
                                                :aria-label="`Remove row ${index + 1}`"
                                                @click="removeItemRow(index)"
                                            >
                                                <Trash2 class="h-4 w-4 text-muted-foreground" />
                                            </Button>
                                        </td>
                                    </tr>
                                </tbody>
                                <tfoot class="border-t bg-muted/20 text-sm">
                                    <tr>
                                        <td colspan="3" class="px-3 py-2 text-right text-xs font-medium uppercase text-muted-foreground">
                                            Subtotal (DPP)
                                        </td>
                                        <td class="px-3 py-2 text-right font-mono tabular-nums">
                                            {{ formatCurrency(centsToDecimal(subtotalCents), currencyCode) }}
                                        </td>
                                        <td colspan="2" />
                                    </tr>
                                    <tr>
                                        <td colspan="3" class="px-3 py-2 text-right text-xs font-medium uppercase text-muted-foreground">
                                            Tax / PPN ({{ form.tax_rate || '0' }}%)
                                        </td>
                                        <td class="px-3 py-2 text-right font-mono tabular-nums">
                                            {{ formatCurrency(centsToDecimal(taxAmountCents), currencyCode) }}
                                        </td>
                                        <td colspan="2" />
                                    </tr>
                                    <tr class="border-t">
                                        <td colspan="3" class="px-3 py-3 text-right text-xs font-semibold uppercase">Estimated Grand Total</td>
                                        <td class="px-3 py-3 text-right font-mono text-base font-semibold tabular-nums">
                                            {{ formatCurrency(centsToDecimal(grandTotalCents), currencyCode) }}
                                        </td>
                                        <td colspan="2" />
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </CardContent>
                </Card>

                <div class="flex items-center justify-end gap-3">
                    <Button as-child variant="outline">
                        <Link :href="route('procurement.purchase-orders.show', { purchaseOrder: purchaseOrder.id })">Cancel</Link>
                    </Button>
                    <Button type="submit" :disabled="form.processing">Save Changes</Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
