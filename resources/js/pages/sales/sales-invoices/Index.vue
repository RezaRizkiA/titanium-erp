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
import { AlertTriangle, CheckCircle2, ClockAlert, Eye, Filter, Plus, ReceiptText, RotateCcw, Search, Wallet, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface SalesInvoiceRow {
    id: number;
    invoice_number: string;
    sales_order_id: number;
    so_number: string;
    customer_po_number: string | null;
    warehouse_code: string;
    customer_id: number;
    customer_code: string;
    customer_name: string;
    customer_is_active: boolean;
    invoice_date: string | null;
    due_date: string | null;
    grand_total: string;
    paid_amount: string;
    balance_due: string;
    status: string;
    status_label: string;
    is_overdue: boolean;
    linked_do_count: number;
    creator_name: string;
    created_at: string | null;
}

interface ArKpis {
    outstanding_ar: string;
    overdue_ar: string;
    overdue_count: number;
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
    customer_id: string;
    status: string;
    date_from: string;
    date_to: string;
}

const props = defineProps<{
    invoices: PaginatedData<SalesInvoiceRow>;
    kpis: ArKpis;
    customers: CustomerOption[];
    statuses: OptionItem[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Sales Invoices',
        href: '/sales/sales-invoices',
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
const customerFilter = ref(props.filters.customer_id);
const statusFilter = ref(props.filters.status);
const dateFrom = ref(props.filters.date_from);
const dateTo = ref(props.filters.date_to);

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        customerFilter.value = nextFilters.customer_id;
        statusFilter.value = nextFilters.status;
        dateFrom.value = nextFilters.date_from;
        dateTo.value = nextFilters.date_to;
    },
);

const applyFilters = (): void => {
    router.get(
        route('sales.sales-invoices.index'),
        {
            search: search.value || undefined,
            customer_id: customerFilter.value || undefined,
            status: statusFilter.value || undefined,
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
    customerFilter.value = '';
    statusFilter.value = '';
    dateFrom.value = '';
    dateTo.value = '';
    applyFilters();
};

const statusBadgeClass = (status: string): string => {
    switch (status) {
        case 'draft':
            return 'bg-zinc-100 text-zinc-800 dark:bg-zinc-800 dark:text-zinc-200';
        case 'unpaid':
            return 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'partially_paid':
            return 'bg-blue-100 text-blue-800 dark:bg-blue-950/60 dark:text-blue-300';
        case 'paid':
            return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'cancelled':
            return 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300';
        case 'void':
            return 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300';
        default:
            return 'bg-muted text-muted-foreground';
    }
};
</script>

<template>
    <Head title="Sales Invoices" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Sales Invoices</h1>
                    <p class="text-sm text-muted-foreground">
                        Company-wide accounts receivable linked strictly to posted delivery orders and locked sales order pricing.
                    </p>
                </div>

                <Button v-if="can('sales-invoices.create')" as-child>
                    <Link :href="route('sales.sales-invoices.create')">
                        <Plus class="mr-1.5 h-4 w-4" />
                        New Sales Invoice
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

            <div class="grid gap-4 md:grid-cols-3">
                <Card>
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <CardTitle class="text-sm font-medium text-muted-foreground">Outstanding AR</CardTitle>
                        <Wallet class="h-4 w-4 text-muted-foreground" />
                    </CardHeader>
                    <CardContent>
                        <div class="font-mono text-2xl font-bold tabular-nums">
                            {{ formatCurrency(kpis.outstanding_ar, currencyCode) }}
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Open balance across unpaid and partially paid invoices{{ customerFilter ? ' (filtered customer)' : '' }}
                        </p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <CardTitle class="text-sm font-medium text-muted-foreground">Overdue AR</CardTitle>
                        <ClockAlert class="h-4 w-4 text-rose-500" />
                    </CardHeader>
                    <CardContent>
                        <div class="font-mono text-2xl font-bold tabular-nums text-rose-600 dark:text-rose-400">
                            {{ formatCurrency(kpis.overdue_ar, currencyCode) }}
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">Remaining balance on open invoices past due date</p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <CardTitle class="text-sm font-medium text-muted-foreground">Overdue Invoices</CardTitle>
                        <ReceiptText class="h-4 w-4 text-amber-500" />
                    </CardHeader>
                    <CardContent>
                        <div class="font-mono text-2xl font-bold tabular-nums text-amber-600 dark:text-amber-400">
                            {{ kpis.overdue_count }}
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">Invoices with due date strictly earlier than today</p>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader class="pb-4">
                    <CardTitle class="text-base">Filters</CardTitle>
                    <CardDescription>
                        Search by invoice number, SO number, customer PO number, or customer name, and filter by customer, status, or invoice date.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-3 lg:grid-cols-6" @submit.prevent="applyFilters">
                        <div class="grid gap-1.5 md:col-span-2">
                            <Label for="inv-search">Search</Label>
                            <div class="relative">
                                <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                                <Input id="inv-search" v-model="search" class="pl-9" placeholder="Invoice #, SO #, customer PO #, customer..." />
                            </div>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="inv-customer">Customer</Label>
                            <select
                                id="inv-customer"
                                v-model="customerFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Customers</option>
                                <option v-for="customer in customers" :key="customer.id" :value="String(customer.id)">
                                    {{ customer.code }} — {{ customer.name }}{{ customer.is_active ? '' : ' (Inactive)' }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="inv-status">Status</Label>
                            <select
                                id="inv-status"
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
                            <Label for="inv-date-from">Invoice From</Label>
                            <Input id="inv-date-from" v-model="dateFrom" type="date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="inv-date-to">Invoice To</Label>
                            <Input id="inv-date-to" v-model="dateTo" type="date" />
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
                                    <th class="px-4 py-3">Invoice #</th>
                                    <th class="px-4 py-3">Sales Order / Customer</th>
                                    <th class="px-4 py-3">Invoice Date</th>
                                    <th class="px-4 py-3">Due Date</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">DOs</th>
                                    <th class="px-4 py-3 text-right">Grand Total</th>
                                    <th class="px-4 py-3 text-right">Balance Due</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="invoices.data.length === 0">
                                    <td colspan="9" class="px-4 py-10 text-center text-muted-foreground">
                                        No sales invoices match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="row in invoices.data" :key="row.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <Link
                                            :href="route('sales.sales-invoices.show', { salesInvoice: row.id })"
                                            class="inline-flex rounded-md border border-input bg-background px-2 py-0.5 font-mono text-xs font-medium text-primary transition-colors hover:bg-accent"
                                        >
                                            {{ row.invoice_number }}
                                        </Link>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-1.5">
                                            <Link
                                                v-if="can('sales-orders.view')"
                                                :href="route('sales.sales-orders.show', { salesOrder: row.sales_order_id })"
                                                class="font-mono text-xs font-medium text-primary hover:underline"
                                            >
                                                {{ row.so_number }}
                                            </Link>
                                            <span v-else class="font-mono text-xs font-medium">{{ row.so_number }}</span>
                                            <span class="font-mono text-[11px] text-muted-foreground">• {{ row.warehouse_code }}</span>
                                        </div>
                                        <div class="flex items-center gap-1.5 text-xs text-muted-foreground">
                                            <span>{{ row.customer_name }}</span>
                                            <span
                                                v-if="!row.customer_is_active"
                                                class="inline-flex rounded-full bg-zinc-200 px-1.5 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                                            >
                                                Inactive
                                            </span>
                                        </div>
                                        <div v-if="row.customer_po_number" class="font-mono text-[11px] text-muted-foreground">
                                            PO: {{ row.customer_po_number }}
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">
                                        {{ row.invoice_date || '—' }}
                                    </td>
                                    <td
                                        :class="[
                                            'whitespace-nowrap px-4 py-3 font-mono text-xs',
                                            row.is_overdue ? 'font-semibold text-rose-600 dark:text-rose-400' : '',
                                        ]"
                                    >
                                        {{ row.due_date || '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span
                                                :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', statusBadgeClass(row.status)]"
                                            >
                                                {{ row.status_label }}
                                            </span>
                                            <span
                                                v-if="row.is_overdue"
                                                class="inline-flex rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-rose-700 dark:bg-rose-950/70 dark:text-rose-300"
                                            >
                                                Overdue
                                            </span>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">
                                        {{ row.linked_do_count }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ formatCurrency(row.grand_total, currencyCode) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ formatCurrency(row.balance_due, currencyCode) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Link
                                            :href="route('sales.sales-invoices.show', { salesInvoice: row.id })"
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
                        :links="invoices.links"
                        :from="invoices.from"
                        :to="invoices.to"
                        :total="invoices.total"
                        item-label="sales invoices"
                    />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
