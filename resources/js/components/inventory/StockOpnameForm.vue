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

export interface OpnameWarehouseOption {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

export interface OpnameProductOption {
    id: number;
    sku: string;
    name: string;
    uom_code: string;
    purchase_price: string;
    is_active: boolean;
}

export interface OpnameTypeOption {
    value: 'opening_stock' | 'periodic_count' | string;
    label: string;
}

export interface OpnameFormItem {
    product_id: number | string;
    counted_qty: number | string;
    unit_cost: string;
    notes: string;
}

export interface OpnameFormInitialValues {
    warehouse_id: number | string;
    type: string;
    counted_at: string;
    notes: string;
    items: OpnameFormItem[];
}

const props = defineProps<{
    warehouses: OpnameWarehouseOption[];
    products: OpnameProductOption[];
    types: OpnameTypeOption[];
    stockByWarehouse: Record<string, Record<string, number>>;
    initializedProductIdsByWarehouse: Record<string, number[]>;
    defaultCountedAt?: string;
    submitUrl: string;
    method: 'post' | 'put';
    cancelHref: string;
    submitLabel: string;
    initialValues?: OpnameFormInitialValues;
}>();

const defaultWarehouseId = props.initialValues?.warehouse_id
    ? String(props.initialValues.warehouse_id)
    : props.warehouses.length === 1
      ? String(props.warehouses[0].id)
      : '';

const form = useForm({
    warehouse_id: defaultWarehouseId,
    type: props.initialValues?.type || 'periodic_count',
    counted_at: props.initialValues?.counted_at || props.defaultCountedAt || '',
    notes: props.initialValues?.notes ?? '',
    items:
        props.initialValues?.items && props.initialValues.items.length > 0
            ? props.initialValues.items.map((item) => ({
                  product_id: item.product_id ? String(item.product_id) : '',
                  counted_qty: item.counted_qty,
                  unit_cost: item.unit_cost ?? '',
                  notes: item.notes ?? '',
              }))
            : [{ product_id: '', counted_qty: '' as number | string, unit_cost: '', notes: '' }],
});

const fieldErrors = computed(() => form.errors as Record<string, string | undefined>);
const isOpeningStock = computed(() => form.type === 'opening_stock');

const productMap = computed(() => {
    const map: Record<string, OpnameProductOption> = {};
    for (const product of props.products) {
        map[String(product.id)] = product;
    }
    return map;
});

const initializedSetForWarehouse = computed(() => {
    if (!form.warehouse_id) {
        return new Set<number>();
    }

    return new Set(props.initializedProductIdsByWarehouse[String(form.warehouse_id)] ?? []);
});

const isProductInitialized = (productId: number | string): boolean => {
    const parsed = Number(productId);
    return Number.isInteger(parsed) && parsed > 0 && initializedSetForWarehouse.value.has(parsed);
};

const systemQtyFor = (productId: number | string): number | null => {
    if (!form.warehouse_id || !productId) {
        return null;
    }

    const warehouseStocks = props.stockByWarehouse[String(form.warehouse_id)];
    if (!warehouseStocks) {
        return 0;
    }

    return warehouseStocks[String(productId)] ?? 0;
};

const differenceFor = (item: OpnameFormItem): number | null => {
    const sysQty = systemQtyFor(item.product_id);
    if (sysQty === null || item.counted_qty === '' || item.counted_qty === null || item.counted_qty === undefined) {
        return null;
    }

    const counted = Number(item.counted_qty);
    if (!Number.isFinite(counted)) {
        return null;
    }

    return counted - sysQty;
};

const isProductTakenElsewhere = (productId: number, currentIndex: number): boolean => {
    const target = String(productId);
    return form.items.some((item, index) => index !== currentIndex && String(item.product_id) === target);
};

const handleProductChange = (index: number): void => {
    const item = form.items[index];
    if (!item) {
        return;
    }

    if (isOpeningStock.value && item.product_id) {
        const product = productMap.value[String(item.product_id)];
        if (product) {
            item.unit_cost = product.purchase_price;
        }
        if (item.counted_qty === '' || Number(item.counted_qty) < 1) {
            item.counted_qty = 1;
        }
    }
};

const handleTypeChange = (): void => {
    if (!isOpeningStock.value) {
        return;
    }

    for (const item of form.items) {
        if (item.counted_qty === '' || Number(item.counted_qty) < 1) {
            item.counted_qty = 1;
        }

        if (item.product_id && item.unit_cost === '') {
            const product = productMap.value[String(item.product_id)];
            if (product) {
                item.unit_cost = product.purchase_price;
            }
        }
    }
};

const addItemRow = (): void => {
    form.items.push({
        product_id: '',
        counted_qty: isOpeningStock.value ? 1 : '',
        unit_cost: '',
        notes: '',
    });
};

const removeItemRow = (index: number): void => {
    if (form.items.length <= 1) {
        return;
    }
    form.items.splice(index, 1);
};

const formatDiff = (diff: number): string => (diff > 0 ? `+${diff}` : String(diff));

const diffClass = (diff: number): string => {
    if (diff > 0) {
        return 'text-emerald-700 dark:text-emerald-400';
    }
    if (diff < 0) {
        return 'text-rose-700 dark:text-rose-400';
    }
    return 'text-muted-foreground';
};

const idempotency = useIdempotencyKey();

const submit = (): void => {
    const transformed = form.transform((data) => ({
        warehouse_id: data.warehouse_id ? Number(data.warehouse_id) : '',
        type: data.type,
        counted_at: data.counted_at,
        notes: data.notes,
        items: data.items.map((item) => ({
            product_id: item.product_id ? Number(item.product_id) : '',
            counted_qty: item.counted_qty === '' ? '' : Number(item.counted_qty),
            ...(data.type === 'opening_stock' ? { unit_cost: item.unit_cost } : {}),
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
                <CardTitle class="text-base">Opname Header</CardTitle>
                <CardDescription>
                    Choose Opening Stock for first-time initialization of untouched SKUs, or Periodic Count for routine physical stock verification.
                </CardDescription>
            </CardHeader>
            <CardContent class="grid gap-4 md:grid-cols-3">
                <div class="grid gap-1.5">
                    <Label for="opname-warehouse">Warehouse</Label>
                    <select
                        id="opname-warehouse"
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
                    <Label for="opname-type">Opname Type</Label>
                    <select
                        id="opname-type"
                        v-model="form.type"
                        class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        required
                        @change="handleTypeChange"
                    >
                        <option v-for="option in types" :key="option.value" :value="option.value">
                            {{ option.label }}
                        </option>
                    </select>
                    <InputError :message="fieldErrors.type" />
                </div>

                <div class="grid gap-1.5">
                    <Label for="opname-counted-at">Counted Date</Label>
                    <Input id="opname-counted-at" v-model="form.counted_at" type="date" required />
                    <InputError :message="fieldErrors.counted_at" />
                </div>

                <div class="grid gap-1.5 md:col-span-3">
                    <Label for="opname-notes">Notes (Optional)</Label>
                    <textarea
                        id="opname-notes"
                        v-model="form.notes"
                        rows="3"
                        maxlength="1000"
                        placeholder="Add count sheet reference, rack zones, or reason for adjustment..."
                        class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                    />
                    <InputError :message="fieldErrors.notes" />
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <CardTitle class="text-base">Count Line Items</CardTitle>
                    <CardDescription v-if="isOpeningStock">
                        Opening Stock accepts only uninitialized SKUs (no prior stock movements or pending Opening Stock in the selected warehouse).
                    </CardDescription>
                    <CardDescription v-else>
                        System Qty is refreshed server-side on save and submit. Zero-difference rows are audited but skipped from stock movements.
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
                                <th v-if="!isOpeningStock" class="whitespace-nowrap px-3 py-2.5 text-right">System Qty</th>
                                <th class="w-32 px-3 py-2.5 text-right">Counted Qty</th>
                                <th v-if="!isOpeningStock" class="whitespace-nowrap px-3 py-2.5 text-right">Difference</th>
                                <th v-if="isOpeningStock" class="w-40 px-3 py-2.5 text-right">Unit Cost</th>
                                <th class="min-w-[190px] px-3 py-2.5">Line Notes</th>
                                <th class="w-12 px-3 py-2.5 text-right"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="(item, index) in form.items" :key="index" class="align-top">
                                <td class="px-3 py-3">
                                    <Label :for="`opname-product-${index}`" class="sr-only">Product for row {{ index + 1 }}</Label>
                                    <select
                                        :id="`opname-product-${index}`"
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
                                            :disabled="
                                                isProductTakenElsewhere(product.id, index) || (isOpeningStock && isProductInitialized(product.id))
                                            "
                                        >
                                            {{ product.sku }} — {{ product.name }} ({{ product.uom_code }}){{ product.is_active ? '' : ' (Inactive)'
                                            }}{{
                                                isOpeningStock && isProductInitialized(product.id)
                                                    ? ' — Already initialized — use Periodic Count'
                                                    : ''
                                            }}
                                        </option>
                                    </select>
                                    <p
                                        v-if="isOpeningStock && item.product_id && isProductInitialized(item.product_id)"
                                        class="mt-1 inline-flex items-center gap-1 text-xs text-amber-600 dark:text-amber-400"
                                    >
                                        <AlertTriangle class="h-3 w-3 shrink-0" />
                                        Already initialized — use Periodic Count
                                    </p>
                                    <InputError :message="fieldErrors[`items.${index}.product_id`]" class="mt-1" />
                                </td>

                                <td v-if="!isOpeningStock" class="whitespace-nowrap px-3 py-5 text-right font-mono tabular-nums">
                                    <template v-if="systemQtyFor(item.product_id) !== null">
                                        {{ systemQtyFor(item.product_id) }}
                                        <span v-if="productMap[String(item.product_id)]" class="ml-1 text-xs text-muted-foreground">
                                            {{ productMap[String(item.product_id)].uom_code }}
                                        </span>
                                    </template>
                                    <span v-else class="text-muted-foreground">—</span>
                                </td>

                                <td class="px-3 py-3">
                                    <Label :for="`opname-qty-${index}`" class="sr-only">Counted quantity for row {{ index + 1 }}</Label>
                                    <Input
                                        :id="`opname-qty-${index}`"
                                        v-model="item.counted_qty"
                                        type="number"
                                        :min="isOpeningStock ? 1 : 0"
                                        step="1"
                                        required
                                        class="text-right tabular-nums"
                                    />
                                    <InputError :message="fieldErrors[`items.${index}.counted_qty`]" class="mt-1" />
                                </td>

                                <td v-if="!isOpeningStock" class="whitespace-nowrap px-3 py-5 text-right font-mono font-semibold tabular-nums">
                                    <span v-if="differenceFor(item) !== null" :class="diffClass(differenceFor(item) as number)">
                                        {{ formatDiff(differenceFor(item) as number) }}
                                    </span>
                                    <span v-else class="text-muted-foreground">—</span>
                                </td>

                                <td v-if="isOpeningStock" class="px-3 py-3">
                                    <Label :for="`opname-cost-${index}`" class="sr-only">Unit cost for row {{ index + 1 }}</Label>
                                    <Input
                                        :id="`opname-cost-${index}`"
                                        v-model="item.unit_cost"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        required
                                        placeholder="0.00"
                                        class="text-right tabular-nums"
                                    />
                                    <InputError :message="fieldErrors[`items.${index}.unit_cost`]" class="mt-1" />
                                </td>

                                <td class="px-3 py-3">
                                    <Label :for="`opname-notes-${index}`" class="sr-only">Line notes for row {{ index + 1 }}</Label>
                                    <Input :id="`opname-notes-${index}`" v-model="item.notes" maxlength="255" placeholder="Optional line note..." />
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
