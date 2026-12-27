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
    FilePlus2,
    Lock,
    PackagePlus,
    Send,
    ThumbsDown,
    ThumbsUp,
    XCircle,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface SupplierRef {
    id: number;
    code: string;
    name: string;
    contact_person: string | null;
    phone: string | null;
    email: string | null;
    payment_terms_days: number;
    is_active: boolean;
}

interface WarehouseRef {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface PurchaseOrderItemRow {
    id: number;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    ordered_qty: number;
    received_qty: number;
    remaining_qty: number;
    unit_price: string;
    line_total: string;
    notes: string | null;
}

interface PurchaseOrderSummary {
    items_count: number;
    total_ordered_qty: number;
    total_received_qty: number;
    total_remaining_qty: number;
}

interface LinkedGoodsReceiptRow {
    id: number;
    receipt_number: string;
    received_date: string | null;
    supplier_delivery_note: string | null;
    status: string;
    status_label: string;
    items_count: number;
    total_quantity: number;
    creator_name: string;
    posted_by: string | null;
    posted_at: string | null;
}

interface LinkedSupplierInvoiceRow {
    id: number;
    invoice_number: string;
    supplier_invoice_number: string;
    invoice_date: string | null;
    due_date: string | null;
    grand_total: string;
    paid_amount: string;
    balance_due: string;
    status: string;
    status_label: string;
    is_overdue: boolean;
    creator_name: string;
}

interface PurchaseOrderDetail {
    id: number;
    po_number: string;
    status: 'draft' | 'pending_approval' | 'approved' | 'partially_received' | 'received' | 'closed' | 'rejected' | 'cancelled';
    status_label: string;
    order_date: string | null;
    expected_delivery_date: string | null;
    payment_terms_days: number;
    tax_rate: string;
    subtotal: string;
    tax_amount: string;
    grand_total: string;
    notes: string | null;
    supplier: SupplierRef | null;
    warehouse: WarehouseRef | null;
    created_by: string;
    created_at: string | null;
    submitted_by: string | null;
    submitted_at: string | null;
    approved_by: string | null;
    approved_at: string | null;
    rejected_by: string | null;
    rejected_at: string | null;
    rejection_reason: string | null;
    closed_by: string | null;
    closed_at: string | null;
    close_reason: string | null;
    cancelled_by: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    summary: PurchaseOrderSummary;
    items: PurchaseOrderItemRow[];
    goods_receipts: LinkedGoodsReceiptRow[];
    has_unbilled_posted_gr: boolean;
    supplier_invoices: LinkedSupplierInvoiceRow[];
}

const props = defineProps<{
    purchaseOrder: PurchaseOrderDetail;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Purchase Orders',
        href: '/procurement/purchase-orders',
    },
    {
        title: props.purchaseOrder.po_number,
        href: `/procurement/purchase-orders/${props.purchaseOrder.id}`,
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

const hasWarehouseAccess = computed(() => canAccessWarehouse(props.purchaseOrder.warehouse?.id));

const canManageDraft = computed(() => props.purchaseOrder.status === 'draft' && can('purchase-orders.create') && hasWarehouseAccess.value);

const canApproveOrReject = computed(
    () => props.purchaseOrder.status === 'pending_approval' && can('purchase-orders.approve') && hasWarehouseAccess.value,
);

const canCancelApproved = computed(
    () =>
        props.purchaseOrder.status === 'approved' &&
        props.purchaseOrder.summary.total_received_qty === 0 &&
        can('purchase-orders.cancel') &&
        hasWarehouseAccess.value,
);

const canCloseShort = computed(() => props.purchaseOrder.status === 'partially_received' && can('purchase-orders.close') && hasWarehouseAccess.value);

const canCreateGoodsReceipt = computed(
    () => ['approved', 'partially_received'].includes(props.purchaseOrder.status) && can('goods-receipts.create') && hasWarehouseAccess.value,
);

const canCreateSupplierInvoice = computed(() => props.purchaseOrder.has_unbilled_posted_gr && can('supplier-invoices.create'));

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
        case 'void':
            return 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300';
        default:
            return 'bg-muted text-muted-foreground';
    }
};

const goodsReceiptBadgeClass = (status: string): string => {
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

const receiveProgressPercent = computed(() => {
    if (props.purchaseOrder.summary.total_ordered_qty <= 0) {
        return 0;
    }
    return Math.min(100, Math.round((props.purchaseOrder.summary.total_received_qty / props.purchaseOrder.summary.total_ordered_qty) * 100));
});

const showSubmitDialog = ref(false);
const showCancelDraftDialog = ref(false);
const showApproveDialog = ref(false);
const showRejectDialog = ref(false);
const showCancelPoDialog = ref(false);
const showCloseShortDialog = ref(false);
const actionProcessing = ref(false);

const cancelDraftForm = useForm({
    cancellation_reason: '',
});

const rejectForm = useForm({
    rejection_reason: '',
});

const cancelPoForm = useForm({
    cancellation_reason: '',
});

const closeShortForm = useForm({
    close_reason: '',
});

const anyReasonDialogOpen = computed(
    () => showCancelDraftDialog.value || showRejectDialog.value || showCancelPoDialog.value || showCloseShortDialog.value,
);

const otherFormErrors = (errors: Record<string, string | undefined>, excludeKey: string): string[] => {
    return Object.entries(errors)
        .filter(([key, value]) => key !== excludeKey && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
};

const confirmSubmit = (): void => {
    actionProcessing.value = true;
    router.post(
        route('procurement.purchase-orders.submit', { purchaseOrder: props.purchaseOrder.id }),
        {},
        {
            onFinish: () => {
                actionProcessing.value = false;
                showSubmitDialog.value = false;
            },
        },
    );
};

const confirmCancelDraft = (): void => {
    cancelDraftForm.post(route('procurement.purchase-orders.cancel-draft', { purchaseOrder: props.purchaseOrder.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showCancelDraftDialog.value = false;
            cancelDraftForm.reset();
            cancelDraftForm.clearErrors();
        },
    });
};

const confirmApprove = (): void => {
    actionProcessing.value = true;
    router.post(
        route('procurement.purchase-orders.approve', { purchaseOrder: props.purchaseOrder.id }),
        {},
        {
            onFinish: () => {
                actionProcessing.value = false;
                showApproveDialog.value = false;
            },
        },
    );
};

const confirmReject = (): void => {
    rejectForm.post(route('procurement.purchase-orders.reject', { purchaseOrder: props.purchaseOrder.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showRejectDialog.value = false;
            rejectForm.reset();
            rejectForm.clearErrors();
        },
    });
};

const confirmCancelPo = (): void => {
    cancelPoForm.post(route('procurement.purchase-orders.cancel', { purchaseOrder: props.purchaseOrder.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showCancelPoDialog.value = false;
            cancelPoForm.reset();
            cancelPoForm.clearErrors();
        },
    });
};

const confirmCloseShort = (): void => {
    closeShortForm.post(route('procurement.purchase-orders.close', { purchaseOrder: props.purchaseOrder.id }), {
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
        case 'pending_approval':
            return 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'approved':
            return 'bg-sky-100 text-sky-800 dark:bg-sky-950/60 dark:text-sky-300';
        case 'partially_received':
            return 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950/60 dark:text-indigo-300';
        case 'received':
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
    <Head :title="`Purchase Order ${purchaseOrder.po_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-3">
                        <Button as-child variant="outline" size="sm">
                            <Link :href="route('procurement.purchase-orders.index')">
                                <ArrowLeft class="mr-1.5 h-4 w-4" />
                                Back
                            </Link>
                        </Button>
                        <h1 class="font-mono text-2xl font-semibold tracking-tight">{{ purchaseOrder.po_number }}</h1>
                        <span :class="['inline-flex rounded-full px-3 py-1 text-xs font-medium', statusBadgeClass(purchaseOrder.status)]">
                            {{ purchaseOrder.status_label }}
                        </span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <span class="font-medium text-foreground">{{ purchaseOrder.supplier?.name }}</span>
                        <span class="font-mono text-xs">({{ purchaseOrder.supplier?.code }})</span>
                        <span
                            v-if="purchaseOrder.supplier && !purchaseOrder.supplier.is_active"
                            class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            Inactive
                        </span>
                        <span>•</span>
                        <span class="font-mono font-medium text-foreground">{{ purchaseOrder.warehouse?.code }}</span>
                        <span>({{ purchaseOrder.warehouse?.name }})</span>
                        <span
                            v-if="purchaseOrder.warehouse && !purchaseOrder.warehouse.is_active"
                            class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            Inactive
                        </span>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="canManageDraft" as-child variant="outline" size="sm">
                        <Link :href="route('procurement.purchase-orders.edit', { purchaseOrder: purchaseOrder.id })">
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

                    <Button v-if="canManageDraft" size="sm" @click="showSubmitDialog = true">
                        <Send class="mr-1.5 h-4 w-4" />
                        Submit for Approval
                    </Button>

                    <Button
                        v-if="canApproveOrReject"
                        variant="destructive"
                        size="sm"
                        @click="
                            rejectForm.clearErrors();
                            showRejectDialog = true;
                        "
                    >
                        <ThumbsDown class="mr-1.5 h-4 w-4" />
                        Reject
                    </Button>

                    <Button v-if="canApproveOrReject" size="sm" @click="showApproveDialog = true">
                        <ThumbsUp class="mr-1.5 h-4 w-4" />
                        Approve
                    </Button>

                    <Button v-if="canCreateGoodsReceipt" as-child size="sm">
                        <Link :href="route('procurement.goods-receipts.create', { purchase_order_id: purchaseOrder.id })">
                            <PackagePlus class="mr-1.5 h-4 w-4" />
                            Receive Goods
                        </Link>
                    </Button>

                    <Button
                        v-if="canCancelApproved"
                        variant="destructive"
                        size="sm"
                        @click="
                            cancelPoForm.clearErrors();
                            showCancelPoDialog = true;
                        "
                    >
                        <XCircle class="mr-1.5 h-4 w-4" />
                        Cancel PO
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
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">{{ purchaseOrder.summary.total_ordered_qty }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Received Qty</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">
                            {{ purchaseOrder.summary.total_received_qty }}
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Remaining Qty</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">{{ purchaseOrder.summary.total_remaining_qty }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Subtotal (DPP)</div>
                        <div class="mt-1 font-mono text-lg font-semibold tabular-nums">
                            {{ formatCurrency(purchaseOrder.subtotal, currencyCode) }}
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Tax ({{ purchaseOrder.tax_rate }}%)</div>
                        <div class="mt-1 font-mono text-lg font-semibold tabular-nums">
                            {{ formatCurrency(purchaseOrder.tax_amount, currencyCode) }}
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Grand Total</div>
                        <div class="mt-1 font-mono text-lg font-semibold tabular-nums">
                            {{ formatCurrency(purchaseOrder.grand_total, currencyCode) }}
                        </div>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardContent class="p-4">
                    <div class="flex items-center justify-between text-sm">
                        <span class="font-medium">Receive Progress</span>
                        <span class="font-mono text-xs text-muted-foreground">
                            {{ purchaseOrder.summary.total_received_qty }} / {{ purchaseOrder.summary.total_ordered_qty }} units ({{
                                receiveProgressPercent
                            }}%)
                        </span>
                    </div>
                    <div class="mt-2 h-2 w-full overflow-hidden rounded-full bg-muted">
                        <div class="h-full rounded-full bg-emerald-600 transition-all" :style="{ width: `${receiveProgressPercent}%` }" />
                    </div>
                </CardContent>
            </Card>

            <div class="grid gap-6 lg:grid-cols-3">
                <Card class="lg:col-span-2">
                    <CardHeader>
                        <CardTitle class="text-base">Order Information</CardTitle>
                        <CardDescription>Snapshot supplier payment terms, delivery schedule, notes, and closure reasons.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4 text-sm">
                        <div class="grid gap-4 sm:grid-cols-3">
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Order Date</div>
                                <div class="mt-1 font-mono font-medium">{{ purchaseOrder.order_date || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Expected Delivery</div>
                                <div class="mt-1 font-mono font-medium">{{ purchaseOrder.expected_delivery_date || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Payment Terms (Snapshot)</div>
                                <div class="mt-1 font-medium">{{ formatPaymentTerms(purchaseOrder.payment_terms_days) }}</div>
                            </div>
                        </div>

                        <div v-if="purchaseOrder.supplier" class="grid gap-4 border-t pt-4 sm:grid-cols-3">
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Contact Person</div>
                                <div class="mt-1">{{ purchaseOrder.supplier.contact_person || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Phone</div>
                                <div class="mt-1 font-mono">{{ purchaseOrder.supplier.phone || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Email</div>
                                <div class="mt-1">{{ purchaseOrder.supplier.email || '—' }}</div>
                            </div>
                        </div>

                        <div class="border-t pt-4">
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Notes</div>
                            <p class="mt-1 whitespace-pre-wrap">{{ purchaseOrder.notes || 'No notes provided.' }}</p>
                        </div>

                        <div
                            v-if="purchaseOrder.status === 'rejected'"
                            class="rounded-md border border-rose-200 bg-rose-50/70 p-3 dark:border-rose-900 dark:bg-rose-950/30"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-rose-700 dark:text-rose-300">Rejection Reason</div>
                            <p class="mt-1 whitespace-pre-wrap text-rose-900 dark:text-rose-200">
                                {{ purchaseOrder.rejection_reason || 'No rejection reason recorded.' }}
                            </p>
                        </div>

                        <div
                            v-if="purchaseOrder.status === 'cancelled'"
                            class="rounded-md border border-zinc-300 bg-zinc-100/80 p-3 dark:border-zinc-700 dark:bg-zinc-900/50"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-zinc-700 dark:text-zinc-300">Cancellation Reason</div>
                            <p class="mt-1 whitespace-pre-wrap">
                                {{ purchaseOrder.cancellation_reason || 'No cancellation reason recorded.' }}
                            </p>
                        </div>

                        <div
                            v-if="purchaseOrder.status === 'closed'"
                            class="rounded-md border border-slate-300 bg-slate-100/80 p-3 dark:border-slate-700 dark:bg-slate-900/50"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-slate-700 dark:text-slate-300">Close Short Reason</div>
                            <p class="mt-1 whitespace-pre-wrap">
                                {{ purchaseOrder.close_reason || 'No close reason recorded.' }}
                            </p>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Lifecycle Timeline</CardTitle>
                        <CardDescription>Recorded actors and timestamps across the PO workflow.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-3 text-sm">
                        <div class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium">Created (Draft)</div>
                                <div class="text-xs text-muted-foreground">{{ purchaseOrder.created_by }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(purchaseOrder.created_at) }}</div>
                        </div>

                        <div v-if="purchaseOrder.submitted_at" class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium">Submitted for Approval</div>
                                <div class="text-xs text-muted-foreground">{{ purchaseOrder.submitted_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(purchaseOrder.submitted_at) }}</div>
                        </div>

                        <div v-if="purchaseOrder.approved_at" class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium text-sky-700 dark:text-sky-400">Approved</div>
                                <div class="text-xs text-muted-foreground">{{ purchaseOrder.approved_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(purchaseOrder.approved_at) }}</div>
                        </div>

                        <div v-if="purchaseOrder.rejected_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-rose-700 dark:text-rose-400">Rejected</div>
                                <div class="text-xs text-muted-foreground">{{ purchaseOrder.rejected_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(purchaseOrder.rejected_at) }}</div>
                        </div>

                        <div v-if="purchaseOrder.closed_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-slate-700 dark:text-slate-300">Closed Short</div>
                                <div class="text-xs text-muted-foreground">{{ purchaseOrder.closed_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(purchaseOrder.closed_at) }}</div>
                        </div>

                        <div v-if="purchaseOrder.cancelled_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-zinc-700 dark:text-zinc-300">Cancelled</div>
                                <div class="text-xs text-muted-foreground">{{ purchaseOrder.cancelled_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(purchaseOrder.cancelled_at) }}</div>
                        </div>

                        <div
                            v-if="!purchaseOrder.submitted_at && !purchaseOrder.cancelled_at"
                            class="flex items-start justify-between gap-2 text-muted-foreground"
                        >
                            <div>
                                <div class="font-medium">Submitted for Approval</div>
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
                    <CardDescription>Unit prices are net purchase prices before tax (DPP).</CardDescription>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">SKU &amp; Product</th>
                                    <th class="px-4 py-3">UoM</th>
                                    <th class="px-4 py-3 text-right">Ordered</th>
                                    <th class="px-4 py-3 text-right">Received</th>
                                    <th class="px-4 py-3 text-right">Remaining</th>
                                    <th class="px-4 py-3 text-right">Unit Price (DPP)</th>
                                    <th class="px-4 py-3 text-right">Line Total</th>
                                    <th class="px-4 py-3">Notes</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="item in purchaseOrder.items" :key="item.id">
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
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted/60 px-2 py-0.5 font-mono text-xs">
                                            {{ item.uom_code }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums">{{ item.ordered_qty }}</td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums text-emerald-700 dark:text-emerald-400">
                                        {{ item.received_qty }}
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
                                    <td colspan="6" class="px-4 py-2 text-right text-xs font-medium uppercase text-muted-foreground">
                                        Subtotal (DPP)
                                    </td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">
                                        {{ formatCurrency(purchaseOrder.subtotal, currencyCode) }}
                                    </td>
                                    <td />
                                </tr>
                                <tr>
                                    <td colspan="6" class="px-4 py-2 text-right text-xs font-medium uppercase text-muted-foreground">
                                        Tax / PPN ({{ purchaseOrder.tax_rate }}%)
                                    </td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">
                                        {{ formatCurrency(purchaseOrder.tax_amount, currencyCode) }}
                                    </td>
                                    <td />
                                </tr>
                                <tr class="border-t">
                                    <td colspan="6" class="px-4 py-3 text-right text-xs font-semibold uppercase">Grand Total</td>
                                    <td class="px-4 py-3 text-right font-mono text-base font-semibold tabular-nums">
                                        {{ formatCurrency(purchaseOrder.grand_total, currencyCode) }}
                                    </td>
                                    <td />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <CardTitle class="text-base">Linked Goods Receipts</CardTitle>
                        <CardDescription>Warehouse deliveries recorded against this purchase order.</CardDescription>
                    </div>
                    <Button v-if="canCreateGoodsReceipt" as-child variant="outline" size="sm">
                        <Link :href="route('procurement.goods-receipts.create', { purchase_order_id: purchaseOrder.id })">
                            <PackagePlus class="mr-1.5 h-4 w-4" />
                            Create GR
                        </Link>
                    </Button>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">GR #</th>
                                    <th class="px-4 py-3">Received Date</th>
                                    <th class="px-4 py-3">Delivery Note</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Items</th>
                                    <th class="px-4 py-3 text-right">Total Qty</th>
                                    <th class="px-4 py-3">Created By</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="purchaseOrder.goods_receipts.length === 0">
                                    <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">
                                        No goods receipts recorded for this purchase order yet.
                                    </td>
                                </tr>
                                <tr v-for="gr in purchaseOrder.goods_receipts" :key="gr.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <Link
                                            v-if="can('goods-receipts.view')"
                                            :href="route('procurement.goods-receipts.show', { goodsReceipt: gr.id })"
                                            class="inline-flex rounded-md border border-input bg-background px-2 py-0.5 font-mono text-xs font-medium text-primary transition-colors hover:bg-accent"
                                        >
                                            {{ gr.receipt_number }}
                                        </Link>
                                        <span v-else class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ gr.receipt_number }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ gr.received_date || '—' }}</td>
                                    <td class="px-4 py-3 text-xs">{{ gr.supplier_delivery_note || '—' }}</td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span
                                            :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', goodsReceiptBadgeClass(gr.status)]"
                                        >
                                            {{ gr.status_label }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">{{ gr.items_count }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums">{{ gr.total_quantity }}</td>
                                    <td class="px-4 py-3 text-xs">{{ gr.creator_name }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Link
                                            v-if="can('goods-receipts.view')"
                                            :href="route('procurement.goods-receipts.show', { goodsReceipt: gr.id })"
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
                <CardHeader class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <CardTitle class="text-base">Linked Supplier Invoices</CardTitle>
                        <CardDescription>Accounts payable invoices matched against posted goods receipts for this purchase order.</CardDescription>
                    </div>
                    <Button v-if="canCreateSupplierInvoice" as-child variant="outline" size="sm">
                        <Link :href="route('procurement.supplier-invoices.create', { purchase_order_id: purchaseOrder.id })">
                            <FilePlus2 class="mr-1.5 h-4 w-4" />
                            Create Invoice
                        </Link>
                    </Button>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">Invoice #</th>
                                    <th class="px-4 py-3">Supplier Inv #</th>
                                    <th class="px-4 py-3">Invoice Date</th>
                                    <th class="px-4 py-3">Due Date</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Grand Total</th>
                                    <th class="px-4 py-3 text-right">Balance Due</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="purchaseOrder.supplier_invoices.length === 0">
                                    <td colspan="8" class="px-4 py-8 text-center text-muted-foreground">
                                        No supplier invoices recorded for this purchase order yet.
                                    </td>
                                </tr>
                                <tr v-for="inv in purchaseOrder.supplier_invoices" :key="inv.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <Link
                                            v-if="can('supplier-invoices.view')"
                                            :href="route('procurement.supplier-invoices.show', { supplierInvoice: inv.id })"
                                            class="inline-flex rounded-md border border-input bg-background px-2 py-0.5 font-mono text-xs font-medium text-primary transition-colors hover:bg-accent"
                                        >
                                            {{ inv.invoice_number }}
                                        </Link>
                                        <span v-else class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ inv.invoice_number }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ inv.supplier_invoice_number }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ inv.invoice_date || '—' }}</td>
                                    <td
                                        :class="[
                                            'whitespace-nowrap px-4 py-3 font-mono text-xs',
                                            inv.is_overdue ? 'font-semibold text-rose-600 dark:text-rose-400' : '',
                                        ]"
                                    >
                                        {{ inv.due_date || '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span
                                                :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', invoiceBadgeClass(inv.status)]"
                                            >
                                                {{ inv.status_label }}
                                            </span>
                                            <span
                                                v-if="inv.is_overdue"
                                                class="inline-flex rounded-full bg-rose-100 px-2.5 py-0.5 text-xs font-medium text-rose-800 dark:bg-rose-950/70 dark:text-rose-300"
                                            >
                                                Overdue
                                            </span>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">
                                        {{ formatCurrency(inv.grand_total, currencyCode) }}
                                    </td>
                                    <td
                                        :class="[
                                            'whitespace-nowrap px-4 py-3 text-right font-mono font-medium tabular-nums',
                                            inv.is_overdue ? 'text-rose-600 dark:text-rose-400' : '',
                                        ]"
                                    >
                                        {{ formatCurrency(inv.balance_due, currencyCode) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Link
                                            v-if="can('supplier-invoices.view')"
                                            :href="route('procurement.supplier-invoices.show', { supplierInvoice: inv.id })"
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

        <Dialog v-model:open="showSubmitDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Submit Purchase Order for Approval?</DialogTitle>
                    <DialogDescription>
                        Submitting {{ purchaseOrder.po_number }} locks the draft and payment terms snapshot ({{
                            formatPaymentTerms(purchaseOrder.payment_terms_days)
                        }}) for manager review.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="showSubmitDialog = false">Keep Draft</Button>
                    <Button :disabled="actionProcessing" @click="confirmSubmit">Confirm Submit</Button>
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
                    <DialogTitle>Cancel Draft Purchase Order?</DialogTitle>
                    <DialogDescription>Cancelling {{ purchaseOrder.po_number }} closes the draft permanently.</DialogDescription>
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
                        <Label for="po-cancel-draft-reason">Cancellation Reason (Optional)</Label>
                        <textarea
                            id="po-cancel-draft-reason"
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

        <Dialog v-model:open="showApproveDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Approve Purchase Order?</DialogTitle>
                    <DialogDescription>
                        Approving {{ purchaseOrder.po_number }} authorizes receiving into {{ purchaseOrder.warehouse?.code }}. Active supplier,
                        warehouse, and product checks will run on confirmation.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="showApproveDialog = false">Not Yet</Button>
                    <Button :disabled="actionProcessing" @click="confirmApprove">Confirm Approve</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="showRejectDialog"
            @update:open="
                (open) => {
                    showRejectDialog = open;
                    if (!open) rejectForm.clearErrors();
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Reject Purchase Order</DialogTitle>
                    <DialogDescription>Rejecting {{ purchaseOrder.po_number }} marks it as terminal Rejected.</DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmReject">
                    <div
                        v-if="otherFormErrors(rejectForm.errors as Record<string, string | undefined>, 'rejection_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li
                                v-for="(msg, index) in otherFormErrors(rejectForm.errors as Record<string, string | undefined>, 'rejection_reason')"
                                :key="index"
                            >
                                {{ msg }}
                            </li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="po-rejection-reason">Rejection Reason (Required)</Label>
                        <textarea
                            id="po-rejection-reason"
                            v-model="rejectForm.rejection_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Explain why this purchase order is being rejected..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="rejectForm.errors.rejection_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="showRejectDialog = false">Cancel</Button>
                        <Button type="submit" variant="destructive" :disabled="rejectForm.processing || !rejectForm.rejection_reason.trim()">
                            Confirm Rejection
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="showCancelPoDialog"
            @update:open="
                (open) => {
                    showCancelPoDialog = open;
                    if (!open) cancelPoForm.clearErrors();
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Cancel Approved Purchase Order</DialogTitle>
                    <DialogDescription>
                        Cancelling {{ purchaseOrder.po_number }} is only allowed when zero units have been received.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmCancelPo">
                    <div
                        v-if="otherFormErrors(cancelPoForm.errors as Record<string, string | undefined>, 'cancellation_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li
                                v-for="(msg, index) in otherFormErrors(
                                    cancelPoForm.errors as Record<string, string | undefined>,
                                    'cancellation_reason',
                                )"
                                :key="index"
                            >
                                {{ msg }}
                            </li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="po-cancel-reason">Cancellation Reason (Required)</Label>
                        <textarea
                            id="po-cancel-reason"
                            v-model="cancelPoForm.cancellation_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Explain why this approved purchase order is being cancelled..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="cancelPoForm.errors.cancellation_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="showCancelPoDialog = false">Keep Open</Button>
                        <Button type="submit" variant="destructive" :disabled="cancelPoForm.processing || !cancelPoForm.cancellation_reason.trim()">
                            Confirm Cancel PO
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
                    <DialogTitle>Close Short Purchase Order</DialogTitle>
                    <DialogDescription>
                        Closing {{ purchaseOrder.po_number }} short stops further receiving of the remaining
                        {{ purchaseOrder.summary.total_remaining_qty }} unit(s). Posted goods receipts remain billable via Supplier Invoice.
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
                        <Label for="po-close-reason">Close Reason (Required)</Label>
                        <textarea
                            id="po-close-reason"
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
