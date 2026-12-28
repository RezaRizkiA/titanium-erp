<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import TablePagination from '@/components/TablePagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency } from '@/lib/formatters';
import { type BreadcrumbItem, type PaginatedData, type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2, Eye, Filter, RotateCcw, Search, Undo2, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface CustomerPaymentRow {
    id: number;
    payment_number: string;
    sales_invoice_id: number;
    invoice_number: string;
    so_number: string;
    customer_po_number: string | null;
    warehouse_code: string;
    customer_id: number | null;
    customer_code: string;
    customer_name: string;
    customer_is_active: boolean;
    payment_date: string | null;
    amount: string;
    payment_method: string;
    payment_method_label: string;
    reference_number: string | null;
    notes: string | null;
    status: 'posted' | 'void';
    status_label: string;
    created_by: string;
    created_at: string | null;
    voided_by: string | null;
    voided_at: string | null;
    void_reason: string | null;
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
    payment_method: string;
    status: string;
    date_from: string;
    date_to: string;
}

const props = defineProps<{
    payments: PaginatedData<CustomerPaymentRow>;
    customers: CustomerOption[];
    paymentMethods: OptionItem[];
    statuses: OptionItem[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Customer Payments',
        href: '/sales/customer-payments',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');
const flashSuccess = computed(() => page.props.flash?.success);
const flashError = computed(() => page.props.flash?.error);
const canVoidPayment = computed(() => can('customer-payments.void'));

const showVoidPaymentDialog = ref(false);
const selectedPaymentToVoid = ref<CustomerPaymentRow | null>(null);
const voidPaymentForm = useForm({
    void_reason: '',
});

const filterErrors = computed(() => {
    if (showVoidPaymentDialog.value) {
        return [];
    }

    const errors = (page.props.errors ?? {}) as Record<string, string | undefined>;
    return Object.values(errors).filter((msg): msg is string => typeof msg === 'string' && msg.length > 0);
});

const otherFormErrors = (errors: Record<string, string | undefined>, excludeKey: string): string[] => {
    return Object.entries(errors)
        .filter(([key, value]) => key !== excludeKey && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
};

const search = ref(props.filters.search);
const customerFilter = ref(props.filters.customer_id);
const methodFilter = ref(props.filters.payment_method);
const statusFilter = ref(props.filters.status);
const dateFrom = ref(props.filters.date_from);
const dateTo = ref(props.filters.date_to);

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        customerFilter.value = nextFilters.customer_id;
        methodFilter.value = nextFilters.payment_method;
        statusFilter.value = nextFilters.status;
        dateFrom.value = nextFilters.date_from;
        dateTo.value = nextFilters.date_to;
    },
);

const applyFilters = (): void => {
    router.get(
        route('sales.customer-payments.index'),
        {
            search: search.value || undefined,
            customer_id: customerFilter.value || undefined,
            payment_method: methodFilter.value || undefined,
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
    methodFilter.value = '';
    statusFilter.value = '';
    dateFrom.value = '';
    dateTo.value = '';
    applyFilters();
};

const openVoidPaymentDialog = (payment: CustomerPaymentRow): void => {
    selectedPaymentToVoid.value = payment;
    voidPaymentForm.reset();
    voidPaymentForm.clearErrors();
    showVoidPaymentDialog.value = true;
};

const confirmVoidPayment = (): void => {
    if (!selectedPaymentToVoid.value) {
        return;
    }

    voidPaymentForm.post(route('sales.customer-payments.void', { customerPayment: selectedPaymentToVoid.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showVoidPaymentDialog.value = false;
            selectedPaymentToVoid.value = null;
            voidPaymentForm.reset();
            voidPaymentForm.clearErrors();
        },
    });
};

const statusBadgeClass = (status: string): string => {
    switch (status) {
        case 'posted':
            return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'void':
            return 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300';
        default:
            return 'bg-muted text-muted-foreground';
    }
};
</script>

<template>
    <Head title="Customer Payments" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Customer Payments</h1>
                    <p class="text-sm text-muted-foreground">
                        Company-wide AR receipt register across all sales invoices. Payments are immutable; use Void Payment for corrections.
                    </p>
                </div>

                <Button v-if="can('sales-invoices.view')" as-child variant="outline">
                    <Link :href="route('sales.sales-invoices.index')">View Sales Invoices</Link>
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
                    <CardDescription>Search by receipt number, invoice number, reference number, or customer name.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-3 lg:grid-cols-6" @submit.prevent="applyFilters">
                        <div class="grid gap-1.5 md:col-span-2">
                            <Label for="cpay-search">Search</Label>
                            <div class="relative">
                                <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                                <Input id="cpay-search" v-model="search" class="pl-9" placeholder="Receipt #, invoice #, ref #, customer..." />
                            </div>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="cpay-customer">Customer</Label>
                            <select
                                id="cpay-customer"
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
                            <Label for="cpay-method">Method</Label>
                            <select
                                id="cpay-method"
                                v-model="methodFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Methods</option>
                                <option v-for="option in paymentMethods" :key="option.value" :value="option.value">
                                    {{ option.label }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="cpay-status">Status</Label>
                            <select
                                id="cpay-status"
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
                            <Label for="cpay-date-from">Payment From</Label>
                            <Input id="cpay-date-from" v-model="dateFrom" type="date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="cpay-date-to">Payment To</Label>
                            <Input id="cpay-date-to" v-model="dateTo" type="date" />
                        </div>

                        <div class="flex items-end gap-2 md:col-span-2 lg:col-span-5">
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
                                    <th class="px-4 py-3">Receipt #</th>
                                    <th class="px-4 py-3">Date</th>
                                    <th class="px-4 py-3">Invoice / Customer</th>
                                    <th class="px-4 py-3">Method &amp; Ref</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Amount</th>
                                    <th class="px-4 py-3">Recorded By</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="payments.data.length === 0">
                                    <td colspan="8" class="px-4 py-10 text-center text-muted-foreground">
                                        No customer payments match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="row in payments.data" :key="row.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ row.payment_number }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">
                                        {{ row.payment_date || '—' }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <Link
                                                v-if="can('sales-invoices.view')"
                                                :href="route('sales.sales-invoices.show', { salesInvoice: row.sales_invoice_id })"
                                                class="font-mono text-xs font-medium text-primary hover:underline"
                                            >
                                                {{ row.invoice_number }}
                                            </Link>
                                            <span v-else class="font-mono text-xs font-medium">{{ row.invoice_number }}</span>
                                            <span v-if="row.so_number" class="font-mono text-[11px] text-muted-foreground">
                                                ({{ row.so_number }})
                                            </span>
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
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="text-xs font-medium">{{ row.payment_method_label }}</div>
                                        <div class="font-mono text-[11px] text-muted-foreground">{{ row.reference_number || '—' }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', statusBadgeClass(row.status)]">
                                            {{ row.status_label }}
                                        </span>
                                        <div
                                            v-if="row.status === 'void' && row.void_reason"
                                            class="mt-0.5 max-w-[200px] truncate text-[11px] text-muted-foreground"
                                            :title="row.void_reason"
                                        >
                                            {{ row.void_reason }}
                                        </div>
                                    </td>
                                    <td
                                        :class="[
                                            'whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums',
                                            row.status === 'void' ? 'text-muted-foreground line-through' : '',
                                        ]"
                                    >
                                        {{ formatCurrency(row.amount, currencyCode) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-xs text-muted-foreground">
                                        <div>{{ row.created_by }}</div>
                                        <div v-if="row.voided_by" class="text-[11px]">Voided: {{ row.voided_by }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <div class="inline-flex items-center justify-end gap-1.5">
                                            <Button
                                                v-if="row.status === 'posted' && canVoidPayment"
                                                variant="outline"
                                                size="sm"
                                                class="h-7 px-2.5 text-xs text-rose-600 hover:bg-rose-50 hover:text-rose-700 dark:text-rose-400 dark:hover:bg-rose-950/50"
                                                @click="openVoidPaymentDialog(row)"
                                            >
                                                <Undo2 class="mr-1 h-3.5 w-3.5" />
                                                Void
                                            </Button>
                                            <Link
                                                v-if="can('sales-invoices.view')"
                                                :href="route('sales.sales-invoices.show', { salesInvoice: row.sales_invoice_id })"
                                                class="inline-flex items-center gap-1.5 rounded-md border border-input bg-background px-2.5 py-1.5 text-xs font-medium transition-colors hover:bg-accent hover:text-accent-foreground"
                                            >
                                                <Eye class="h-3.5 w-3.5" />
                                                Invoice
                                            </Link>
                                            <span
                                                v-if="!(row.status === 'posted' && canVoidPayment) && !can('sales-invoices.view')"
                                                class="text-xs text-muted-foreground"
                                            >
                                                —
                                            </span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        :links="payments.links"
                        :from="payments.from"
                        :to="payments.to"
                        :total="payments.total"
                        item-label="customer payments"
                    />
                </CardContent>
            </Card>
        </div>

        <Dialog
            :open="showVoidPaymentDialog"
            @update:open="
                (open) => {
                    showVoidPaymentDialog = open;
                    if (!open) {
                        voidPaymentForm.clearErrors();
                        selectedPaymentToVoid = null;
                    }
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Void Customer Payment?</DialogTitle>
                    <DialogDescription v-if="selectedPaymentToVoid">
                        Voiding receipt <span class="font-mono font-semibold">{{ selectedPaymentToVoid.payment_number }}</span> ({{
                            formatCurrency(selectedPaymentToVoid.amount, currencyCode)
                        }}) will recalculate the paid amount and status of {{ selectedPaymentToVoid.invoice_number }}.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmVoidPayment">
                    <div
                        v-if="otherFormErrors(voidPaymentForm.errors as Record<string, string | undefined>, 'void_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li
                                v-for="(msg, index) in otherFormErrors(voidPaymentForm.errors as Record<string, string | undefined>, 'void_reason')"
                                :key="index"
                            >
                                {{ msg }}
                            </li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="idx-cpay-void-reason">Void Reason (Required)</Label>
                        <textarea
                            id="idx-cpay-void-reason"
                            v-model="voidPaymentForm.void_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Explain why this customer payment is being voided..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="voidPaymentForm.errors.void_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="showVoidPaymentDialog = false">Keep Posted</Button>
                        <Button type="submit" variant="destructive" :disabled="voidPaymentForm.processing || !voidPaymentForm.void_reason.trim()">
                            Confirm Void Payment
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
