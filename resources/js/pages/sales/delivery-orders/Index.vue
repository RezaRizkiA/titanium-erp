<script setup lang="ts">
import TablePagination from '@/components/TablePagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type PaginatedData, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2, Eye, Filter, Plus, RotateCcw, Search, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface ActiveInvoiceRef {
    id: number;
    invoice_number: string;
    status: string;
    status_label: string;
}

interface DeliveryOrderRow {
    id: number;
    delivery_number: string;
    sales_order_id: number;
    so_number: string;
    customer_po_number: string | null;
    customer_name: string;
    warehouse_id: number;
    warehouse_code: string;
    warehouse_name: string;
    warehouse_is_active: boolean;
    delivery_date: string | null;
    recipient_name: string | null;
    vehicle_number: string | null;
    status: string;
    status_label: string;
    billing_status: 'unbilled' | 'billed' | null;
    active_invoice: ActiveInvoiceRef | null;
    items_count: number;
    total_quantity: number;
    creator_name: string;
    created_at: string | null;
}

interface WarehouseOption {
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
    billing_status: string;
    warehouse_id: string;
    date_from: string;
    date_to: string;
}

const props = defineProps<{
    deliveryOrders: PaginatedData<DeliveryOrderRow>;
    warehouses: WarehouseOption[];
    statuses: OptionItem[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Delivery Orders',
        href: '/sales/delivery-orders',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const flashSuccess = computed(() => page.props.flash?.success);
const flashError = computed(() => page.props.flash?.error);
const filterErrors = computed(() => {
    const errors = (page.props.errors ?? {}) as Record<string, string | undefined>;
    return Object.values(errors).filter((msg): msg is string => typeof msg === 'string' && msg.length > 0);
});

const search = ref(props.filters.search);
const statusFilter = ref(props.filters.status);
const billingStatusFilter = ref(props.filters.billing_status);
const warehouseFilter = ref(props.filters.warehouse_id);
const dateFrom = ref(props.filters.date_from);
const dateTo = ref(props.filters.date_to);

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        statusFilter.value = nextFilters.status;
        billingStatusFilter.value = nextFilters.billing_status;
        warehouseFilter.value = nextFilters.warehouse_id;
        dateFrom.value = nextFilters.date_from;
        dateTo.value = nextFilters.date_to;
    },
);

const applyFilters = (): void => {
    router.get(
        route('sales.delivery-orders.index'),
        {
            search: search.value || undefined,
            status: statusFilter.value || undefined,
            billing_status: billingStatusFilter.value || undefined,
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
    billingStatusFilter.value = '';
    warehouseFilter.value = '';
    dateFrom.value = '';
    dateTo.value = '';
    applyFilters();
};

const statusBadgeClass = (status: string): string => {
    switch (status) {
        case 'draft':
            return 'bg-zinc-100 text-zinc-800 dark:bg-zinc-800 dark:text-zinc-200';
        case 'posted':
            return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'cancelled':
            return 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300';
        default:
            return 'bg-muted text-muted-foreground';
    }
};
</script>

<template>
    <Head title="Delivery Orders" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Delivery Orders</h1>
                    <p class="text-sm text-muted-foreground">
                        Dispatch goods against confirmed sales orders, post outbound stock movements atomically, and capture COGS snapshots.
                    </p>
                </div>

                <Button v-if="can('delivery-orders.create')" as-child>
                    <Link :href="route('sales.delivery-orders.create')">
                        <Plus class="mr-1.5 h-4 w-4" />
                        New Delivery Order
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
                        Search by DO number, SO number, customer PO number, or recipient, and filter by warehouse, status, or delivery date.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-3 lg:grid-cols-6" @submit.prevent="applyFilters">
                        <div class="grid gap-1.5 md:col-span-2">
                            <Label for="do-search">Search</Label>
                            <div class="relative">
                                <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                                <Input id="do-search" v-model="search" class="pl-9" placeholder="DO #, SO #, customer PO #, or recipient..." />
                            </div>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="do-warehouse">Warehouse</Label>
                            <select
                                id="do-warehouse"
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
                            <Label for="do-status">Status</Label>
                            <select
                                id="do-status"
                                v-model="statusFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Statuses</option>
                                <option v-for="option in statuses" :key="option.value" :value="option.value">
                                    {{ option.label }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="do-billing-status">Billing Status</Label>
                            <select
                                id="do-billing-status"
                                v-model="billingStatusFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All</option>
                                <option value="unbilled">Unbilled</option>
                                <option value="billed">Billed</option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="do-date-from">Delivery From</Label>
                            <Input id="do-date-from" v-model="dateFrom" type="date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="do-date-to">Delivery To</Label>
                            <Input id="do-date-to" v-model="dateTo" type="date" />
                        </div>

                        <div class="flex items-end gap-2 md:col-span-3 lg:col-span-6">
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
                                    <th class="px-4 py-3">DO #</th>
                                    <th class="px-4 py-3">Sales Order</th>
                                    <th class="px-4 py-3">Warehouse</th>
                                    <th class="px-4 py-3">Delivery Date</th>
                                    <th class="px-4 py-3">Recipient / Vehicle</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3">Billing</th>
                                    <th class="px-4 py-3 text-right">Items</th>
                                    <th class="px-4 py-3 text-right">Total Qty</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="deliveryOrders.data.length === 0">
                                    <td colspan="10" class="px-4 py-10 text-center text-muted-foreground">
                                        No delivery orders match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="row in deliveryOrders.data" :key="row.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <Link
                                            :href="route('sales.delivery-orders.show', { deliveryOrder: row.id })"
                                            class="inline-flex rounded-md border border-input bg-background px-2 py-0.5 font-mono text-xs font-medium text-primary transition-colors hover:bg-accent"
                                        >
                                            {{ row.delivery_number }}
                                        </Link>
                                    </td>
                                    <td class="px-4 py-3">
                                        <Link
                                            v-if="can('sales-orders.view')"
                                            :href="route('sales.sales-orders.show', { salesOrder: row.sales_order_id })"
                                            class="font-mono text-xs font-medium text-primary hover:underline"
                                        >
                                            {{ row.so_number }}
                                        </Link>
                                        <span v-else class="font-mono text-xs font-medium">{{ row.so_number }}</span>
                                        <div class="text-xs text-muted-foreground">{{ row.customer_name }}</div>
                                        <div v-if="row.customer_po_number" class="font-mono text-[11px] text-muted-foreground">
                                            PO: {{ row.customer_po_number }}
                                        </div>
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
                                        {{ row.delivery_date || '—' }}
                                    </td>
                                    <td class="px-4 py-3 text-xs">
                                        <div>{{ row.recipient_name || '—' }}</div>
                                        <div v-if="row.vehicle_number" class="font-mono text-[11px] text-muted-foreground">
                                            {{ row.vehicle_number }}
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', statusBadgeClass(row.status)]">
                                            {{ row.status_label }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <template v-if="row.active_invoice">
                                            <Link
                                                v-if="can('sales-invoices.view')"
                                                :href="route('sales.sales-invoices.show', { salesInvoice: row.active_invoice.id })"
                                                class="inline-flex rounded-full bg-blue-100 px-2.5 py-0.5 font-mono text-[11px] font-medium text-blue-800 hover:underline dark:bg-blue-950/60 dark:text-blue-300"
                                            >
                                                {{ row.active_invoice.invoice_number }}
                                            </Link>
                                            <span
                                                v-else
                                                class="inline-flex rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-800 dark:bg-blue-950/60 dark:text-blue-300"
                                            >
                                                Billed
                                            </span>
                                        </template>
                                        <span
                                            v-else-if="row.billing_status === 'unbilled'"
                                            class="inline-flex rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                                        >
                                            Unbilled
                                        </span>
                                        <span v-else class="text-xs text-muted-foreground">—</span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">
                                        {{ row.items_count }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ row.total_quantity }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Link
                                            :href="route('sales.delivery-orders.show', { deliveryOrder: row.id })"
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
                        :links="deliveryOrders.links"
                        :from="deliveryOrders.from"
                        :to="deliveryOrders.to"
                        :total="deliveryOrders.total"
                        item-label="delivery orders"
                    />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
