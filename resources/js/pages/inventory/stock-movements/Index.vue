<script setup lang="ts">
import TablePagination from '@/components/TablePagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency } from '@/lib/formatters';
import { type BreadcrumbItem, type PaginatedData, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ArrowRight, Filter, Lock, RotateCcw, Search } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface StockMovementRow {
    id: number;
    occurred_at: string | null;
    warehouse_id: number;
    warehouse_code: string;
    warehouse_name: string;
    product_id: number;
    sku: string;
    product_name: string;
    uom_code: string;
    movement_type: string;
    movement_type_label: string;
    is_inbound: boolean;
    quantity_delta: number;
    balance_before: number;
    balance_after: number;
    unit_cost: string;
    average_cost_after: string;
    reference_type: string;
    reference_id: number;
    reference_number: string;
    notes: string | null;
    actor_name: string;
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
    is_active: boolean;
}

interface MovementTypeOption {
    value: string;
    label: string;
}

interface Filters {
    search: string;
    warehouse_id: string;
    product_id: string;
    movement_type: string;
    date_from: string;
    date_to: string;
}

const props = defineProps<{
    movements: PaginatedData<StockMovementRow>;
    warehouses: WarehouseOption[];
    products: ProductOption[];
    movementTypes: MovementTypeOption[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Stock Card',
        href: '/inventory/stock-movements',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');
const dateFromError = computed(() => page.props.errors?.date_from);
const dateToError = computed(() => page.props.errors?.date_to);

const search = ref(props.filters.search);
const warehouseFilter = ref(props.filters.warehouse_id);
const productFilter = ref(props.filters.product_id);
const movementTypeFilter = ref(props.filters.movement_type);
const dateFromFilter = ref(props.filters.date_from);
const dateToFilter = ref(props.filters.date_to);

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        warehouseFilter.value = nextFilters.warehouse_id;
        productFilter.value = nextFilters.product_id;
        movementTypeFilter.value = nextFilters.movement_type;
        dateFromFilter.value = nextFilters.date_from;
        dateToFilter.value = nextFilters.date_to;
    },
);

const applyFilters = (): void => {
    router.get(
        route('inventory.stock-movements.index'),
        {
            search: search.value || undefined,
            warehouse_id: warehouseFilter.value || undefined,
            product_id: productFilter.value || undefined,
            movement_type: movementTypeFilter.value || undefined,
            date_from: dateFromFilter.value || undefined,
            date_to: dateToFilter.value || undefined,
        },
        {
            preserveState: true,
            replace: true,
        },
    );
};

const resetFilters = (): void => {
    search.value = '';
    warehouseFilter.value = '';
    productFilter.value = '';
    movementTypeFilter.value = '';
    dateFromFilter.value = '';
    dateToFilter.value = '';
    applyFilters();
};

const formatDateTime = (value: string | null): string => {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString();
};

const formatQuantityDelta = (delta: number): string => {
    return delta > 0 ? `+${delta}` : String(delta);
};

const referenceHref = (row: StockMovementRow): string | null => {
    if (!row.reference_id) {
        return null;
    }

    if (row.reference_type === 'stock_transfer' && can('stock-transfers.view')) {
        return `/inventory/transfers/${row.reference_id}`;
    }

    if (row.reference_type === 'stock_opname' && can('stock-opnames.view')) {
        return `/inventory/stock-opnames/${row.reference_id}`;
    }

    if (row.reference_type === 'goods_receipt' && can('goods-receipts.view')) {
        return `/procurement/goods-receipts/${row.reference_id}`;
    }

    if (row.reference_type === 'delivery_order' && can('delivery-orders.view')) {
        return `/sales/delivery-orders/${row.reference_id}`;
    }

    return null;
};

const movementBadgeClass = (isInbound: boolean): string => {
    return isInbound
        ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
        : 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300';
};
</script>

<template>
    <Head title="Stock Card" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Stock Card</h1>
                    <p class="text-sm text-muted-foreground">
                        Immutable append-only ledger of all stock movements, running quantities, and moving average unit costs.
                    </p>
                </div>

                <div
                    class="inline-flex w-fit items-center gap-1.5 rounded-full border border-muted-foreground/20 bg-muted/50 px-3 py-1 text-xs font-medium text-muted-foreground"
                >
                    <Lock class="h-3.5 w-3.5" />
                    <span>100% Read-Only Ledger</span>
                </div>
            </div>

            <Card>
                <CardHeader class="pb-4">
                    <CardTitle class="text-base">Filters</CardTitle>
                    <CardDescription>
                        Filter stock movements by reference number, SKU, product name, warehouse, movement type, or date range.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-2 xl:grid-cols-6" @submit.prevent="applyFilters">
                        <div class="grid gap-1.5 xl:col-span-2">
                            <Label for="movement-search">Search</Label>
                            <div class="relative">
                                <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                                <Input
                                    id="movement-search"
                                    v-model="search"
                                    aria-label="Search reference, SKU, or product"
                                    class="pl-9"
                                    placeholder="Search reference, SKU, or product..."
                                />
                            </div>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="movement-warehouse">Warehouse</Label>
                            <select
                                id="movement-warehouse"
                                v-model="warehouseFilter"
                                aria-label="Warehouse"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Warehouses</option>
                                <option v-for="warehouse in warehouses" :key="warehouse.id" :value="String(warehouse.id)">
                                    {{ warehouse.code }} — {{ warehouse.name }}{{ warehouse.is_active ? '' : ' (Inactive)' }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="movement-product">Product</Label>
                            <select
                                id="movement-product"
                                v-model="productFilter"
                                aria-label="Product"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Products</option>
                                <option v-for="product in products" :key="product.id" :value="String(product.id)">
                                    {{ product.sku }} — {{ product.name }}{{ product.is_active ? '' : ' (Inactive)' }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="movement-type">Movement Type</Label>
                            <select
                                id="movement-type"
                                v-model="movementTypeFilter"
                                aria-label="Movement Type"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Types</option>
                                <option v-for="typeOption in movementTypes" :key="typeOption.value" :value="typeOption.value">
                                    {{ typeOption.label }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="movement-date-from">Date From</Label>
                            <Input id="movement-date-from" v-model="dateFromFilter" aria-label="Date From" type="date" />
                            <p v-if="dateFromError" class="text-xs text-destructive">{{ dateFromError }}</p>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="movement-date-to">Date To</Label>
                            <Input id="movement-date-to" v-model="dateToFilter" aria-label="Date To" type="date" />
                            <p v-if="dateToError" class="text-xs text-destructive">{{ dateToError }}</p>
                        </div>

                        <div class="flex items-end gap-2 xl:col-span-5 xl:justify-end">
                            <Button type="submit">
                                <Filter class="mr-1.5 h-4 w-4" />
                                Apply
                            </Button>
                            <Button type="button" variant="outline" @click="resetFilters">
                                <RotateCcw class="mr-1.5 h-4 w-4" />
                                Reset
                            </Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">Occurred At</th>
                                    <th class="px-4 py-3">Warehouse</th>
                                    <th class="px-4 py-3">SKU &amp; Product</th>
                                    <th class="px-4 py-3">Type</th>
                                    <th class="px-4 py-3">Reference</th>
                                    <th class="px-4 py-3 text-right">Qty Delta</th>
                                    <th class="px-4 py-3 text-right">Balance</th>
                                    <th class="px-4 py-3 text-right">Unit Cost</th>
                                    <th class="px-4 py-3 text-right">Avg Cost After</th>
                                    <th class="px-4 py-3">Actor</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="movements.data.length === 0">
                                    <td colspan="10" class="px-4 py-10 text-center text-muted-foreground">
                                        No stock movements match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="row in movements.data" :key="row.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3 text-xs text-muted-foreground">
                                        {{ formatDateTime(row.occurred_at) }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-mono text-xs font-medium">{{ row.warehouse_code }}</div>
                                        <div class="text-xs text-muted-foreground">{{ row.warehouse_name }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-1.5">
                                            <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                                {{ row.sku }}
                                            </span>
                                            <span class="inline-flex rounded-md border bg-muted/60 px-2 py-0.5 font-mono text-xs">
                                                {{ row.uom_code }}
                                            </span>
                                        </div>
                                        <div class="mt-0.5 font-medium">{{ row.product_name }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                movementBadgeClass(row.is_inbound),
                                            ]"
                                        >
                                            {{ row.movement_type_label }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <Link
                                            v-if="referenceHref(row)"
                                            :href="referenceHref(row)!"
                                            class="inline-flex items-center rounded-md border border-input bg-background px-2 py-0.5 font-mono text-xs font-medium text-primary transition-colors hover:bg-accent"
                                        >
                                            {{ row.reference_number }}
                                        </Link>
                                        <span
                                            v-else
                                            class="inline-flex items-center rounded-md border bg-muted/60 px-2 py-0.5 font-mono text-xs font-medium"
                                        >
                                            {{ row.reference_number }}
                                        </span>
                                        <div v-if="row.notes" class="mt-0.5 max-w-xs truncate text-xs text-muted-foreground" :title="row.notes">
                                            {{ row.notes }}
                                        </div>
                                    </td>
                                    <td
                                        class="whitespace-nowrap px-4 py-3 text-right font-mono font-semibold tabular-nums"
                                        :class="
                                            row.quantity_delta > 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400'
                                        "
                                    >
                                        {{ formatQuantityDelta(row.quantity_delta) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">
                                        <span class="inline-flex items-center justify-end gap-1">
                                            <span class="text-muted-foreground">{{ row.balance_before }}</span>
                                            <ArrowRight class="h-3 w-3 text-muted-foreground" />
                                            <span class="font-medium">{{ row.balance_after }}</span>
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">
                                        {{ formatCurrency(row.unit_cost, currencyCode) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-medium tabular-nums">
                                        {{ formatCurrency(row.average_cost_after, currencyCode) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-xs font-medium">
                                        {{ row.actor_name }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        :links="movements.links"
                        :from="movements.from"
                        :to="movements.to"
                        :total="movements.total"
                        item-label="movements"
                    />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
