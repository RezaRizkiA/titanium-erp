<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency } from '@/lib/formatters';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { AlertTriangle, ArrowLeft, Ban, CheckCircle2, Edit3, PackageCheck, Undo2, XCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface SupplierRef {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface PurchaseOrderRef {
    id: number;
    po_number: string;
    status: string;
    status_label: string;
    supplier: SupplierRef | null;
}

interface WarehouseRef {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface GoodsReceiptItemRow {
    id: number;
    purchase_order_item_id: number;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    po_ordered_qty: number;
    po_received_qty: number;
    quantity: number;
    unit_cost: string;
    line_total: string;
    notes: string | null;
}

interface ActiveSupplierInvoiceRef {
    id: number;
    invoice_number: string;
    status: string;
    status_label: string;
}

interface GoodsReceiptDetail {
    id: number;
    receipt_number: string;
    status: 'draft' | 'posted' | 'cancelled';
    status_label: string;
    received_date: string | null;
    supplier_delivery_note: string | null;
    notes: string | null;
    purchase_order: PurchaseOrderRef | null;
    warehouse: WarehouseRef | null;
    created_by: string;
    created_at: string | null;
    posted_by: string | null;
    posted_at: string | null;
    cancelled_by: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    summary: {
        items_count: number;
        total_quantity: number;
        total_dpp_value: string;
    };
    active_supplier_invoice: ActiveSupplierInvoiceRef | null;
    items: GoodsReceiptItemRow[];
}

const props = defineProps<{
    goodsReceipt: GoodsReceiptDetail;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Goods Receipts',
        href: '/procurement/goods-receipts',
    },
    {
        title: props.goodsReceipt.receipt_number,
        href: `/procurement/goods-receipts/${props.goodsReceipt.id}`,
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

const hasWarehouseAccess = computed(() => canAccessWarehouse(props.goodsReceipt.warehouse?.id));

const canManageDraft = computed(() => props.goodsReceipt.status === 'draft' && can('goods-receipts.create') && hasWarehouseAccess.value);

const canPost = computed(() => props.goodsReceipt.status === 'draft' && can('goods-receipts.post') && hasWarehouseAccess.value);

const canCancelPosted = computed(
    () =>
        props.goodsReceipt.status === 'posted' &&
        props.goodsReceipt.purchase_order?.status !== 'closed' &&
        props.goodsReceipt.active_supplier_invoice === null &&
        can('goods-receipts.cancel-posted') &&
        hasWarehouseAccess.value,
);

const showPostDialog = ref(false);
const showCancelDraftDialog = ref(false);
const showCancelPostedDialog = ref(false);
const actionProcessing = ref(false);

const cancelDraftForm = useForm({
    cancellation_reason: '',
});

const cancelPostedForm = useForm({
    cancellation_reason: '',
});

const anyReasonDialogOpen = computed(() => showCancelDraftDialog.value || showCancelPostedDialog.value);

const otherFormErrors = (errors: Record<string, string | undefined>, excludeKey: string): string[] => {
    return Object.entries(errors)
        .filter(([key, value]) => key !== excludeKey && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
};

const confirmPost = (): void => {
    actionProcessing.value = true;
    router.post(
        route('procurement.goods-receipts.post', { goodsReceipt: props.goodsReceipt.id }),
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
    cancelDraftForm.post(route('procurement.goods-receipts.cancel', { goodsReceipt: props.goodsReceipt.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showCancelDraftDialog.value = false;
            cancelDraftForm.reset();
            cancelDraftForm.clearErrors();
        },
    });
};

const confirmCancelPosted = (): void => {
    cancelPostedForm.post(route('procurement.goods-receipts.cancel-posted', { goodsReceipt: props.goodsReceipt.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showCancelPostedDialog.value = false;
            cancelPostedForm.reset();
            cancelPostedForm.clearErrors();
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
    <Head :title="`Goods Receipt ${goodsReceipt.receipt_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-3">
                        <Button as-child variant="outline" size="sm">
                            <Link :href="route('procurement.goods-receipts.index')">
                                <ArrowLeft class="mr-1.5 h-4 w-4" />
                                Back
                            </Link>
                        </Button>
                        <h1 class="font-mono text-2xl font-semibold tracking-tight">{{ goodsReceipt.receipt_number }}</h1>
                        <span :class="['inline-flex rounded-full px-3 py-1 text-xs font-medium', statusBadgeClass(goodsReceipt.status)]">
                            {{ goodsReceipt.status_label }}
                        </span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <template v-if="goodsReceipt.purchase_order">
                            <Link
                                v-if="can('purchase-orders.view')"
                                :href="route('procurement.purchase-orders.show', { purchaseOrder: goodsReceipt.purchase_order.id })"
                                class="font-mono font-medium text-primary hover:underline"
                            >
                                {{ goodsReceipt.purchase_order.po_number }}
                            </Link>
                            <span v-else class="font-mono font-medium text-foreground">{{ goodsReceipt.purchase_order.po_number }}</span>
                            <span class="font-medium text-foreground">{{ goodsReceipt.purchase_order.supplier?.name }}</span>
                            <span
                                v-if="goodsReceipt.purchase_order.supplier && !goodsReceipt.purchase_order.supplier.is_active"
                                class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                            >
                                Inactive
                            </span>
                            <span>•</span>
                        </template>
                        <span class="font-mono font-medium text-foreground">{{ goodsReceipt.warehouse?.code }}</span>
                        <span>({{ goodsReceipt.warehouse?.name }})</span>
                        <span
                            v-if="goodsReceipt.warehouse && !goodsReceipt.warehouse.is_active"
                            class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            Inactive
                        </span>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="canManageDraft" as-child variant="outline" size="sm">
                        <Link :href="route('procurement.goods-receipts.edit', { goodsReceipt: goodsReceipt.id })">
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
                        <PackageCheck class="mr-1.5 h-4 w-4" />
                        Post Goods Receipt
                    </Button>

                    <Button
                        v-if="canCancelPosted"
                        variant="destructive"
                        size="sm"
                        @click="
                            cancelPostedForm.clearErrors();
                            showCancelPostedDialog = true;
                        "
                    >
                        <Undo2 class="mr-1.5 h-4 w-4" />
                        Cancel Posted GR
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

            <div class="grid gap-4 sm:grid-cols-3">
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Line Items</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">{{ goodsReceipt.summary.items_count }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Total Received Qty</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">
                            {{ goodsReceipt.summary.total_quantity }}
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Total Valuation (DPP)</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">
                            {{ formatCurrency(goodsReceipt.summary.total_dpp_value, currencyCode) }}
                        </div>
                    </CardContent>
                </Card>
            </div>

            <div class="grid gap-6 lg:grid-cols-3">
                <Card class="lg:col-span-2">
                    <CardHeader>
                        <CardTitle class="text-base">Receipt Information</CardTitle>
                        <CardDescription>Physical delivery reference, notes, and parent purchase order status.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4 text-sm">
                        <div class="grid gap-4 sm:grid-cols-4">
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Received Date</div>
                                <div class="mt-1 font-mono font-medium">{{ goodsReceipt.received_date || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Supplier Delivery Note</div>
                                <div class="mt-1 font-mono font-medium">{{ goodsReceipt.supplier_delivery_note || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Parent PO Status</div>
                                <div class="mt-1 font-medium">{{ goodsReceipt.purchase_order?.status_label || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Billing Status</div>
                                <div class="mt-1">
                                    <template v-if="goodsReceipt.active_supplier_invoice">
                                        <Link
                                            v-if="can('supplier-invoices.view')"
                                            :href="
                                                route('procurement.supplier-invoices.show', {
                                                    supplierInvoice: goodsReceipt.active_supplier_invoice.id,
                                                })
                                            "
                                            class="inline-flex rounded-full bg-blue-100 px-2.5 py-0.5 font-mono text-xs font-medium text-blue-800 transition-colors hover:bg-blue-200 dark:bg-blue-950/60 dark:text-blue-300"
                                        >
                                            {{ goodsReceipt.active_supplier_invoice.invoice_number }}
                                        </Link>
                                        <span
                                            v-else
                                            class="inline-flex rounded-full bg-blue-100 px-2.5 py-0.5 font-mono text-xs font-medium text-blue-800 dark:bg-blue-950/60 dark:text-blue-300"
                                        >
                                            Billed ({{ goodsReceipt.active_supplier_invoice.status_label }})
                                        </span>
                                    </template>
                                    <span
                                        v-else-if="goodsReceipt.status === 'posted'"
                                        class="inline-flex rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                                    >
                                        Unbilled
                                    </span>
                                    <span v-else class="text-muted-foreground">—</span>
                                </div>
                            </div>
                        </div>

                        <div
                            v-if="goodsReceipt.status === 'posted' && goodsReceipt.active_supplier_invoice"
                            class="rounded-md border border-blue-200 bg-blue-50/70 p-3 text-xs text-blue-800 dark:border-blue-900 dark:bg-blue-950/30 dark:text-blue-300"
                        >
                            This goods receipt is currently claimed by active supplier invoice
                            <span class="font-mono font-medium">{{ goodsReceipt.active_supplier_invoice.invoice_number }}</span
                            >. Cancel or void that invoice before reversing this receipt.
                        </div>

                        <div class="border-t pt-4">
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Notes</div>
                            <p class="mt-1 whitespace-pre-wrap">{{ goodsReceipt.notes || 'No notes provided.' }}</p>
                        </div>

                        <div
                            v-if="goodsReceipt.status === 'cancelled'"
                            class="rounded-md border border-zinc-300 bg-zinc-100/80 p-3 dark:border-zinc-700 dark:bg-zinc-900/50"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-zinc-700 dark:text-zinc-300">Cancellation Reason</div>
                            <p class="mt-1 whitespace-pre-wrap">
                                {{ goodsReceipt.cancellation_reason || 'No cancellation reason recorded.' }}
                            </p>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Lifecycle Timeline</CardTitle>
                        <CardDescription>Recorded actors and timestamps for this goods receipt.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-3 text-sm">
                        <div class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium">Created (Draft)</div>
                                <div class="text-xs text-muted-foreground">{{ goodsReceipt.created_by }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(goodsReceipt.created_at) }}</div>
                        </div>

                        <div v-if="goodsReceipt.posted_at" class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium text-emerald-700 dark:text-emerald-400">Posted to Stock Ledger</div>
                                <div class="text-xs text-muted-foreground">{{ goodsReceipt.posted_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(goodsReceipt.posted_at) }}</div>
                        </div>

                        <div v-if="goodsReceipt.cancelled_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-zinc-700 dark:text-zinc-300">Cancelled</div>
                                <div class="text-xs text-muted-foreground">{{ goodsReceipt.cancelled_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(goodsReceipt.cancelled_at) }}</div>
                        </div>

                        <div
                            v-if="!goodsReceipt.posted_at && !goodsReceipt.cancelled_at"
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
                    <CardTitle class="text-base">Received Items</CardTitle>
                    <CardDescription>Unit costs are locked to the purchase order net price (DPP before tax).</CardDescription>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">SKU &amp; Product</th>
                                    <th class="px-4 py-3">UoM</th>
                                    <th class="px-4 py-3 text-right">PO Ordered</th>
                                    <th class="px-4 py-3 text-right">PO Received</th>
                                    <th class="px-4 py-3 text-right">This GR Qty</th>
                                    <th class="px-4 py-3 text-right">Unit Cost (DPP)</th>
                                    <th class="px-4 py-3 text-right">Line Value</th>
                                    <th class="px-4 py-3">Notes</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="item in goodsReceipt.items" :key="item.id">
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
                                    <td class="px-4 py-3 text-right font-mono tabular-nums">{{ item.po_ordered_qty }}</td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums text-muted-foreground">{{ item.po_received_qty }}</td>
                                    <td class="px-4 py-3 text-right font-mono font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">
                                        {{ item.quantity }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums">
                                        {{ formatCurrency(item.unit_cost, currencyCode) }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ formatCurrency(item.line_total, currencyCode) }}
                                    </td>
                                    <td class="px-4 py-3 text-xs text-muted-foreground">{{ item.notes || '—' }}</td>
                                </tr>
                            </tbody>
                            <tfoot class="border-t bg-muted/20 text-sm">
                                <tr>
                                    <td colspan="4" class="px-4 py-3 text-right text-xs font-semibold uppercase">Totals</td>
                                    <td class="px-4 py-3 text-right font-mono font-semibold tabular-nums">
                                        {{ goodsReceipt.summary.total_quantity }}
                                    </td>
                                    <td class="px-4 py-3 text-right text-xs uppercase text-muted-foreground">DPP</td>
                                    <td class="px-4 py-3 text-right font-mono text-base font-semibold tabular-nums">
                                        {{ formatCurrency(goodsReceipt.summary.total_dpp_value, currencyCode) }}
                                    </td>
                                    <td />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="showPostDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Post Goods Receipt to Stock Ledger?</DialogTitle>
                    <DialogDescription>
                        Posting {{ goodsReceipt.receipt_number }} adds {{ goodsReceipt.summary.total_quantity }} unit(s) into
                        {{ goodsReceipt.warehouse?.code }} at the locked PO DPP unit cost and updates {{ goodsReceipt.purchase_order?.po_number }}
                        received quantities atomically.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="showPostDialog = false">Keep Draft</Button>
                    <Button :disabled="actionProcessing" @click="confirmPost">Confirm Post</Button>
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
                    <DialogTitle>Cancel Draft Goods Receipt?</DialogTitle>
                    <DialogDescription>
                        Cancelling draft {{ goodsReceipt.receipt_number }} leaves warehouse stock and PO received quantities unchanged.
                    </DialogDescription>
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
                        <Label for="gr-cancel-draft-reason">Cancellation Reason (Optional)</Label>
                        <textarea
                            id="gr-cancel-draft-reason"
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
            :open="showCancelPostedDialog"
            @update:open="
                (open) => {
                    showCancelPostedDialog = open;
                    if (!open) cancelPostedForm.clearErrors();
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Cancel Posted Goods Receipt?</DialogTitle>
                    <DialogDescription>
                        This manager-only reversal records a <span class="font-mono">goods_receipt_cancel_out</span> ledger entry using the original
                        DPP unit cost (True Cost Reversal) and decrements PO received quantities. Fails if remaining stock or valuation would turn
                        negative.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmCancelPosted">
                    <div
                        v-if="otherFormErrors(cancelPostedForm.errors as Record<string, string | undefined>, 'cancellation_reason').length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li
                                v-for="(msg, index) in otherFormErrors(
                                    cancelPostedForm.errors as Record<string, string | undefined>,
                                    'cancellation_reason',
                                )"
                                :key="index"
                            >
                                {{ msg }}
                            </li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="gr-cancel-posted-reason">Cancellation Reason (Required)</Label>
                        <textarea
                            id="gr-cancel-posted-reason"
                            v-model="cancelPostedForm.cancellation_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Explain why this posted goods receipt is being reversed..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="cancelPostedForm.errors.cancellation_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="showCancelPostedDialog = false">Keep Posted</Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            :disabled="cancelPostedForm.processing || !cancelPostedForm.cancellation_reason.trim()"
                        >
                            Confirm Reversal
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
