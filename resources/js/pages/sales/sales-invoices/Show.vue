<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { hasFlashError, useIdempotencyKey } from '@/composables/useIdempotencyKey';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency, formatPaymentTerms } from '@/lib/formatters';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { AlertTriangle, ArrowLeft, Ban, Banknote, CheckCircle2, Edit3, Eye, Send, Trash2, Undo2, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface CustomerRef {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface WarehouseRef {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface SalesOrderRef {
    id: number;
    so_number: string;
    customer_po_number: string | null;
    status: string;
    status_label: string;
    payment_terms_days: number;
    warehouse: WarehouseRef | null;
}

interface SalesInvoiceItemRow {
    id: number;
    sales_order_item_id: number;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    so_ordered_qty: number;
    so_delivered_qty: number;
    quantity: number;
    unit_price: string;
    line_total: string;
    cogs_total: string | null;
}

interface LinkedDeliveryOrderRow {
    id: number;
    delivery_number: string;
    delivery_date: string | null;
    recipient_name: string | null;
    vehicle_number: string | null;
    warehouse_code: string;
    status: string;
    status_label: string;
    items_count: number;
    total_quantity: number;
    total_dpp_value: string;
    total_cogs: string | null;
    posted_by: string | null;
    is_active_claim: boolean;
}

interface SalesInvoiceDetail {
    id: number;
    invoice_number: string;
    status: 'draft' | 'unpaid' | 'partially_paid' | 'paid' | 'cancelled' | 'void';
    status_label: string;
    is_overdue: boolean;
    invoice_date: string | null;
    due_date: string | null;
    tax_rate: string;
    subtotal: string;
    tax_amount: string;
    grand_total: string;
    total_cogs: string | null;
    gross_profit: string | null;
    gross_margin_percent: string | null;
    paid_amount: string;
    balance_due: string;
    notes: string | null;
    sales_order: SalesOrderRef | null;
    customer: CustomerRef | null;
    created_by: string;
    created_at: string | null;
    posted_by: string | null;
    posted_at: string | null;
    cancelled_by: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    voided_by: string | null;
    voided_at: string | null;
    void_reason: string | null;
    items: SalesInvoiceItemRow[];
    delivery_orders: LinkedDeliveryOrderRow[];
}

interface PaymentRow {
    id: number;
    payment_number: string;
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

interface OptionItem {
    value: string;
    label: string;
}

const props = defineProps<{
    canViewMargin: boolean;
    invoice: SalesInvoiceDetail;
    payments: PaymentRow[];
    paymentMethods: OptionItem[];
    defaultPaymentDate: string;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Sales Invoices',
        href: '/sales/sales-invoices',
    },
    {
        title: props.invoice.invoice_number,
        href: `/sales/sales-invoices/${props.invoice.id}`,
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');
const flashSuccess = computed(() => page.props.flash?.success);
const flashError = computed(() => page.props.flash?.error);
const errorMessages = computed(() => {
    const errors = (page.props.errors ?? {}) as Record<string, string | undefined>;
    return Object.values(errors).filter((msg): msg is string => typeof msg === 'string' && msg.length > 0);
});

const canManageDraft = computed(() => props.invoice.status === 'draft' && can('sales-invoices.create'));
const canPost = computed(() => props.invoice.status === 'draft' && can('sales-invoices.post'));
const canVoid = computed(() => props.invoice.status === 'unpaid' && Number(props.invoice.paid_amount) === 0 && can('sales-invoices.void'));
const canRecordPayment = computed(
    () => (props.invoice.status === 'unpaid' || props.invoice.status === 'partially_paid') && can('customer-payments.create'),
);
const canVoidPayment = computed(() => can('customer-payments.void'));

const showPostDialog = ref(false);
const showCancelDraftDialog = ref(false);
const showVoidDialog = ref(false);
const showRecordPaymentDialog = ref(false);
const idempotency = useIdempotencyKey();

watch(showRecordPaymentDialog, (open) => {
    if (open) {
        idempotency.rotate();
    }
});
const showVoidPaymentDialog = ref(false);
const selectedPaymentToVoid = ref<PaymentRow | null>(null);
const actionProcessing = ref(false);

const cancelDraftForm = useForm({
    cancellation_reason: '',
});

const voidForm = useForm({
    void_reason: '',
});

const paymentForm = useForm({
    payment_date: props.defaultPaymentDate,
    amount: props.invoice.balance_due,
    payment_method: props.paymentMethods[0]?.value ?? 'bank_transfer',
    reference_number: '',
    notes: '',
});

const paymentStatusError = computed(() => (paymentForm.errors as Record<string, string | undefined>).status);

const voidPaymentForm = useForm({
    void_reason: '',
});

const anyReasonDialogOpen = computed(
    () => showCancelDraftDialog.value || showVoidDialog.value || showRecordPaymentDialog.value || showVoidPaymentDialog.value,
);

const otherFormErrors = (errors: Record<string, string | undefined>, excludeKey: string): string[] => {
    return Object.entries(errors)
        .filter(([key, value]) => key !== excludeKey && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
};

const confirmPost = (): void => {
    actionProcessing.value = true;
    router.post(
        route('sales.sales-invoices.post', { salesInvoice: props.invoice.id }),
        {},
        {
            onFinish: () => {
                actionProcessing.value = false;
                showPostDialog.value = false;
            },
        },
    );
};

const confirmCancelDraft = (): void => {
    cancelDraftForm.post(route('sales.sales-invoices.cancel', { salesInvoice: props.invoice.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showCancelDraftDialog.value = false;
            cancelDraftForm.reset();
            cancelDraftForm.clearErrors();
        },
    });
};

const confirmVoid = (): void => {
    voidForm.post(route('sales.sales-invoices.void', { salesInvoice: props.invoice.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showVoidDialog.value = false;
            voidForm.reset();
            voidForm.clearErrors();
        },
    });
};

const openRecordPaymentDialog = (): void => {
    paymentForm.clearErrors();
    paymentForm.payment_date = props.defaultPaymentDate;
    paymentForm.amount = props.invoice.balance_due;
    paymentForm.payment_method = props.paymentMethods[0]?.value ?? 'bank_transfer';
    paymentForm.reference_number = '';
    paymentForm.notes = '';
    showRecordPaymentDialog.value = true;
};

const submitRecordPayment = (): void => {
    paymentForm.post(route('sales.sales-invoices.payments.store', { salesInvoice: props.invoice.id }), {
        preserveScroll: true,
        headers: idempotency.headers(),
        onSuccess: (page) => {
            if (hasFlashError(page)) {
                return;
            }

            idempotency.rotate();
            showRecordPaymentDialog.value = false;
            paymentForm.reset();
            paymentForm.clearErrors();
        },
    });
};

const openVoidPaymentDialog = (payment: PaymentRow): void => {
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

const paymentStatusBadgeClass = (status: string): string => {
    switch (status) {
        case 'posted':
            return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'void':
            return 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300';
        default:
            return 'bg-muted text-muted-foreground';
    }
};

const formatDateTime = (value: string | null): string => {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString();
};

const isNegativeAmount = (value: string | null): boolean => {
    if (!value) {
        return false;
    }

    return Number(value) < 0;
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
    <Head :title="`Sales Invoice ${invoice.invoice_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-3">
                        <Button as-child variant="outline" size="sm">
                            <Link :href="route('sales.sales-invoices.index')">
                                <ArrowLeft class="mr-1.5 h-4 w-4" />
                                Back
                            </Link>
                        </Button>
                        <h1 class="font-mono text-2xl font-semibold tracking-tight">{{ invoice.invoice_number }}</h1>
                        <span :class="['inline-flex rounded-full px-3 py-1 text-xs font-medium', statusBadgeClass(invoice.status)]">
                            {{ invoice.status_label }}
                        </span>
                        <span
                            v-if="invoice.is_overdue"
                            class="inline-flex rounded-full bg-rose-100 px-2.5 py-1 text-xs font-semibold uppercase tracking-wide text-rose-700 dark:bg-rose-950/70 dark:text-rose-300"
                        >
                            Overdue
                        </span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <template v-if="invoice.sales_order">
                            <Link
                                v-if="can('sales-orders.view')"
                                :href="route('sales.sales-orders.show', { salesOrder: invoice.sales_order.id })"
                                class="font-mono font-medium text-primary hover:underline"
                            >
                                {{ invoice.sales_order.so_number }}
                            </Link>
                            <span v-else class="font-mono font-medium text-foreground">{{ invoice.sales_order.so_number }}</span>
                            <span v-if="invoice.sales_order.customer_po_number" class="font-mono text-xs">
                                • PO: {{ invoice.sales_order.customer_po_number }}
                            </span>
                            <span v-if="invoice.sales_order.warehouse">• {{ invoice.sales_order.warehouse.code }}</span>
                        </template>
                        <span v-if="invoice.customer">•</span>
                        <span v-if="invoice.customer" class="font-medium text-foreground">{{ invoice.customer.name }}</span>
                        <span
                            v-if="invoice.customer && !invoice.customer.is_active"
                            class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            Inactive
                        </span>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="canManageDraft" as-child variant="outline" size="sm">
                        <Link :href="route('sales.sales-invoices.edit', { salesInvoice: invoice.id })">
                            <Edit3 class="mr-1.5 h-4 w-4" />
                            Edit Draft
                        </Link>
                    </Button>

                    <Button
                        v-if="canManageDraft"
                        variant="outline"
                        size="sm"
                        @click="
                            cancelDraftForm.clearErrors();
                            showCancelDraftDialog = true;
                        "
                    >
                        <Ban class="mr-1.5 h-4 w-4" />
                        Cancel Draft
                    </Button>

                    <Button v-if="canPost" size="sm" @click="showPostDialog = true">
                        <Send class="mr-1.5 h-4 w-4" />
                        Post Invoice
                    </Button>

                    <Button
                        v-if="canVoid"
                        variant="destructive"
                        size="sm"
                        @click="
                            voidForm.clearErrors();
                            showVoidDialog = true;
                        "
                    >
                        <Trash2 class="mr-1.5 h-4 w-4" />
                        Void Invoice
                    </Button>
                </div>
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
                v-if="errorMessages.length > 0 && !anyReasonDialogOpen"
                class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
            >
                <div class="flex items-center gap-2 font-medium">
                    <AlertTriangle class="h-4 w-4 shrink-0" />
                    <span>Action could not be completed</span>
                </div>
                <ul class="mt-1.5 list-disc space-y-0.5 pl-6">
                    <li v-for="(msg, index) in errorMessages" :key="index">{{ msg }}</li>
                </ul>
            </div>

            <div :class="['grid gap-4', canViewMargin ? 'sm:grid-cols-2 lg:grid-cols-6' : 'sm:grid-cols-3']">
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Grand Total</div>
                        <div class="mt-1 font-mono text-xl font-semibold tabular-nums">
                            {{ formatCurrency(invoice.grand_total, currencyCode) }}
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Paid Amount</div>
                        <div class="mt-1 font-mono text-xl font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">
                            {{ formatCurrency(invoice.paid_amount, currencyCode) }}
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Balance Due</div>
                        <div
                            :class="[
                                'mt-1 font-mono text-xl font-semibold tabular-nums',
                                invoice.is_overdue ? 'text-rose-600 dark:text-rose-400' : '',
                            ]"
                        >
                            {{ formatCurrency(invoice.balance_due, currencyCode) }}
                        </div>
                    </CardContent>
                </Card>
                <Card v-if="canViewMargin">
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Total COGS</div>
                        <div class="mt-1 font-mono text-xl font-semibold tabular-nums">
                            {{ invoice.total_cogs !== null ? formatCurrency(invoice.total_cogs, currencyCode) : '—' }}
                        </div>
                    </CardContent>
                </Card>
                <Card v-if="canViewMargin">
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Gross Profit</div>
                        <div
                            :class="[
                                'mt-1 font-mono text-xl font-semibold tabular-nums',
                                isNegativeAmount(invoice.gross_profit)
                                    ? 'text-rose-600 dark:text-rose-400'
                                    : 'text-emerald-700 dark:text-emerald-400',
                            ]"
                        >
                            {{ invoice.gross_profit !== null ? formatCurrency(invoice.gross_profit, currencyCode) : '—' }}
                        </div>
                    </CardContent>
                </Card>
                <Card v-if="canViewMargin">
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Gross Margin</div>
                        <div
                            :class="[
                                'mt-1 font-mono text-xl font-semibold tabular-nums',
                                isNegativeAmount(invoice.gross_margin_percent) ? 'text-rose-600 dark:text-rose-400' : '',
                            ]"
                        >
                            {{ invoice.gross_margin_percent !== null ? `${invoice.gross_margin_percent}%` : '—' }}
                        </div>
                    </CardContent>
                </Card>
            </div>

            <div class="grid gap-6 lg:grid-cols-3">
                <Card class="lg:col-span-2">
                    <CardHeader>
                        <CardTitle class="text-base">Invoice Information</CardTitle>
                        <CardDescription>Dates, tax rate, payment terms, and audit notes.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4 text-sm">
                        <div class="grid gap-4 sm:grid-cols-4">
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Invoice Date</div>
                                <div class="mt-1 font-mono font-medium">{{ invoice.invoice_date || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Due Date</div>
                                <div :class="['mt-1 font-mono font-medium', invoice.is_overdue ? 'text-rose-600 dark:text-rose-400' : '']">
                                    {{ invoice.due_date || '—' }}
                                </div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Payment Terms</div>
                                <div class="mt-1 font-medium">
                                    {{ invoice.sales_order ? formatPaymentTerms(invoice.sales_order.payment_terms_days) : '—' }}
                                </div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Tax Rate (PPN)</div>
                                <div class="mt-1 font-mono font-medium">{{ invoice.tax_rate }}%</div>
                            </div>
                        </div>

                        <div class="border-t pt-4">
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Notes</div>
                            <p class="mt-1 whitespace-pre-wrap">{{ invoice.notes || 'No notes provided.' }}</p>
                        </div>

                        <div
                            v-if="invoice.status === 'cancelled'"
                            class="rounded-md border border-zinc-300 bg-zinc-100/80 p-3 dark:border-zinc-700 dark:bg-zinc-900/50"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-zinc-700 dark:text-zinc-300">Cancellation Reason</div>
                            <p class="mt-1 whitespace-pre-wrap">
                                {{ invoice.cancellation_reason || 'No cancellation reason recorded.' }}
                            </p>
                        </div>

                        <div
                            v-if="invoice.status === 'void'"
                            class="rounded-md border border-rose-200 bg-rose-50/80 p-3 dark:border-rose-900 dark:bg-rose-950/40"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-rose-700 dark:text-rose-300">Void Reason</div>
                            <p class="mt-1 whitespace-pre-wrap">{{ invoice.void_reason || 'No void reason recorded.' }}</p>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Lifecycle Timeline</CardTitle>
                        <CardDescription>Recorded actors and timestamps for this sales invoice.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-3 text-sm">
                        <div class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium">Created (Draft)</div>
                                <div class="text-xs text-muted-foreground">{{ invoice.created_by }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(invoice.created_at) }}</div>
                        </div>

                        <div v-if="invoice.posted_at" class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium text-emerald-700 dark:text-emerald-400">Posted (Unpaid AR)</div>
                                <div class="text-xs text-muted-foreground">{{ invoice.posted_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(invoice.posted_at) }}</div>
                        </div>

                        <div v-if="invoice.cancelled_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-zinc-700 dark:text-zinc-300">Cancelled (Draft)</div>
                                <div class="text-xs text-muted-foreground">{{ invoice.cancelled_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(invoice.cancelled_at) }}</div>
                        </div>

                        <div v-if="invoice.voided_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-rose-700 dark:text-rose-400">Voided</div>
                                <div class="text-xs text-muted-foreground">{{ invoice.voided_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(invoice.voided_at) }}</div>
                        </div>

                        <div
                            v-if="!invoice.posted_at && !invoice.cancelled_at && !invoice.voided_at"
                            class="flex items-start justify-between gap-2 text-muted-foreground"
                        >
                            <div>
                                <div class="font-medium">Posting</div>
                                <div class="text-xs">Pending</div>
                            </div>
                            <div class="text-right text-xs">—</div>
                        </div>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader>
                    <CardTitle class="text-base">Invoiced Line Items</CardTitle>
                    <CardDescription>Aggregated from linked posted delivery orders with locked sales order unit prices.</CardDescription>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">SKU &amp; Product</th>
                                    <th class="px-4 py-3">UoM</th>
                                    <th class="px-4 py-3 text-right">Qty</th>
                                    <th class="px-4 py-3 text-right">Unit Price</th>
                                    <th class="px-4 py-3 text-right">Line Total (DPP)</th>
                                    <th v-if="canViewMargin" class="px-4 py-3 text-right">COGS Total</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="item in invoice.items" :key="item.id">
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-1.5">
                                            <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                                {{ item.sku }}
                                            </span>
                                            <span
                                                v-if="!item.product_is_active"
                                                class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                                            >
                                                Inactive
                                            </span>
                                        </div>
                                        <div class="mt-0.5 font-medium">{{ item.product_name }}</div>
                                    </td>
                                    <td class="px-4 py-3 font-mono text-xs">{{ item.uom_code }}</td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums">{{ item.quantity }}</td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums">
                                        {{ formatCurrency(item.unit_price, currencyCode) }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ formatCurrency(item.line_total, currencyCode) }}
                                    </td>
                                    <td v-if="canViewMargin" class="px-4 py-3 text-right font-mono tabular-nums">
                                        {{ item.cogs_total !== null ? formatCurrency(item.cogs_total, currencyCode) : '—' }}
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot class="border-t bg-muted/20 text-sm">
                                <tr>
                                    <td colspan="4" class="px-4 py-2 text-right text-muted-foreground">Subtotal (DPP)</td>
                                    <td class="px-4 py-2 text-right font-mono font-medium tabular-nums">
                                        {{ formatCurrency(invoice.subtotal, currencyCode) }}
                                    </td>
                                    <td v-if="canViewMargin" class="px-4 py-2 text-right font-mono tabular-nums text-muted-foreground">
                                        {{ invoice.total_cogs !== null ? formatCurrency(invoice.total_cogs, currencyCode) : '—' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td colspan="4" class="px-4 py-2 text-right text-muted-foreground">Tax (PPN {{ invoice.tax_rate }}%)</td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">
                                        {{ formatCurrency(invoice.tax_amount, currencyCode) }}
                                    </td>
                                    <td v-if="canViewMargin" />
                                </tr>
                                <tr>
                                    <td colspan="4" class="px-4 py-3 text-right text-xs font-semibold uppercase">Grand Total</td>
                                    <td class="px-4 py-3 text-right font-mono text-base font-bold tabular-nums">
                                        {{ formatCurrency(invoice.grand_total, currencyCode) }}
                                    </td>
                                    <td v-if="canViewMargin" />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle class="text-base">Linked Delivery Orders</CardTitle>
                    <CardDescription
                        >Audit trail of delivery orders claimed by this sales invoice (historical rows are preserved on cancel/void).</CardDescription
                    >
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">DO #</th>
                                    <th class="px-4 py-3">Delivery Date</th>
                                    <th class="px-4 py-3">Warehouse</th>
                                    <th class="px-4 py-3">Claim Status</th>
                                    <th class="px-4 py-3 text-right">Qty</th>
                                    <th class="px-4 py-3 text-right">DPP Value</th>
                                    <th v-if="canViewMargin" class="px-4 py-3 text-right">COGS</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="doRow in invoice.delivery_orders" :key="doRow.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs font-medium">
                                        <Link
                                            v-if="can('delivery-orders.view')"
                                            :href="route('sales.delivery-orders.show', { deliveryOrder: doRow.id })"
                                            class="text-primary hover:underline"
                                        >
                                            {{ doRow.delivery_number }}
                                        </Link>
                                        <span v-else>{{ doRow.delivery_number }}</span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ doRow.delivery_date || '—' }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ doRow.warehouse_code }}</td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                doRow.is_active_claim
                                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                    : 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
                                            ]"
                                        >
                                            {{ doRow.is_active_claim ? 'Active Claim' : 'Released (Historical)' }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">{{ doRow.total_quantity }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">
                                        {{ formatCurrency(doRow.total_dpp_value, currencyCode) }}
                                    </td>
                                    <td v-if="canViewMargin" class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">
                                        {{ doRow.total_cogs !== null ? formatCurrency(doRow.total_cogs, currencyCode) : '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Link
                                            v-if="can('delivery-orders.view')"
                                            :href="route('sales.delivery-orders.show', { deliveryOrder: doRow.id })"
                                            class="inline-flex items-center gap-1.5 rounded-md border border-input bg-background px-2.5 py-1.5 text-xs font-medium transition-colors hover:bg-accent"
                                        >
                                            <Eye class="h-3.5 w-3.5" />
                                            View
                                        </Link>
                                        <span v-else class="text-xs text-muted-foreground">—</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <CardTitle class="text-base">Payment History</CardTitle>
                        <CardDescription>Immutable AR receipt ledger for this invoice. Void a posted receipt to reverse its effect.</CardDescription>
                    </div>
                    <Button v-if="canRecordPayment" variant="outline" size="sm" @click="openRecordPaymentDialog">
                        <Banknote class="mr-1.5 h-4 w-4" />
                        Record Payment
                    </Button>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">Receipt #</th>
                                    <th class="px-4 py-3">Date</th>
                                    <th class="px-4 py-3">Method &amp; Ref</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Amount</th>
                                    <th class="px-4 py-3">Recorded By</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="payments.length === 0">
                                    <td colspan="7" class="px-4 py-8 text-center text-muted-foreground">No payments recorded yet.</td>
                                </tr>
                                <tr v-for="payment in payments" :key="payment.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ payment.payment_number }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ payment.payment_date || '—' }}</td>
                                    <td class="px-4 py-3">
                                        <div class="text-xs font-medium">{{ payment.payment_method_label }}</div>
                                        <div class="font-mono text-[11px] text-muted-foreground">{{ payment.reference_number || '—' }}</div>
                                        <div v-if="payment.notes" class="mt-0.5 text-[11px] text-muted-foreground">{{ payment.notes }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                paymentStatusBadgeClass(payment.status),
                                            ]"
                                        >
                                            {{ payment.status_label }}
                                        </span>
                                        <div v-if="payment.status === 'void' && payment.void_reason" class="mt-1 text-[11px] text-muted-foreground">
                                            Reason: {{ payment.void_reason }}
                                        </div>
                                    </td>
                                    <td
                                        :class="[
                                            'whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums',
                                            payment.status === 'void' ? 'text-muted-foreground line-through' : '',
                                        ]"
                                    >
                                        {{ formatCurrency(payment.amount, currencyCode) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-xs text-muted-foreground">
                                        <div>{{ payment.created_by }}</div>
                                        <div v-if="payment.voided_by" class="text-[11px]">Voided: {{ payment.voided_by }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Button
                                            v-if="payment.status === 'posted' && canVoidPayment"
                                            variant="outline"
                                            size="sm"
                                            class="h-7 px-2.5 text-xs text-rose-600 hover:bg-rose-50 hover:text-rose-700 dark:text-rose-400 dark:hover:bg-rose-950/50"
                                            @click="openVoidPaymentDialog(payment)"
                                        >
                                            <Undo2 class="mr-1 h-3.5 w-3.5" />
                                            Void
                                        </Button>
                                        <span v-else class="text-xs text-muted-foreground">—</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="showPostDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Post Sales Invoice?</DialogTitle>
                    <DialogDescription>
                        Posting {{ invoice.invoice_number }} locks the invoice as Unpaid AR for
                        {{ formatCurrency(invoice.grand_total, currencyCode) }} and transitions linked delivery orders from unbilled exposure into
                        unpaid AR.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" :disabled="actionProcessing" @click="showPostDialog = false">Cancel</Button>
                    <Button :disabled="actionProcessing" @click="confirmPost">
                        {{ actionProcessing ? 'Posting...' : 'Post Invoice' }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="showCancelDraftDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Cancel Draft Invoice?</DialogTitle>
                    <DialogDescription>
                        Cancelling {{ invoice.invoice_number }} releases its linked delivery orders so they can be billed again while keeping the
                        historical link intact.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmCancelDraft">
                    <div
                        v-if="otherFormErrors(cancelDraftForm.errors, 'cancellation_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 p-3 text-xs text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <p v-for="(err, idx) in otherFormErrors(cancelDraftForm.errors, 'cancellation_reason')" :key="idx">{{ err }}</p>
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="si-cancel-reason">Reason (Optional)</Label>
                        <textarea
                            id="si-cancel-reason"
                            v-model="cancelDraftForm.cancellation_reason"
                            rows="3"
                            maxlength="500"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            placeholder="Optional cancellation note..."
                        />
                        <InputError :message="cancelDraftForm.errors.cancellation_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" :disabled="cancelDraftForm.processing" @click="showCancelDraftDialog = false">
                            Keep Draft
                        </Button>
                        <Button type="submit" variant="destructive" :disabled="cancelDraftForm.processing">
                            {{ cancelDraftForm.processing ? 'Cancelling...' : 'Cancel Draft' }}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="showVoidDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Void Unpaid Sales Invoice?</DialogTitle>
                    <DialogDescription>
                        Voiding {{ invoice.invoice_number }} permanently marks it void and releases linked delivery orders while preserving historical
                        pivot records. Only unpaid invoices with zero paid amount can be voided.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmVoid">
                    <div
                        v-if="otherFormErrors(voidForm.errors, 'void_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 p-3 text-xs text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <p v-for="(err, idx) in otherFormErrors(voidForm.errors, 'void_reason')" :key="idx">{{ err }}</p>
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="si-void-reason">Void Reason (Required)</Label>
                        <textarea
                            id="si-void-reason"
                            v-model="voidForm.void_reason"
                            rows="3"
                            maxlength="500"
                            required
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            placeholder="Explain why this unpaid sales invoice is being voided..."
                        />
                        <InputError :message="voidForm.errors.void_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" :disabled="voidForm.processing" @click="showVoidDialog = false">Cancel</Button>
                        <Button type="submit" variant="destructive" :disabled="voidForm.processing">
                            {{ voidForm.processing ? 'Voiding...' : 'Void Invoice' }}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="showRecordPaymentDialog"
            @update:open="
                (open) => {
                    showRecordPaymentDialog = open;
                    if (!open) paymentForm.clearErrors();
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Record Customer Payment</DialogTitle>
                    <DialogDescription>
                        Record a receipt against {{ invoice.invoice_number }}. Remaining balance due:
                        <span class="font-mono font-semibold text-foreground">{{ formatCurrency(invoice.balance_due, currencyCode) }}</span
                        >.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="submitRecordPayment">
                    <div
                        v-if="flashError"
                        class="flex items-center gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <XCircle class="h-4 w-4 shrink-0" />
                        <span>{{ flashError }}</span>
                    </div>

                    <div
                        v-if="paymentStatusError"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        {{ paymentStatusError }}
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-1.5">
                            <Label for="cpay-date">Payment Date</Label>
                            <Input id="cpay-date" v-model="paymentForm.payment_date" type="date" required />
                            <InputError :message="paymentForm.errors.payment_date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="cpay-amount">Amount ({{ currencyCode }})</Label>
                            <Input
                                id="cpay-amount"
                                v-model="paymentForm.amount"
                                type="number"
                                step="0.01"
                                min="0.01"
                                :max="invoice.balance_due"
                                required
                            />
                            <InputError :message="paymentForm.errors.amount" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-1.5">
                            <Label for="cpay-method">Payment Method</Label>
                            <select
                                id="cpay-method"
                                v-model="paymentForm.payment_method"
                                required
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option v-for="option in paymentMethods" :key="option.value" :value="option.value">
                                    {{ option.label }}
                                </option>
                            </select>
                            <InputError :message="paymentForm.errors.payment_method" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="cpay-reference">Reference Number (Optional)</Label>
                            <Input
                                id="cpay-reference"
                                v-model="paymentForm.reference_number"
                                maxlength="100"
                                placeholder="Bank ref, giro #, cheque #..."
                            />
                            <InputError :message="paymentForm.errors.reference_number" />
                        </div>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="cpay-notes">Notes (Optional)</Label>
                        <textarea
                            id="cpay-notes"
                            v-model="paymentForm.notes"
                            rows="2"
                            maxlength="2000"
                            placeholder="Optional payment note..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="paymentForm.errors.notes" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="showRecordPaymentDialog = false">Cancel</Button>
                        <Button type="submit" :disabled="paymentForm.processing">Save Payment</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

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
                        }}) will recalculate the paid amount and status of {{ invoice.invoice_number }}.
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
                        <Label for="cpay-void-reason">Void Reason (Required)</Label>
                        <textarea
                            id="cpay-void-reason"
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
