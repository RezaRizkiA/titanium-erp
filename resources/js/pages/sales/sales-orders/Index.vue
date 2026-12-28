<script setup lang="ts">
import TablePagination from '@/components/TablePagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency, formatPaymentTerms } from '@/lib/formatters';
import { type BreadcrumbItem, type PaginatedData, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2, Eye, Filter, Plus, RotateCcw, Search, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface SalesOrderRow {
    id: number;
    so_number: string;
    customer_po_number: string | null;
    customer_id: number;
    customer_code: string;
    customer_name: string;
    customer_is_active: boolean;
    warehouse_id: number;
    warehouse_code: string;
    warehouse_name: string;
    warehouse_is_active: boolean;
    order_date: string | null;
    expected_delivery_date: string | null;
    payment_terms_days: number;
    grand_total: string;
    status: string;
    status_label: string;
    items_count: number;
    creator_name: string;
    created_at: string | null;
}

interface WarehouseOption {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface CustomerOption {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface OptionItem {
    value: string;
    label: string;
}

interface Filters {
    search: string;
    status: string;
    customer_id: string;
    warehouse_id: string;
    date_from: string;
    date_to: string;
}

const props = defineProps<{
    salesOrders: PaginatedData<SalesOrderRow>;
    warehouses: WarehouseOption[];
    customers: CustomerOption[];
    statuses: OptionItem[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Sales Orders',
        href: '/sales/sales-orders',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');
const flashSuccess = computed(() => page.props.flash?.success);
const flashError = computed(() => page.props.flash?.error);
const filterErrors = computed(() => {
    const errors = (page.props.errors ?? {}) as Record<string, string | undefined>;
    return Object.values(errors).filter((msg): msg is string => typeof msg === 'string' && msg.length > 0);
});

const search = ref(props.filters.search);
const statusFilter = ref(props.filters.status);
const customerFilter = ref(props.filters.customer_id);
const warehouseFilter = ref(props.filters.warehouse_id);
const dateFrom = ref(props.filters.date_from);
const dateTo = ref(props.filters.date_to);

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        statusFilter.value = nextFilters.status;
        customerFilter.value = nextFilters.customer_id;
        warehouseFilter.value = nextFilters.warehouse_id;
        dateFrom.value = nextFilters.date_from;
        dateTo.value = nextFilters.date_to;
    },
);

const applyFilters = (): void => {
    router.get(
        route('sales.sales-orders.index'),
        {
            search: search.value || undefined,
            status: statusFilter.value || undefined,
            customer_id: customerFilter.value || undefined,
            warehouse_id: warehouseFilter.value || undefined,
            date_from: dateFrom.value || undefined,
            date_to: dateTo.value || undefined,
        },
        {
            preserveState: true,
            replace: true,
        },
    );
};

const resetFilters = (): void => {
    search.value = '';
    statusFilter.value = '';
    customerFilter.value = '';
    warehouseFilter.value = '';
    dateFrom.value = '';
    dateTo.value = '';
    applyFilters();
};

const statusBadgeClass = (status: string): string => {
    switch (status) {
        case 'draft':
            return 'bg-zinc-100 text-zinc-800 dark:bg-zinc-800 dark:text-zinc-200';
        case 'pending_credit_approval':
            return 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'confirmed':
            return 'bg-sky-100 text-sky-800 dark:bg-sky-950/60 dark:text-sky-300';
        case 'partially_delivered':
            return 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950/60 dark:text-indigo-300';
        case 'delivered':
            return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'closed':
            return 'bg-slate-200 text-slate-800 dark:bg-slate-800 dark:text-slate-200';
        case 'rejected':
            return 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300';
        case 'cancelled':
            return 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300';
        default:
            return 'bg-muted text-muted-foreground';
    }
};
</script>

<template>
    <Head title="Sales Orders" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Sales Orders</h1>
                    <p class="text-sm text-muted-foreground">
                        Manage B2B customer sales orders with credit limit controls, confirmation tracking, and warehouse scoping.
                    </p>
                </div>

                <Button v-if="can('sales-orders.create')" as-child>
                    <Link :href="route('sales.sales-orders.create')">
                        <Plus class="mr-1.5 h-4 w-4" />
                        New Sales Order
                    </Link>
                </Button>
            </div>

            <div
                v-if="flashSuccess"
                class="flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300"
            >
                <CheckCircle2 class="h-4 w-4 shrink-0" />
                <span>{{ flashSuccess }}</span>
            </div>

            <div
                v-if="flashError"
                class="flex items-center gap-2 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
            >
                <XCircle class="h-4 w-4 shrink-0" />
                <span>{{ flashError }}</span>
            </div>

            <div
                v-if="filterErrors.length > 0"
                class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
            >
                <div class="flex items-center gap-2 font-medium">
                    <AlertTriangle class="h-4 w-4 shrink-0" />
                    <span>Invalid filter parameters</span>
                </div>
                <ul class="mt-1.5 list-disc space-y-0.5 pl-6">
                    <li v-for="(msg, index) in filterErrors" :key="index">{{ msg }}</li>
                </ul>
            </div>

            <Card>
                <CardHeader class="pb-4">
                    <CardTitle class="text-base">Filters</CardTitle>
                    <CardDescription>
                        Search by SO number, customer PO reference, or customer name, and filter by warehouse, customer, status, or order date.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-3 lg:grid-cols-6" @submit.prevent="applyFilters">
                        <div class="grid gap-1.5 md:col-span-2">
                            <Label for="so-search">Search</Label>
                            <div class="relative">
                                <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                                <Input id="so-search" v-model="search" class="pl-9" placeholder="SO #, customer PO #, or customer..." />
                            </div>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="so-warehouse">Warehouse</Label>
                            <select
                                id="so-warehouse"
                                v-model="warehouseFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Scoped Warehouses</option>
                                <option v-for="warehouse in warehouses" :key="warehouse.id" :value="String(warehouse.id)">
                                    {{ warehouse.code }} — {{ warehouse.name }}{{ warehouse.is_active ? '' : ' (Inactive)' }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="so-customer">Customer</Label>
                            <select
                                id="so-customer"
                                v-model="customerFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Customers</option>
                                <option v-for="customer in customers" :key="customer.id" :value="String(customer.id)">
                                    {{ customer.name }}{{ customer.is_active ? '' : ' (Inactive)' }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="so-status">Status</Label>
                            <select
                                id="so-status"
                                v-model="statusFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Statuses</option>
                                <option v-for="option in statuses" :key="option.value" :value="option.value">
                                    {{ option.label }}
                                </option>
                            </select>
                        </div>

                        <div class="hidden lg:block" />

                        <div class="grid gap-1.5">
                            <Label for="so-date-from">Order Date From</Label>
                            <Input id="so-date-from" v-model="dateFrom" type="date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="so-date-to">Order Date To</Label>
                            <Input id="so-date-to" v-model="dateTo" type="date" />
                        </div>

                        <div class="flex items-end gap-2 md:col-span-2 lg:col-span-4">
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
                                    <th class="px-4 py-3">SO #</th>
                                    <th class="px-4 py-3">Customer PO #</th>
                                    <th class="px-4 py-3">Customer</th>
                                    <th class="px-4 py-3">Warehouse</th>
                                    <th class="px-4 py-3">Order Date</th>
                                    <th class="px-4 py-3">Terms</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Items</th>
                                    <th class="px-4 py-3 text-right">Grand Total</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="salesOrders.data.length === 0">
                                    <td colspan="10" class="px-4 py-10 text-center text-muted-foreground">
                                        No sales orders match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="row in salesOrders.data" :key="row.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <Link
                                            :href="route('sales.sales-orders.show', { salesOrder: row.id })"
                                            class="inline-flex rounded-md border border-input bg-background px-2 py-0.5 font-mono text-xs font-medium text-primary transition-colors hover:bg-accent"
                                        >
                                            {{ row.so_number }}
                                        </Link>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs text-muted-foreground">
                                        {{ row.customer_po_number || '—' }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-1.5">
                                            <span class="font-medium">{{ row.customer_name }}</span>
                                            <span
                                                v-if="!row.customer_is_active"
                                                class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                                            >
                                                Inactive
                                            </span>
                                        </div>
                                        <div class="font-mono text-xs text-muted-foreground">{{ row.customer_code }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-1.5">
                                            <span class="font-mono text-xs font-medium">{{ row.warehouse_code }}</span>
                                            <span
                                                v-if="!row.warehouse_is_active"
                                                class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                                            >
                                                Inactive
                                            </span>
                                        </div>
                                        <div class="text-xs text-muted-foreground">{{ row.warehouse_name }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">
                                        {{ row.order_date || '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-xs">
                                        {{ formatPaymentTerms(row.payment_terms_days) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', statusBadgeClass(row.status)]">
                                            {{ row.status_label }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">
                                        {{ row.items_count }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ formatCurrency(row.grand_total, currencyCode) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Link
                                            :href="route('sales.sales-orders.show', { salesOrder: row.id })"
                                            class="inline-flex items-center gap-1.5 rounded-md border border-input bg-background px-2.5 py-1.5 text-xs font-medium transition-colors hover:bg-accent hover:text-accent-foreground"
                                        >
                                            <Eye class="h-3.5 w-3.5" />
                                            View
                                        </Link>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        :links="salesOrders.links"
                        :from="salesOrders.from"
                        :to="salesOrders.to"
                        :total="salesOrders.total"
                        item-label="sales orders"
                    />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
