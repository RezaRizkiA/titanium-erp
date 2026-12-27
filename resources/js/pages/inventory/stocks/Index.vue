<script setup lang="ts">
import TablePagination from '@/components/TablePagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency } from '@/lib/formatters';
import { type BreadcrumbItem, type PaginatedData, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { AlertTriangle, BookOpen, PackageX, Search, Wallet } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

type StockStatus = 'in_stock' | 'low_stock' | 'out_of_stock';

interface StockBalanceRow {
    warehouse_id: number;
    warehouse_code: string;
    warehouse_name: string;
    warehouse_is_active: boolean;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    category_name: string;
    uom_code: string;
    min_stock: number;
    qty_on_hand: number;
    average_cost: string;
    total_value: string;
    stock_status: StockStatus;
}

interface StockSummary {
    total_valuation: string;
    low_stock_count: number;
    out_of_stock_count: number;
}

interface WarehouseOption {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface CategoryOption {
    id: number;
    code: string;
    name: string;
}

interface Filters {
    search: string;
    warehouse_id: string;
    category_id: string;
    stock_status: string;
}

const props = defineProps<{
    stocks: PaginatedData<StockBalanceRow>;
    summary: StockSummary;
    warehouses: WarehouseOption[];
    categories: CategoryOption[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Stock Balances',
        href: '/inventory/stocks',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');

const search = ref(props.filters.search);
const warehouseFilter = ref(props.filters.warehouse_id);
const categoryFilter = ref(props.filters.category_id);
const stockStatusFilter = ref(props.filters.stock_status);

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        warehouseFilter.value = nextFilters.warehouse_id;
        categoryFilter.value = nextFilters.category_id;
        stockStatusFilter.value = nextFilters.stock_status;
    },
);

const applyFilters = (): void => {
    router.get(
        route('inventory.stocks.index'),
        {
            search: search.value || undefined,
            warehouse_id: warehouseFilter.value || undefined,
            category_id: categoryFilter.value || undefined,
            stock_status: stockStatusFilter.value !== 'all' ? stockStatusFilter.value : undefined,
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
    categoryFilter.value = '';
    stockStatusFilter.value = 'all';
    applyFilters();
};

const statusLabel = (status: StockStatus): string => {
    switch (status) {
        case 'in_stock':
            return 'In Stock';
        case 'low_stock':
            return 'Low Stock';
        case 'out_of_stock':
            return 'Out of Stock';
    }
};

const statusBadgeClass = (status: StockStatus): string => {
    switch (status) {
        case 'in_stock':
            return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'low_stock':
            return 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'out_of_stock':
            return 'bg-red-100 text-red-800 dark:bg-red-950/60 dark:text-red-300';
    }
};
</script>

<template>
    <Head title="Stock Balances" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Stock Balances</h1>
                    <p class="text-sm text-muted-foreground">
                        Monitor real-time stock on hand, minimum stock thresholds, and moving average valuation per warehouse.
                    </p>
                </div>
            </div>

            <div class="grid gap-4 md:grid-cols-3">
                <Card>
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <CardTitle class="text-sm font-medium text-muted-foreground">Total Inventory Valuation</CardTitle>
                        <Wallet class="h-4 w-4 text-muted-foreground" />
                    </CardHeader>
                    <CardContent>
                        <div class="text-2xl font-bold tabular-nums">
                            {{ formatCurrency(summary.total_valuation, currencyCode) }}
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">Moving average valuation across scoped warehouses</p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <CardTitle class="text-sm font-medium text-muted-foreground">Low Stock Items</CardTitle>
                        <AlertTriangle class="h-4 w-4 text-amber-500" />
                    </CardHeader>
                    <CardContent>
                        <div class="text-2xl font-bold tabular-nums text-amber-600 dark:text-amber-400">
                            {{ summary.low_stock_count }}
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">Stock on hand at or below minimum threshold</p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <CardTitle class="text-sm font-medium text-muted-foreground">Out of Stock Items</CardTitle>
                        <PackageX class="h-4 w-4 text-red-500" />
                    </CardHeader>
                    <CardContent>
                        <div class="text-2xl font-bold tabular-nums text-red-600 dark:text-red-400">
                            {{ summary.out_of_stock_count }}
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">Active SKU positions with zero quantity on hand</p>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader class="pb-4">
                    <CardTitle class="text-base">Filters</CardTitle>
                    <CardDescription>Search by SKU, product name, or warehouse, or filter by warehouse, category, and stock status.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-[1fr_200px_190px_180px_auto]" @submit.prevent="applyFilters">
                        <div class="relative">
                            <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                            <Input v-model="search" class="pl-9" placeholder="Search SKU, product, or warehouse..." />
                        </div>

                        <select
                            v-model="warehouseFilter"
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option value="">All Warehouses</option>
                            <option v-for="warehouse in warehouses" :key="warehouse.id" :value="String(warehouse.id)">
                                {{ warehouse.code }} — {{ warehouse.name }}{{ warehouse.is_active ? '' : ' (Inactive)' }}
                            </option>
                        </select>

                        <select
                            v-model="categoryFilter"
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option value="">All Categories</option>
                            <option v-for="category in categories" :key="category.id" :value="String(category.id)">
                                {{ category.code }} — {{ category.name }}
                            </option>
                        </select>

                        <select
                            v-model="stockStatusFilter"
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option value="all">All Statuses</option>
                            <option value="attention">Needs Attention</option>
                            <option value="in_stock">In Stock</option>
                            <option value="low_stock">Low Stock</option>
                            <option value="out_of_stock">Out of Stock</option>
                        </select>

                        <div class="flex gap-2">
                            <Button type="submit">Apply</Button>
                            <Button type="button" variant="outline" @click="resetFilters">Reset</Button>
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
                                    <th class="px-4 py-3">Warehouse</th>
                                    <th class="px-4 py-3">SKU &amp; Product</th>
                                    <th class="px-4 py-3">Category</th>
                                    <th class="px-4 py-3">UoM</th>
                                    <th class="px-4 py-3 text-right">On Hand</th>
                                    <th class="px-4 py-3 text-right">Min Stock</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Avg Cost</th>
                                    <th class="px-4 py-3 text-right">Total Value</th>
                                    <th v-if="can('stock-movements.view')" class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="stocks.data.length === 0">
                                    <td :colspan="can('stock-movements.view') ? 10 : 9" class="px-4 py-10 text-center text-muted-foreground">
                                        No stock balances match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="row in stocks.data" :key="`${row.warehouse_id}-${row.product_id}`" class="hover:bg-muted/20">
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-1.5 font-mono text-xs font-medium">
                                            <span>{{ row.warehouse_code }}</span>
                                            <span
                                                v-if="!row.warehouse_is_active"
                                                class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 font-sans text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                                            >
                                                (Inactive)
                                            </span>
                                        </div>
                                        <div class="text-xs text-muted-foreground">{{ row.warehouse_name }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-1.5">
                                            <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                                {{ row.sku }}
                                            </span>
                                            <span
                                                v-if="!row.product_is_active"
                                                class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                                            >
                                                (Inactive)
                                            </span>
                                        </div>
                                        <div class="mt-0.5 font-medium">{{ row.product_name }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-xs text-muted-foreground">
                                        {{ row.category_name }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted/60 px-2 py-0.5 font-mono text-xs">
                                            {{ row.uom_code }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right font-medium tabular-nums">
                                        {{ row.qty_on_hand }}
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums text-muted-foreground">
                                        {{ row.min_stock }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                statusBadgeClass(row.stock_status),
                                            ]"
                                        >
                                            {{ statusLabel(row.stock_status) }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums">
                                        {{ formatCurrency(row.average_cost, currencyCode) }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-medium tabular-nums">
                                        {{ formatCurrency(row.total_value, currencyCode) }}
                                    </td>
                                    <td v-if="can('stock-movements.view')" class="px-4 py-3 text-right">
                                        <Link
                                            :href="`/inventory/stock-movements?warehouse_id=${row.warehouse_id}&product_id=${row.product_id}`"
                                            class="inline-flex items-center gap-1.5 rounded-md border border-input bg-background px-2.5 py-1.5 text-xs font-medium transition-colors hover:bg-accent hover:text-accent-foreground"
                                        >
                                            <BookOpen class="h-3.5 w-3.5" />
                                            Stock Card
                                        </Link>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination :links="stocks.links" :from="stocks.from" :to="stocks.to" :total="stocks.total" item-label="stock entries" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
