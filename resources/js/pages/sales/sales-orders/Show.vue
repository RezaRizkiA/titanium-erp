<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency, formatPaymentTerms } from '@/lib/formatters';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeft,
    Ban,
    CheckCircle2,
    Edit3,
    Eye,
    Lock,
    ReceiptText,
    Send,
    ShieldAlert,
    ThumbsDown,
    ThumbsUp,
    Truck,
    XCircle,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface CustomerRef {
    id: number;
    code: string;
    name: string;
    contact_person: string | null;
    phone: string | null;
    email: string | null;
    payment_terms_days: number;
    credit_limit: string;
    is_active: boolean;
}

interface WarehouseRef {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface SalesOrderItemRow {
    id: number;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    ordered_qty: number;
    delivered_qty: number;
    remaining_qty: number;
    qty_on_hand: number;
    is_stock_short: boolean;
    unit_price: string;
    purchase_price: string;
    is_below_purchase_price: boolean;
    line_total: string;
    notes: string | null;
}

interface SalesOrderSummary {
    items_count: number;
    total_ordered_qty: number;
    total_delivered_qty: number;
    total_remaining_qty: number;
}

interface CreditSummary {
    credit_limit: string;
    payment_terms_days: number;
    is_cod: boolean;
    unpaid_ar: string;
    active_unpaid_invoices_count: number;
    overdue_invoices_count: number;
    overdue_ar: string;
    unbilled_active_so: string;
    unbilled_closed_so: string;
    current_exposure: string;
    projected_exposure: string;
    triggers: string[];
    can_auto_confirm: boolean;
}

interface ActiveInvoiceRef {
    id: number;
    invoice_number: string;
    status: string;
    status_label: string;
}

interface LinkedDeliveryOrderRow {
    id: number;
    delivery_number: string;
    delivery_date: string | null;
    recipient_name: string | null;
    vehicle_number: string | null;
    status: string;
    status_label: string;
    items_count: number;
    total_quantity: number;
    creator_name: string;
    posted_by: string | null;
    posted_at: string | null;
    active_invoice: ActiveInvoiceRef | null;
}

interface LinkedSalesInvoiceRow {
    id: number;
    invoice_number: string;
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
    posted_by: string | null;
    posted_at: string | null;
}

interface SalesOrderDetail {
    id: number;
    so_number: string;
    customer_po_number: string | null;
    status: 'draft' | 'pending_credit_approval' | 'confirmed' | 'partially_delivered' | 'delivered' | 'closed' | 'rejected' | 'cancelled';
    status_label: string;
    order_date: string | null;
    expected_delivery_date: string | null;
    payment_terms_days: number;
    tax_rate: string;
    subtotal: string;
    tax_amount: string;
    grand_total: string;
    credit_check_triggers: string[];
    credit_limit_snapshot: string | null;
    credit_exposure_snapshot: string | null;
    notes: string | null;
    customer: CustomerRef | null;
    warehouse: WarehouseRef | null;
    created_by: string;
    created_at: string | null;
    submitted_by: string | null;
    submitted_at: string | null;
    confirmed_by: string | null;
    confirmed_at: string | null;
    credit_approved_by: string | null;
    credit_approved_at: string | null;
    credit_override_reason: string | null;
    rejected_by: string | null;
    rejected_at: string | null;
    rejection_reason: string | null;
    closed_by: string | null;
    closed_at: string | null;
    close_reason: string | null;
    cancelled_by: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    summary: SalesOrderSummary;
    items: SalesOrderItemRow[];
    has_unbilled_posted_dos: boolean;
    delivery_orders: LinkedDeliveryOrderRow[];
    sales_invoices: LinkedSalesInvoiceRow[];
}

const props = defineProps<{
    salesOrder: SalesOrderDetail;
    creditSummary: CreditSummary | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Sales Orders',
        href: '/sales/sales-orders',
    },
    {
        title: props.salesOrder.so_number,
        href: `/sales/sales-orders/${props.salesOrder.id}`,
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const canCreateSalesInvoice = computed(() => props.salesOrder.has_unbilled_posted_dos && can('sales-invoices.create'));

const invoiceBadgeClass = (status: string): string => {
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

const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');
const flashSuccess = computed(() => page.props.flash?.success);
const flashError = computed(() => page.props.flash?.error);
const errorMessages = computed(() => {
    const errors = (page.props.errors ?? {}) as Record<string, string | undefined>;
    return Object.values(errors).filter((msg): msg is string => typeof msg === 'string' && msg.length > 0);
});

const canAccessWarehouse = (warehouseId: number | undefined): boolean => {
    if (!warehouseId) {
        return false;
    }

    const scope = page.props.auth?.warehouse_scope;
    if (!scope) {
        return false;
    }

    return scope.has_all_access || scope.warehouse_ids.includes(warehouseId);
};

const hasWarehouseAccess = computed(() => canAccessWarehouse(props.salesOrder.warehouse?.id));

const canManageDraft = computed(() => props.salesOrder.status === 'draft' && can('sales-orders.create') && hasWarehouseAccess.value);

const canApproveOrRejectCredit = computed(
    () => props.salesOrder.status === 'pending_credit_approval' && can('sales-orders.approve-credit') && hasWarehouseAccess.value,
);

const canCancelConfirmed = computed(
    () =>
        props.salesOrder.status === 'confirmed' &&
        props.salesOrder.summary.total_delivered_qty === 0 &&
        can('sales-orders.cancel') &&
        hasWarehouseAccess.value,
);

const canCloseShort = computed(() => props.salesOrder.status === 'partially_delivered' && can('sales-orders.close') && hasWarehouseAccess.value);

const canCreateDeliveryOrder = computed(
    () =>
        (props.salesOrder.status === 'confirmed' || props.salesOrder.status === 'partially_delivered') &&
        can('delivery-orders.create') &&
        hasWarehouseAccess.value,
);

const deliveryOrderBadgeClass = (status: string): string => {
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

const deliveryProgressPercent = computed(() => {
    if (props.salesOrder.summary.total_ordered_qty <= 0) {
        return 0;
    }
    return Math.min(100, Math.round((props.salesOrder.summary.total_delivered_qty / props.salesOrder.summary.total_ordered_qty) * 100));
});

const isPreConfirm = computed(() => props.salesOrder.status === 'draft' || props.salesOrder.status === 'pending_credit_approval');

const displayedCreditTriggers = computed(() =>
    props.salesOrder.status === 'draft' ? (props.creditSummary?.triggers ?? []) : props.salesOrder.credit_check_triggers,
);

const triggerLabel = (trigger: string): string => {
    switch (trigger) {
        case 'over_credit_limit':
            return 'Over Credit Limit';
        case 'has_overdue_invoices':
            return 'Has Overdue Invoices';
        case 'cod_unpaid_balance':
            return 'Unpaid COD Balance';
        default:
            return trigger;
    }
};

const showConfirmDialog = ref(false);
const showCancelDraftDialog = ref(false);
const showApproveCreditDialog = ref(false);
const showRejectCreditDialog = ref(false);
const showCancelSoDialog = ref(false);
const showCloseShortDialog = ref(false);
const actionProcessing = ref(false);

const cancelDraftForm = useForm({
    cancellation_reason: '',
});

const approveCreditForm = useForm({
    credit_override_reason: '',
});

const rejectCreditForm = useForm({
    rejection_reason: '',
});

const cancelSoForm = useForm({
    cancellation_reason: '',
});

const closeShortForm = useForm({
    close_reason: '',
});

const anyReasonDialogOpen = computed(
    () =>
        showCancelDraftDialog.value ||
        showApproveCreditDialog.value ||
        showRejectCreditDialog.value ||
        showCancelSoDialog.value ||
        showCloseShortDialog.value,
);

const otherFormErrors = (errors: Record<string, string | undefined>, excludeKey: string): string[] => {
    return Object.entries(errors)
        .filter(([key, value]) => key !== excludeKey && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
};

const confirmOrder = (): void => {
    actionProcessing.value = true;
    router.post(
        route('sales.sales-orders.confirm', { salesOrder: props.salesOrder.id }),
        {},
        {
            onFinish: () => {
                actionProcessing.value = false;
                showConfirmDialog.value = false;
            },
        },
    );
};

const confirmCancelDraft = (): void => {
    cancelDraftForm.post(route('sales.sales-orders.cancel-draft', { salesOrder: props.salesOrder.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showCancelDraftDialog.value = false;
            cancelDraftForm.reset();
            cancelDraftForm.clearErrors();
        },
    });
};

const confirmApproveCredit = (): void => {
    approveCreditForm.post(route('sales.sales-orders.approve-credit', { salesOrder: props.salesOrder.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showApproveCreditDialog.value = false;
            approveCreditForm.reset();
            approveCreditForm.clearErrors();
        },
    });
};

const confirmRejectCredit = (): void => {
    rejectCreditForm.post(route('sales.sales-orders.reject-credit', { salesOrder: props.salesOrder.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showRejectCreditDialog.value = false;
            rejectCreditForm.reset();
            rejectCreditForm.clearErrors();
        },
    });
};

const confirmCancelSo = (): void => {
    cancelSoForm.post(route('sales.sales-orders.cancel', { salesOrder: props.salesOrder.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showCancelSoDialog.value = false;
            cancelSoForm.reset();
            cancelSoForm.clearErrors();
        },
    });
};

const confirmCloseShort = (): void => {
    closeShortForm.post(route('sales.sales-orders.close', { salesOrder: props.salesOrder.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showCloseShortDialog.value = false;
            closeShortForm.reset();
            closeShortForm.clearErrors();
        },
    });
};

const formatDateTime = (value: string | null): string => {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString();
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
    <Head :title="`Sales Order ${salesOrder.so_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-3">
                        <Button as-child variant="outline" size="sm">
                            <Link :href="route('sales.sales-orders.index')">
                                <ArrowLeft class="mr-1.5 h-4 w-4" />
                                Back
                            </Link>
                        </Button>
                        <h1 class="font-mono text-2xl font-semibold tracking-tight">{{ salesOrder.so_number }}</h1>
                        <span :class="['inline-flex rounded-full px-3 py-1 text-xs font-medium', statusBadgeClass(salesOrder.status)]">
                            {{ salesOrder.status_label }}
                        </span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <span class="font-medium text-foreground">{{ salesOrder.customer?.name }}</span>
                        <span class="font-mono text-xs">({{ salesOrder.customer?.code }})</span>
                        <span
                            v-if="salesOrder.customer && !salesOrder.customer.is_active"
                            class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            Inactive
                        </span>
                        <span v-if="salesOrder.customer_po_number">•</span>
                        <span v-if="salesOrder.customer_po_number" class="font-mono text-xs">PO: {{ salesOrder.customer_po_number }}</span>
                        <span>•</span>
                        <span class="font-mono font-medium text-foreground">{{ salesOrder.warehouse?.code }}</span>
                        <span>({{ salesOrder.warehouse?.name }})</span>
                        <span
                            v-if="salesOrder.warehouse && !salesOrder.warehouse.is_active"
                            class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            Inactive
                        </span>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="canManageDraft" as-child variant="outline" size="sm">
                        <Link :href="route('sales.sales-orders.edit', { salesOrder: salesOrder.id })">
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

                    <Button v-if="canManageDraft" size="sm" @click="showConfirmDialog = true">
                        <Send class="mr-1.5 h-4 w-4" />
                        Confirm SO
                    </Button>

                    <Button
                        v-if="canApproveOrRejectCredit"
                        variant="destructive"
                        size="sm"
                        @click="
                            rejectCreditForm.clearErrors();
                            showRejectCreditDialog = true;
                        "
                    >
                        <ThumbsDown class="mr-1.5 h-4 w-4" />
                        Reject Credit
                    </Button>

                    <Button
                        v-if="canApproveOrRejectCredit"
                        size="sm"
                        @click="
                            approveCreditForm.clearErrors();
                            showApproveCreditDialog = true;
                        "
                    >
                        <ThumbsUp class="mr-1.5 h-4 w-4" />
                        Approve Credit Override
                    </Button>

                    <Button v-if="canCreateDeliveryOrder" as-child size="sm">
                        <Link :href="route('sales.delivery-orders.create', { sales_order_id: salesOrder.id })">
                            <Truck class="mr-1.5 h-4 w-4" />
                            Create Delivery Order
                        </Link>
                    </Button>

                    <Button
                        v-if="canCancelConfirmed"
                        variant="destructive"
                        size="sm"
                        @click="
                            cancelSoForm.clearErrors();
                            showCancelSoDialog = true;
                        "
                    >
                        <XCircle class="mr-1.5 h-4 w-4" />
                        Cancel SO
                    </Button>

                    <Button
                        v-if="canCloseShort"
                        variant="outline"
                        size="sm"
                        @click="
                            closeShortForm.clearErrors();
                            showCloseShortDialog = true;
                        "
                    >
                        <Lock class="mr-1.5 h-4 w-4" />
                        Close Short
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

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-6">
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Ordered Qty</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">{{ salesOrder.summary.total_ordered_qty }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Delivered Qty</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">
                            {{ salesOrder.summary.total_delivered_qty }}
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Remaining Qty</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">{{ salesOrder.summary.total_remaining_qty }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Subtotal (DPP)</div>
                        <div class="mt-1 font-mono text-lg font-semibold tabular-nums">
                            {{ formatCurrency(salesOrder.subtotal, currencyCode) }}
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Tax ({{ salesOrder.tax_rate }}%)</div>
                        <div class="mt-1 font-mono text-lg font-semibold tabular-nums">
                            {{ formatCurrency(salesOrder.tax_amount, currencyCode) }}
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Grand Total</div>
                        <div class="mt-1 font-mono text-lg font-semibold tabular-nums">
                            {{ formatCurrency(salesOrder.grand_total, currencyCode) }}
                        </div>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardContent class="p-4">
                    <div class="flex items-center justify-between text-sm">
                        <span class="font-medium">Delivery Progress</span>
                        <span class="font-mono text-xs text-muted-foreground">
                            {{ salesOrder.summary.total_delivered_qty }} / {{ salesOrder.summary.total_ordered_qty }} units ({{
                                deliveryProgressPercent
                            }}%)
                        </span>
                    </div>
                    <div class="mt-2 h-2 w-full overflow-hidden rounded-full bg-muted">
                        <div class="h-full rounded-full bg-emerald-600 transition-all" :style="{ width: `${deliveryProgressPercent}%` }" />
                    </div>
                </CardContent>
            </Card>

            <Card v-if="creditSummary">
                <CardHeader class="pb-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <CardTitle class="text-base">Credit Control Summary</CardTitle>
                            <CardDescription>
                                Read-only exposure preview alongside snapshots recorded at confirmation or credit override.
                            </CardDescription>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span
                                v-if="creditSummary.is_cod"
                                class="inline-flex rounded-full bg-zinc-100 px-2.5 py-0.5 text-xs font-medium text-zinc-800 dark:bg-zinc-800 dark:text-zinc-200"
                            >
                                COD Customer
                            </span>
                            <span
                                v-else-if="isPreConfirm && creditSummary.can_auto_confirm"
                                class="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-medium text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300"
                            >
                                <CheckCircle2 class="h-3.5 w-3.5" />
                                Within Credit Policy
                            </span>
                            <span
                                v-else-if="isPreConfirm"
                                class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                            >
                                <ShieldAlert class="h-3.5 w-3.5" />
                                Credit Approval Required
                            </span>
                            <span
                                v-else
                                class="inline-flex items-center gap-1 rounded-full bg-zinc-100 px-2.5 py-0.5 text-xs font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                            >
                                {{ creditSummary.can_auto_confirm ? 'Customer Within Limit' : 'Customer Over Limit' }}
                            </span>
                        </div>
                    </div>
                </CardHeader>
                <CardContent class="space-y-4 text-sm">
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Credit Limit</div>
                            <div class="mt-1 font-mono font-semibold tabular-nums">
                                {{ formatCurrency(creditSummary.credit_limit, currencyCode) }}
                            </div>
                        </div>
                        <div>
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Unbilled Active SO</div>
                            <div class="mt-1 font-mono font-semibold tabular-nums">
                                {{ formatCurrency(creditSummary.unbilled_active_so, currencyCode) }}
                            </div>
                        </div>
                        <div>
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Unbilled Closed SO</div>
                            <div class="mt-1 font-mono font-semibold tabular-nums">
                                {{ formatCurrency(creditSummary.unbilled_closed_so, currencyCode) }}
                            </div>
                        </div>
                        <div>
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Unpaid AR</div>
                            <div class="mt-1 font-mono font-semibold tabular-nums">
                                {{ formatCurrency(creditSummary.unpaid_ar, currencyCode) }}
                            </div>
                        </div>
                        <div>
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Overdue AR</div>
                            <div
                                :class="[
                                    'mt-1 font-mono font-semibold tabular-nums',
                                    creditSummary.overdue_invoices_count > 0 ? 'text-rose-600 dark:text-rose-400' : '',
                                ]"
                            >
                                {{ formatCurrency(creditSummary.overdue_ar, currencyCode) }}
                            </div>
                            <div class="text-[11px] text-muted-foreground">
                                {{ creditSummary.overdue_invoices_count }} overdue invoice{{ creditSummary.overdue_invoices_count === 1 ? '' : 's' }}
                            </div>
                        </div>
                        <div>
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Current Exposure</div>
                            <div class="mt-1 font-mono font-semibold tabular-nums">
                                {{ formatCurrency(creditSummary.current_exposure, currencyCode) }}
                            </div>
                        </div>
                        <div>
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Projected Exposure</div>
                            <div class="mt-1 font-mono font-semibold tabular-nums">
                                {{ formatCurrency(creditSummary.projected_exposure, currencyCode) }}
                            </div>
                        </div>
                    </div>

                    <div v-if="displayedCreditTriggers.length > 0" class="flex flex-wrap items-center gap-2 border-t pt-3">
                        <span class="text-xs font-medium uppercase tracking-wider text-muted-foreground">
                            {{ salesOrder.status === 'draft' ? 'Projected Triggers:' : 'Recorded Triggers:' }}
                        </span>
                        <span
                            v-for="trigger in displayedCreditTriggers"
                            :key="trigger"
                            class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                        >
                            <AlertTriangle class="h-3 w-3" />
                            {{ triggerLabel(trigger) }}
                        </span>
                    </div>

                    <div
                        v-if="salesOrder.credit_limit_snapshot !== null || salesOrder.credit_exposure_snapshot !== null"
                        class="border-t pt-3 text-xs text-muted-foreground"
                    >
                        Snapshot at decision: Limit
                        <span class="font-mono font-medium text-foreground">{{
                            formatCurrency(salesOrder.credit_limit_snapshot ?? '0.00', currencyCode)
                        }}</span>
                        • Exposure
                        <span class="font-mono font-medium text-foreground">{{
                            formatCurrency(salesOrder.credit_exposure_snapshot ?? '0.00', currencyCode)
                        }}</span>
                    </div>
                </CardContent>
            </Card>

            <div class="grid gap-6 lg:grid-cols-3">
                <Card class="lg:col-span-2">
                    <CardHeader>
                        <CardTitle class="text-base">Order Information</CardTitle>
                        <CardDescription>Snapshot customer payment terms, delivery schedule, customer PO, notes, and reasons.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4 text-sm">
                        <div class="grid gap-4 sm:grid-cols-4">
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Order Date</div>
                                <div class="mt-1 font-mono font-medium">{{ salesOrder.order_date || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Expected Delivery</div>
                                <div class="mt-1 font-mono font-medium">{{ salesOrder.expected_delivery_date || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Customer PO #</div>
                                <div class="mt-1 font-mono font-medium">{{ salesOrder.customer_po_number || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Payment Terms (Snapshot)</div>
                                <div class="mt-1 font-medium">{{ formatPaymentTerms(salesOrder.payment_terms_days) }}</div>
                            </div>
                        </div>

                        <div v-if="salesOrder.customer" class="grid gap-4 border-t pt-4 sm:grid-cols-3">
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Contact Person</div>
                                <div class="mt-1">{{ salesOrder.customer.contact_person || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Phone</div>
                                <div class="mt-1 font-mono">{{ salesOrder.customer.phone || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Email</div>
                                <div class="mt-1">{{ salesOrder.customer.email || '—' }}</div>
                            </div>
                        </div>

                        <div class="border-t pt-4">
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Notes</div>
                            <p class="mt-1 whitespace-pre-wrap">{{ salesOrder.notes || 'No notes provided.' }}</p>
                        </div>

                        <div
                            v-if="salesOrder.credit_override_reason"
                            class="rounded-md border border-amber-200 bg-amber-50/70 p-3 dark:border-amber-900 dark:bg-amber-950/30"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-amber-800 dark:text-amber-300">Credit Override Reason</div>
                            <p class="mt-1 whitespace-pre-wrap text-amber-900 dark:text-amber-200">{{ salesOrder.credit_override_reason }}</p>
                        </div>

                        <div
                            v-if="salesOrder.status === 'rejected'"
                            class="rounded-md border border-rose-200 bg-rose-50/70 p-3 dark:border-rose-900 dark:bg-rose-950/30"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-rose-700 dark:text-rose-300">Rejection Reason</div>
                            <p class="mt-1 whitespace-pre-wrap text-rose-900 dark:text-rose-200">
                                {{ salesOrder.rejection_reason || 'No rejection reason recorded.' }}
                            </p>
                        </div>

                        <div
                            v-if="salesOrder.status === 'cancelled'"
                            class="rounded-md border border-zinc-300 bg-zinc-100/80 p-3 dark:border-zinc-700 dark:bg-zinc-900/50"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-zinc-700 dark:text-zinc-300">Cancellation Reason</div>
                            <p class="mt-1 whitespace-pre-wrap">
                                {{ salesOrder.cancellation_reason || 'No cancellation reason recorded.' }}
                            </p>
                        </div>

                        <div
                            v-if="salesOrder.status === 'closed'"
                            class="rounded-md border border-slate-300 bg-slate-100/80 p-3 dark:border-slate-700 dark:bg-slate-900/50"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-slate-700 dark:text-slate-300">Close Short Reason</div>
                            <p class="mt-1 whitespace-pre-wrap">
                                {{ salesOrder.close_reason || 'No close reason recorded.' }}
                            </p>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Lifecycle Timeline</CardTitle>
                        <CardDescription>Recorded actors and timestamps across the SO workflow.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-3 text-sm">
                        <div class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium">Created (Draft)</div>
                                <div class="text-xs text-muted-foreground">{{ salesOrder.created_by }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(salesOrder.created_at) }}</div>
                        </div>

                        <div v-if="salesOrder.submitted_at" class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium">Submitted for Confirmation</div>
                                <div class="text-xs text-muted-foreground">{{ salesOrder.submitted_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(salesOrder.submitted_at) }}</div>
                        </div>

                        <div v-if="salesOrder.credit_approved_at" class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium text-amber-700 dark:text-amber-400">Credit Override Approved</div>
                                <div class="text-xs text-muted-foreground">{{ salesOrder.credit_approved_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(salesOrder.credit_approved_at) }}</div>
                        </div>

                        <div v-if="salesOrder.confirmed_at" class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium text-sky-700 dark:text-sky-400">Confirmed</div>
                                <div class="text-xs text-muted-foreground">{{ salesOrder.confirmed_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(salesOrder.confirmed_at) }}</div>
                        </div>

                        <div v-if="salesOrder.rejected_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-rose-700 dark:text-rose-400">Credit Rejected</div>
                                <div class="text-xs text-muted-foreground">{{ salesOrder.rejected_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(salesOrder.rejected_at) }}</div>
                        </div>

                        <div v-if="salesOrder.closed_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-slate-700 dark:text-slate-300">Closed Short</div>
                                <div class="text-xs text-muted-foreground">{{ salesOrder.closed_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(salesOrder.closed_at) }}</div>
                        </div>

                        <div v-if="salesOrder.cancelled_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-zinc-700 dark:text-zinc-300">Cancelled</div>
                                <div class="text-xs text-muted-foreground">{{ salesOrder.cancelled_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(salesOrder.cancelled_at) }}</div>
                        </div>

                        <div
                            v-if="!salesOrder.submitted_at && !salesOrder.cancelled_at"
                            class="flex items-start justify-between gap-2 text-muted-foreground"
                        >
                            <div>
                                <div class="font-medium">Confirmation</div>
                                <div class="text-xs">Pending</div>
                            </div>
                            <div class="text-right text-xs">—</div>
                        </div>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader>
                    <CardTitle class="text-base">Line Items</CardTitle>
                    <CardDescription>Unit prices are net selling prices before tax (DPP) with informational stock and cost warnings.</CardDescription>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">SKU &amp; Product</th>
                                    <th class="px-4 py-3">UoM</th>
                                    <th class="px-4 py-3 text-right">On-Hand</th>
                                    <th class="px-4 py-3 text-right">Ordered</th>
                                    <th class="px-4 py-3 text-right">Delivered</th>
                                    <th class="px-4 py-3 text-right">Remaining</th>
                                    <th class="px-4 py-3 text-right">Unit Price (DPP)</th>
                                    <th class="px-4 py-3 text-right">Line Total</th>
                                    <th class="px-4 py-3">Notes</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="item in salesOrder.items" :key="item.id">
                                    <td class="px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-1.5">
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
                                        <div v-if="item.is_stock_short || item.is_below_purchase_price" class="mt-1 flex flex-wrap gap-1.5">
                                            <span
                                                v-if="item.is_stock_short"
                                                class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                                            >
                                                <AlertTriangle class="h-3 w-3" />
                                                Low stock ({{ item.qty_on_hand }} on hand)
                                            </span>
                                            <span
                                                v-if="item.is_below_purchase_price"
                                                class="inline-flex items-center gap-1 rounded-full bg-rose-100 px-2 py-0.5 text-[11px] font-medium text-rose-800 dark:bg-rose-950/60 dark:text-rose-300"
                                            >
                                                <AlertTriangle class="h-3 w-3" />
                                                Below purchase price ({{ formatCurrency(item.purchase_price, currencyCode) }})
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted/60 px-2 py-0.5 font-mono text-xs">
                                            {{ item.uom_code }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums text-muted-foreground">{{ item.qty_on_hand }}</td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums">{{ item.ordered_qty }}</td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums text-emerald-700 dark:text-emerald-400">
                                        {{ item.delivered_qty }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono font-semibold tabular-nums">{{ item.remaining_qty }}</td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums">
                                        {{ formatCurrency(item.unit_price, currencyCode) }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ formatCurrency(item.line_total, currencyCode) }}
                                    </td>
                                    <td class="px-4 py-3 text-xs text-muted-foreground">{{ item.notes || '—' }}</td>
                                </tr>
                            </tbody>
                            <tfoot class="border-t bg-muted/20 text-sm">
                                <tr>
                                    <td colspan="7" class="px-4 py-2 text-right text-xs font-medium uppercase text-muted-foreground">
                                        Subtotal (DPP)
                                    </td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">
                                        {{ formatCurrency(salesOrder.subtotal, currencyCode) }}
                                    </td>
                                    <td />
                                </tr>
                                <tr>
                                    <td colspan="7" class="px-4 py-2 text-right text-xs font-medium uppercase text-muted-foreground">
                                        Tax / PPN ({{ salesOrder.tax_rate }}%)
                                    </td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">
                                        {{ formatCurrency(salesOrder.tax_amount, currencyCode) }}
                                    </td>
                                    <td />
                                </tr>
                                <tr class="border-t">
                                    <td colspan="7" class="px-4 py-3 text-right text-xs font-semibold uppercase">Grand Total</td>
                                    <td class="px-4 py-3 text-right font-mono text-base font-semibold tabular-nums">
                                        {{ formatCurrency(salesOrder.grand_total, currencyCode) }}
                                    </td>
                                    <td />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="flex flex-row items-center justify-between gap-4 space-y-0">
                    <div>
                        <CardTitle class="text-base">Delivery Orders</CardTitle>
                        <CardDescription>Warehouse dispatches recorded against this sales order.</CardDescription>
                    </div>
                    <Button v-if="canCreateDeliveryOrder" as-child variant="outline" size="sm">
                        <Link :href="route('sales.delivery-orders.create', { sales_order_id: salesOrder.id })">
                            <Truck class="mr-1.5 h-4 w-4" />
                            Create Delivery Order
                        </Link>
                    </Button>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">DO #</th>
                                    <th class="px-4 py-3">Delivery Date</th>
                                    <th class="px-4 py-3">Recipient / Vehicle</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Items</th>
                                    <th class="px-4 py-3 text-right">Total Qty</th>
                                    <th class="px-4 py-3">Created By</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="salesOrder.delivery_orders.length === 0">
                                    <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">
                                        No delivery orders recorded for this sales order yet.
                                    </td>
                                </tr>
                                <tr v-for="doRow in salesOrder.delivery_orders" :key="doRow.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <Link
                                            v-if="can('delivery-orders.view')"
                                            :href="route('sales.delivery-orders.show', { deliveryOrder: doRow.id })"
                                            class="inline-flex rounded-md border border-input bg-background px-2 py-0.5 font-mono text-xs font-medium text-primary transition-colors hover:bg-accent"
                                        >
                                            {{ doRow.delivery_number }}
                                        </Link>
                                        <span v-else class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ doRow.delivery_number }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ doRow.delivery_date || '—' }}</td>
                                    <td class="px-4 py-3 text-xs">
                                        <div>{{ doRow.recipient_name || '—' }}</div>
                                        <div v-if="doRow.vehicle_number" class="font-mono text-[11px] text-muted-foreground">
                                            {{ doRow.vehicle_number }}
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                deliveryOrderBadgeClass(doRow.status),
                                            ]"
                                        >
                                            {{ doRow.status_label }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">{{ doRow.items_count }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ doRow.total_quantity }}
                                    </td>
                                    <td class="px-4 py-3 text-xs">{{ doRow.creator_name }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Link
                                            v-if="can('delivery-orders.view')"
                                            :href="route('sales.delivery-orders.show', { deliveryOrder: doRow.id })"
                                            class="inline-flex items-center gap-1.5 rounded-md border border-input bg-background px-2.5 py-1.5 text-xs font-medium transition-colors hover:bg-accent hover:text-accent-foreground"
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
                <CardHeader class="flex flex-row items-center justify-between gap-4 space-y-0">
                    <div>
                        <CardTitle class="text-base">Sales Invoices</CardTitle>
                        <CardDescription>Customer invoices issued against posted delivery orders from this sales order.</CardDescription>
                    </div>
                    <Button v-if="canCreateSalesInvoice" as-child variant="outline" size="sm">
                        <Link :href="route('sales.sales-invoices.create', { sales_order_id: salesOrder.id })">
                            <ReceiptText class="mr-1.5 h-4 w-4" />
                            Create Sales Invoice
                        </Link>
                    </Button>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">Invoice #</th>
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
                                <tr v-if="salesOrder.sales_invoices.length === 0">
                                    <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">
                                        No sales invoices created for this sales order yet.
                                    </td>
                                </tr>
                                <tr v-for="invRow in salesOrder.sales_invoices" :key="invRow.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <Link
                                            v-if="can('sales-invoices.view')"
                                            :href="route('sales.sales-invoices.show', { salesInvoice: invRow.id })"
                                            class="inline-flex rounded-md border border-input bg-background px-2 py-0.5 font-mono text-xs font-medium text-primary transition-colors hover:bg-accent"
                                        >
                                            {{ invRow.invoice_number }}
                                        </Link>
                                        <span v-else class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ invRow.invoice_number }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ invRow.invoice_date || '—' }}</td>
                                    <td
                                        :class="[
                                            'whitespace-nowrap px-4 py-3 font-mono text-xs',
                                            invRow.is_overdue ? 'font-semibold text-rose-600 dark:text-rose-400' : '',
                                        ]"
                                    >
                                        {{ invRow.due_date || '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span
                                                :class="[
                                                    'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                    invoiceBadgeClass(invRow.status),
                                                ]"
                                            >
                                                {{ invRow.status_label }}
                                            </span>
                                            <span
                                                v-if="invRow.is_overdue"
                                                class="inline-flex rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-rose-700 dark:bg-rose-950/70 dark:text-rose-300"
                                            >
                                                Overdue
                                            </span>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">{{ invRow.linked_do_count }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ formatCurrency(invRow.grand_total, currencyCode) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ formatCurrency(invRow.balance_due, currencyCode) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Link
                                            v-if="can('sales-invoices.view')"
                                            :href="route('sales.sales-invoices.show', { salesInvoice: invRow.id })"
                                            class="inline-flex items-center gap-1.5 rounded-md border border-input bg-background px-2.5 py-1.5 text-xs font-medium transition-colors hover:bg-accent hover:text-accent-foreground"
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
        </div>

        <Dialog v-model:open="showConfirmDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Confirm Sales Order?</DialogTitle>
                    <DialogDescription>
                        Confirming {{ salesOrder.so_number }} runs customer credit checks. Orders within policy are auto-confirmed; orders exceeding
                        limits or policy escalate to Pending Credit Approval.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="showConfirmDialog = false">Keep Draft</Button>
                    <Button :disabled="actionProcessing" @click="confirmOrder">Confirm Order</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="showCancelDraftDialog"
            @update:open="
                (open) => {
                    showCancelDraftDialog = open;
                    if (!open) cancelDraftForm.clearErrors();
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Cancel Draft Sales Order?</DialogTitle>
                    <DialogDescription>Cancelling {{ salesOrder.so_number }} closes the draft permanently.</DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmCancelDraft">
                    <div
                        v-if="otherFormErrors(cancelDraftForm.errors as Record<string, string | undefined>, 'cancellation_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li
                                v-for="(msg, index) in otherFormErrors(
                                    cancelDraftForm.errors as Record<string, string | undefined>,
                                    'cancellation_reason',
                                )"
                                :key="index"
                            >
                                {{ msg }}
                            </li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="so-cancel-draft-reason">Cancellation Reason (Optional)</Label>
                        <textarea
                            id="so-cancel-draft-reason"
                            v-model="cancelDraftForm.cancellation_reason"
                            rows="3"
                            maxlength="500"
                            placeholder="Optional note explaining why this draft is cancelled..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="cancelDraftForm.errors.cancellation_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="showCancelDraftDialog = false">Keep Draft</Button>
                        <Button type="submit" variant="destructive" :disabled="cancelDraftForm.processing">Cancel Draft</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="showApproveCreditDialog"
            @update:open="
                (open) => {
                    showApproveCreditDialog = open;
                    if (!open) approveCreditForm.clearErrors();
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Approve Credit Override</DialogTitle>
                    <DialogDescription>
                        Approving {{ salesOrder.so_number }} re-evaluates customer credit exposure under lock and transitions the order to Confirmed.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmApproveCredit">
                    <div
                        v-if="otherFormErrors(approveCreditForm.errors as Record<string, string | undefined>, 'credit_override_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li
                                v-for="(msg, index) in otherFormErrors(
                                    approveCreditForm.errors as Record<string, string | undefined>,
                                    'credit_override_reason',
                                )"
                                :key="index"
                            >
                                {{ msg }}
                            </li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="so-credit-override-reason">Credit Override Reason (Required)</Label>
                        <textarea
                            id="so-credit-override-reason"
                            v-model="approveCreditForm.credit_override_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Explain the justification for approving this credit override..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="approveCreditForm.errors.credit_override_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="showApproveCreditDialog = false">Cancel</Button>
                        <Button type="submit" :disabled="approveCreditForm.processing || !approveCreditForm.credit_override_reason.trim()">
                            Confirm Override
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="showRejectCreditDialog"
            @update:open="
                (open) => {
                    showRejectCreditDialog = open;
                    if (!open) rejectCreditForm.clearErrors();
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Reject Credit Approval</DialogTitle>
                    <DialogDescription>Rejecting {{ salesOrder.so_number }} marks it as terminal Rejected.</DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmRejectCredit">
                    <div
                        v-if="otherFormErrors(rejectCreditForm.errors as Record<string, string | undefined>, 'rejection_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li
                                v-for="(msg, index) in otherFormErrors(
                                    rejectCreditForm.errors as Record<string, string | undefined>,
                                    'rejection_reason',
                                )"
                                :key="index"
                            >
                                {{ msg }}
                            </li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="so-rejection-reason">Rejection Reason (Required)</Label>
                        <textarea
                            id="so-rejection-reason"
                            v-model="rejectCreditForm.rejection_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Explain why credit approval is rejected..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="rejectCreditForm.errors.rejection_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="showRejectCreditDialog = false">Cancel</Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            :disabled="rejectCreditForm.processing || !rejectCreditForm.rejection_reason.trim()"
                        >
                            Confirm Rejection
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="showCancelSoDialog"
            @update:open="
                (open) => {
                    showCancelSoDialog = open;
                    if (!open) cancelSoForm.clearErrors();
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Cancel Confirmed Sales Order</DialogTitle>
                    <DialogDescription>Cancelling {{ salesOrder.so_number }} is only allowed when zero units have been delivered.</DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmCancelSo">
                    <div
                        v-if="otherFormErrors(cancelSoForm.errors as Record<string, string | undefined>, 'cancellation_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li
                                v-for="(msg, index) in otherFormErrors(
                                    cancelSoForm.errors as Record<string, string | undefined>,
                                    'cancellation_reason',
                                )"
                                :key="index"
                            >
                                {{ msg }}
                            </li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="so-cancel-reason">Cancellation Reason (Required)</Label>
                        <textarea
                            id="so-cancel-reason"
                            v-model="cancelSoForm.cancellation_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Explain why this confirmed sales order is being cancelled..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="cancelSoForm.errors.cancellation_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="showCancelSoDialog = false">Keep Open</Button>
                        <Button type="submit" variant="destructive" :disabled="cancelSoForm.processing || !cancelSoForm.cancellation_reason.trim()">
                            Confirm Cancel SO
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="showCloseShortDialog"
            @update:open="
                (open) => {
                    showCloseShortDialog = open;
                    if (!open) closeShortForm.clearErrors();
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Close Short Sales Order</DialogTitle>
                    <DialogDescription>
                        Closing {{ salesOrder.so_number }} short stops further deliveries of the remaining
                        {{ salesOrder.summary.total_remaining_qty }} unit(s).
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmCloseShort">
                    <div
                        v-if="otherFormErrors(closeShortForm.errors as Record<string, string | undefined>, 'close_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li
                                v-for="(msg, index) in otherFormErrors(closeShortForm.errors as Record<string, string | undefined>, 'close_reason')"
                                :key="index"
                            >
                                {{ msg }}
                            </li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="so-close-reason">Close Reason (Required)</Label>
                        <textarea
                            id="so-close-reason"
                            v-model="closeShortForm.close_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Explain why the remaining balance will not be delivered..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="closeShortForm.errors.close_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="showCloseShortDialog = false">Keep Open</Button>
                        <Button type="submit" :disabled="closeShortForm.processing || !closeShortForm.close_reason.trim()">
                            Confirm Close Short
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
