<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { hasFlashError, useIdempotencyKey } from '@/composables/useIdempotencyKey';
import { Link, useForm } from '@inertiajs/vue3';
import { AlertTriangle, Plus, Trash2 } from 'lucide-vue-next';
import { computed } from 'vue';

export interface TransferWarehouseOption {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

export interface TransferProductOption {
    id: number;
    sku: string;
    name: string;
    uom_code: string;
    is_active: boolean;
}

export interface TransferFormItem {
    product_id: number | string;
    quantity: number | string;
    notes: string;
}

export interface TransferFormInitialValues {
    source_warehouse_id: number | string;
    destination_warehouse_id: number | string;
    notes: string;
    items: TransferFormItem[];
}

const props = defineProps<{
    sourceWarehouses: TransferWarehouseOption[];
    destinationWarehouses: TransferWarehouseOption[];
    products: TransferProductOption[];
    stockByWarehouse: Record<string, Record<string, number>>;
    submitUrl: string;
    method: 'post' | 'put';
    cancelHref: string;
    submitLabel: string;
    initialValues?: TransferFormInitialValues;
}>();

const defaultSourceId = props.initialValues?.source_warehouse_id
    ? String(props.initialValues.source_warehouse_id)
    : props.sourceWarehouses.length === 1
      ? String(props.sourceWarehouses[0].id)
      : '';

const form = useForm({
    source_warehouse_id: defaultSourceId,
    destination_warehouse_id: props.initialValues?.destination_warehouse_id ? String(props.initialValues.destination_warehouse_id) : '',
    notes: props.initialValues?.notes ?? '',
    items:
        props.initialValues?.items && props.initialValues.items.length > 0
            ? props.initialValues.items.map((item) => ({
                  product_id: item.product_id ? String(item.product_id) : '',
                  quantity: item.quantity,
                  notes: item.notes ?? '',
              }))
            : [{ product_id: '', quantity: 1 as number | string, notes: '' }],
});

const fieldErrors = computed(() => form.errors as Record<string, string | undefined>);

const productMap = computed(() => {
    const map: Record<string, TransferProductOption> = {};
    for (const product of props.products) {
        map[String(product.id)] = product;
    }
    return map;
});

const availableStock = (productId: number | string): number | null => {
    if (!form.source_warehouse_id || !productId) {
        return null;
    }

    const warehouseStocks = props.stockByWarehouse[String(form.source_warehouse_id)];
    if (!warehouseStocks) {
        return 0;
    }

    return warehouseStocks[String(productId)] ?? 0;
};

const isProductTakenElsewhere = (productId: number, currentIndex: number): boolean => {
    const target = String(productId);
    return form.items.some((item, index) => index !== currentIndex && String(item.product_id) === target);
};

const exceedsAvailableStock = (item: TransferFormItem): boolean => {
    const onHand = availableStock(item.product_id);
    const qty = Number(item.quantity);
    return onHand !== null && Number.isFinite(qty) && qty > onHand;
};

const addItemRow = (): void => {
    form.items.push({ product_id: '', quantity: 1, notes: '' });
};

const removeItemRow = (index: number): void => {
    if (form.items.length <= 1) {
        return;
    }
    form.items.splice(index, 1);
};

const idempotency = useIdempotencyKey();

const submit = (): void => {
    const transformed = form.transform((data) => ({
        source_warehouse_id: data.source_warehouse_id ? Number(data.source_warehouse_id) : '',
        destination_warehouse_id: data.destination_warehouse_id ? Number(data.destination_warehouse_id) : '',
        notes: data.notes,
        items: data.items.map((item) => ({
            product_id: item.product_id ? Number(item.product_id) : '',
            quantity: item.quantity === '' ? '' : Number(item.quantity),
            notes: item.notes,
        })),
    }));

    if (props.method === 'put') {
        transformed.put(props.submitUrl);
    } else {
        transformed.post(props.submitUrl, {
            headers: idempotency.headers(),
            onSuccess: (page) => {
                if (hasFlashError(page)) {
                    return;
                }

                idempotency.rotate();
            },
        });
    }
};
</script>

<template>
    <form class="flex flex-col gap-6" @submit.prevent="submit">
        <Card>
            <CardHeader>
                <CardTitle class="text-base">Transfer Route &amp; Details</CardTitle>
                <CardDescription>
                    Choose the source warehouse within your scope and any active destination warehouse. Stock is deducted only when shipped.
                </CardDescription>
            </CardHeader>
            <CardContent class="grid gap-4 md:grid-cols-2">
                <div class="grid gap-1.5">
                    <Label for="source-warehouse">Source Warehouse</Label>
                    <select
                        id="source-warehouse"
                        v-model="form.source_warehouse_id"
                        class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        required
                    >
                        <option value="">Select source warehouse...</option>
                        <option v-for="warehouse in sourceWarehouses" :key="warehouse.id" :value="String(warehouse.id)">
                            {{ warehouse.code }} — {{ warehouse.name }}{{ warehouse.is_active ? '' : ' (Inactive)' }}
                        </option>
                    </select>
                    <InputError :message="fieldErrors.source_warehouse_id" />
                </div>

                <div class="grid gap-1.5">
                    <Label for="destination-warehouse">Destination Warehouse</Label>
                    <select
                        id="destination-warehouse"
                        v-model="form.destination_warehouse_id"
                        class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        required
                    >
                        <option value="">Select destination warehouse...</option>
                        <option
                            v-for="warehouse in destinationWarehouses"
                            :key="warehouse.id"
                            :value="String(warehouse.id)"
                            :disabled="String(warehouse.id) === String(form.source_warehouse_id)"
                        >
                            {{ warehouse.code }} — {{ warehouse.name }}{{ warehouse.is_active ? '' : ' (Inactive)' }}
                        </option>
                    </select>
                    <InputError :message="fieldErrors.destination_warehouse_id" />
                </div>

                <div class="grid gap-1.5 md:col-span-2">
                    <Label for="transfer-notes">Transfer Notes (Optional)</Label>
                    <textarea
                        id="transfer-notes"
                        v-model="form.notes"
                        rows="3"
                        maxlength="1000"
                        placeholder="Add reference details, vehicle info, or replenishment context..."
                        class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                    />
                    <InputError :message="fieldErrors.notes" />
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <CardTitle class="text-base">Transfer Line Items</CardTitle>
                    <CardDescription>Each SKU may appear only once per transfer. Live on-hand stock is shown for reference.</CardDescription>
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
                                <th class="min-w-[260px] px-3 py-2.5">Product (SKU)</th>
                                <th class="whitespace-nowrap px-3 py-2.5 text-right">On Hand</th>
                                <th class="w-32 px-3 py-2.5 text-right">Quantity</th>
                                <th class="min-w-[200px] px-3 py-2.5">Line Notes</th>
                                <th class="w-12 px-3 py-2.5 text-right"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="(item, index) in form.items" :key="index" class="align-top">
                                <td class="px-3 py-3">
                                    <Label :for="`item-product-${index}`" class="sr-only">Product for row {{ index + 1 }}</Label>
                                    <select
                                        :id="`item-product-${index}`"
                                        v-model="item.product_id"
                                        class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                        required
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

                                <td class="whitespace-nowrap px-3 py-5 text-right font-mono tabular-nums">
                                    <template v-if="availableStock(item.product_id) !== null">
                                        <span :class="availableStock(item.product_id) === 0 ? 'text-destructive' : 'text-foreground'">
                                            {{ availableStock(item.product_id) }}
                                        </span>
                                        <span v-if="productMap[String(item.product_id)]" class="ml-1 text-xs text-muted-foreground">
                                            {{ productMap[String(item.product_id)].uom_code }}
                                        </span>
                                    </template>
                                    <span v-else class="text-muted-foreground">—</span>
                                </td>

                                <td class="px-3 py-3">
                                    <Label :for="`item-qty-${index}`" class="sr-only">Quantity for row {{ index + 1 }}</Label>
                                    <Input
                                        :id="`item-qty-${index}`"
                                        v-model="item.quantity"
                                        type="number"
                                        min="1"
                                        step="1"
                                        required
                                        class="text-right tabular-nums"
                                    />
                                    <p
                                        v-if="exceedsAvailableStock(item)"
                                        class="mt-1 inline-flex items-center gap-1 text-xs text-amber-600 dark:text-amber-400"
                                    >
                                        <AlertTriangle class="h-3 w-3 shrink-0" />
                                        Exceeds on hand
                                    </p>
                                    <InputError :message="fieldErrors[`items.${index}.quantity`]" class="mt-1" />
                                </td>

                                <td class="px-3 py-3">
                                    <Label :for="`item-notes-${index}`" class="sr-only">Line notes for row {{ index + 1 }}</Label>
                                    <Input :id="`item-notes-${index}`" v-model="item.notes" maxlength="255" placeholder="Optional line note..." />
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
                    </table>
                </div>
            </CardContent>
        </Card>

        <div class="flex items-center justify-end gap-3">
            <Button as-child variant="outline">
                <Link :href="cancelHref">Cancel</Link>
            </Button>
            <Button type="submit" :disabled="form.processing">
                {{ submitLabel }}
            </Button>
        </div>
    </form>
</template>
