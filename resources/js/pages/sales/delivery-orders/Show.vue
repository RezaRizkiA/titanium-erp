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
import { AlertTriangle, ArrowLeft, Ban, CheckCircle2, Edit3, Truck, Undo2, XCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface CustomerRef {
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
    customer: CustomerRef | null;
}

interface WarehouseRef {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface DeliveryOrderItemRow {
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
    unit_cost: string | null;
    line_cogs: string | null;
    notes: string | null;
}

interface ActiveInvoiceRef {
    id: number;
    invoice_number: string;
    status: string;
    status_label: string;
}

interface DeliveryOrderDetail {
    id: number;
    delivery_number: string;
    status: 'draft' | 'posted' | 'cancelled';
    status_label: string;
    delivery_date: string | null;
    recipient_name: string | null;
    shipping_address: string | null;
    vehicle_number: string | null;
    notes: string | null;
    sales_order: SalesOrderRef | null;
    warehouse: WarehouseRef | null;
    created_by: string;
    created_at: string | null;
    posted_by: string | null;
    posted_at: string | null;
    cancelled_by: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    active_invoice: ActiveInvoiceRef | null;
    summary: {
        items_count: number;
        total_quantity: number;
        total_cogs: string | null;
    };
    items: DeliveryOrderItemRow[];
}

const props = defineProps<{
    canViewMargin: boolean;
    deliveryOrder: DeliveryOrderDetail;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Delivery Orders',
        href: '/sales/delivery-orders',
    },
    {
        title: props.deliveryOrder.delivery_number,
        href: `/sales/delivery-orders/${props.deliveryOrder.id}`,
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

const hasWarehouseAccess = computed(() => canAccessWarehouse(props.deliveryOrder.warehouse?.id));

const canManageDraft = computed(() => props.deliveryOrder.status === 'draft' && can('delivery-orders.create') && hasWarehouseAccess.value);

const canPost = computed(() => props.deliveryOrder.status === 'draft' && can('delivery-orders.post') && hasWarehouseAccess.value);

const canCancelPosted = computed(
    () =>
        props.deliveryOrder.status === 'posted' &&
        props.deliveryOrder.sales_order?.status !== 'closed' &&
        props.deliveryOrder.active_invoice === null &&
        can('delivery-orders.cancel-posted') &&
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
        route('sales.delivery-orders.post', { deliveryOrder: props.deliveryOrder.id }),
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
    cancelDraftForm.post(route('sales.delivery-orders.cancel', { deliveryOrder: props.deliveryOrder.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showCancelDraftDialog.value = false;
            cancelDraftForm.reset();
            cancelDraftForm.clearErrors();
        },
    });
};

const confirmCancelPosted = (): void => {
    cancelPostedForm.post(route('sales.delivery-orders.cancel-posted', { deliveryOrder: props.deliveryOrder.id }), {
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
    <Head :title="`Delivery Order ${deliveryOrder.delivery_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-3">
                        <Button as-child variant="outline" size="sm">
                            <Link :href="route('sales.delivery-orders.index')">
                                <ArrowLeft class="mr-1.5 h-4 w-4" />
                                Back
                            </Link>
                        </Button>
                        <h1 class="font-mono text-2xl font-semibold tracking-tight">{{ deliveryOrder.delivery_number }}</h1>
                        <span :class="['inline-flex rounded-full px-3 py-1 text-xs font-medium', statusBadgeClass(deliveryOrder.status)]">
                            {{ deliveryOrder.status_label }}
                        </span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <template v-if="deliveryOrder.sales_order">
                            <Link
                                v-if="can('sales-orders.view')"
                                :href="route('sales.sales-orders.show', { salesOrder: deliveryOrder.sales_order.id })"
                                class="font-mono font-medium text-primary hover:underline"
                            >
                                {{ deliveryOrder.sales_order.so_number }}
                            </Link>
                            <span v-else class="font-mono font-medium text-foreground">{{ deliveryOrder.sales_order.so_number }}</span>
                            <span class="font-medium text-foreground">{{ deliveryOrder.sales_order.customer?.name }}</span>
                            <span
                                v-if="deliveryOrder.sales_order.customer && !deliveryOrder.sales_order.customer.is_active"
                                class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                            >
                                Inactive
                            </span>
                            <span v-if="deliveryOrder.sales_order.customer_po_number">•</span>
                            <span v-if="deliveryOrder.sales_order.customer_po_number" class="font-mono text-xs">
                                PO: {{ deliveryOrder.sales_order.customer_po_number }}
                            </span>
                            <span>•</span>
                        </template>
                        <span class="font-mono font-medium text-foreground">{{ deliveryOrder.warehouse?.code }}</span>
                        <span>({{ deliveryOrder.warehouse?.name }})</span>
                        <span
                            v-if="deliveryOrder.warehouse && !deliveryOrder.warehouse.is_active"
                            class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            Inactive
                        </span>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="canManageDraft" as-child variant="outline" size="sm">
                        <Link :href="route('sales.delivery-orders.edit', { deliveryOrder: deliveryOrder.id })">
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
                        <Truck class="mr-1.5 h-4 w-4" />
                        Post Delivery Order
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
                        Cancel Posted DO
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

            <div :class="['grid gap-4', canViewMargin ? 'sm:grid-cols-3' : 'sm:grid-cols-2']">
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Line Items</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">{{ deliveryOrder.summary.items_count }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Total Delivered Qty</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">
                            {{ deliveryOrder.summary.total_quantity }}
                        </div>
                    </CardContent>
                </Card>
                <Card v-if="canViewMargin">
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Total COGS Snapshot</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">
                            {{ deliveryOrder.summary.total_cogs !== null ? formatCurrency(deliveryOrder.summary.total_cogs, currencyCode) : '—' }}
                        </div>
                    </CardContent>
                </Card>
            </div>

            <div class="grid gap-6 lg:grid-cols-3">
                <Card class="lg:col-span-2">
                    <CardHeader>
                        <CardTitle class="text-base">Delivery Information</CardTitle>
                        <CardDescription>Dispatch reference, recipient details, shipping address, and parent sales order status.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4 text-sm">
                        <div class="grid gap-4 sm:grid-cols-4">
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Delivery Date</div>
                                <div class="mt-1 font-mono font-medium">{{ deliveryOrder.delivery_date || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Customer PO #</div>
                                <div class="mt-1 font-mono font-medium">{{ deliveryOrder.sales_order?.customer_po_number || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Parent SO Status</div>
                                <div class="mt-1 font-medium">{{ deliveryOrder.sales_order?.status_label || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Vehicle Number</div>
                                <div class="mt-1 font-mono font-medium">{{ deliveryOrder.vehicle_number || '—' }}</div>
                            </div>
                        </div>

                        <div class="grid gap-4 border-t pt-4 sm:grid-cols-2">
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Recipient Name</div>
                                <div class="mt-1">{{ deliveryOrder.recipient_name || '—' }}</div>
                            </div>
                            <div>
                                <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Shipping Address</div>
                                <p class="mt-1 whitespace-pre-wrap">{{ deliveryOrder.shipping_address || '—' }}</p>
                            </div>
                        </div>

                        <div
                            v-if="deliveryOrder.status === 'posted' && deliveryOrder.sales_order?.status === 'closed'"
                            class="rounded-md border border-slate-300 bg-slate-100/80 p-3 text-xs text-slate-700 dark:border-slate-700 dark:bg-slate-900/50 dark:text-slate-300"
                        >
                            The parent sales order is closed short, so this posted delivery order cannot be cancelled or reversed.
                        </div>

                        <div
                            v-if="deliveryOrder.status === 'posted'"
                            class="flex flex-wrap items-center justify-between gap-2 rounded-md border bg-muted/30 p-3 text-xs"
                        >
                            <div class="font-medium uppercase tracking-wider text-muted-foreground">Billing Status</div>
                            <template v-if="deliveryOrder.active_invoice">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span
                                        class="inline-flex rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-800 dark:bg-blue-950/60 dark:text-blue-300"
                                    >
                                        Billed ({{ deliveryOrder.active_invoice.status_label }})
                                    </span>
                                    <Link
                                        v-if="can('sales-invoices.view')"
                                        :href="route('sales.sales-invoices.show', { salesInvoice: deliveryOrder.active_invoice.id })"
                                        class="font-mono font-medium text-primary hover:underline"
                                    >
                                        {{ deliveryOrder.active_invoice.invoice_number }}
                                    </Link>
                                    <span v-else class="font-mono font-medium">{{ deliveryOrder.active_invoice.invoice_number }}</span>
                                </div>
                            </template>
                            <span
                                v-else
                                class="inline-flex rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                            >
                                Unbilled
                            </span>
                        </div>

                        <div
                            v-if="deliveryOrder.status === 'posted' && deliveryOrder.active_invoice !== null"
                            class="rounded-md border border-blue-200 bg-blue-50/70 p-3 text-xs text-blue-800 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-300"
                        >
                            This delivery order is actively claimed by sales invoice
                            <span class="font-mono font-medium">{{ deliveryOrder.active_invoice.invoice_number }}</span>
                            and cannot be cancelled until the invoice is cancelled or voided.
                        </div>

                        <div class="border-t pt-4">
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Notes</div>
                            <p class="mt-1 whitespace-pre-wrap">{{ deliveryOrder.notes || 'No notes provided.' }}</p>
                        </div>

                        <div
                            v-if="deliveryOrder.status === 'cancelled'"
                            class="rounded-md border border-zinc-300 bg-zinc-100/80 p-3 dark:border-zinc-700 dark:bg-zinc-900/50"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-zinc-700 dark:text-zinc-300">Cancellation Reason</div>
                            <p class="mt-1 whitespace-pre-wrap">
                                {{ deliveryOrder.cancellation_reason || 'No cancellation reason recorded.' }}
                            </p>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Lifecycle Timeline</CardTitle>
                        <CardDescription>Recorded actors and timestamps for this delivery order.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-3 text-sm">
                        <div class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium">Created (Draft)</div>
                                <div class="text-xs text-muted-foreground">{{ deliveryOrder.created_by }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(deliveryOrder.created_at) }}</div>
                        </div>

                        <div v-if="deliveryOrder.posted_at" class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium text-emerald-700 dark:text-emerald-400">Posted to Stock Ledger</div>
                                <div class="text-xs text-muted-foreground">{{ deliveryOrder.posted_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(deliveryOrder.posted_at) }}</div>
                        </div>

                        <div v-if="deliveryOrder.cancelled_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-zinc-700 dark:text-zinc-300">Cancelled</div>
                                <div class="text-xs text-muted-foreground">{{ deliveryOrder.cancelled_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(deliveryOrder.cancelled_at) }}</div>
                        </div>

                        <div
                            v-if="!deliveryOrder.posted_at && !deliveryOrder.cancelled_at"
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
                    <CardTitle class="text-base">Dispatched Items</CardTitle>
                    <CardDescription>
                        {{
                            canViewMargin
                                ? 'Unit costs reflect the moving-average COGS snapshot captured when the delivery order was posted.'
                                : 'Detailed SKU quantities dispatched under this delivery order.'
                        }}
                    </CardDescription>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">SKU &amp; Product</th>
                                    <th class="px-4 py-3">UoM</th>
                                    <th class="px-4 py-3 text-right">SO Ordered</th>
                                    <th class="px-4 py-3 text-right">SO Delivered</th>
                                    <th class="px-4 py-3 text-right">This DO Qty</th>
                                    <th v-if="canViewMargin" class="px-4 py-3 text-right">Unit Cost (COGS)</th>
                                    <th v-if="canViewMargin" class="px-4 py-3 text-right">Line COGS</th>
                                    <th class="px-4 py-3">Notes</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="item in deliveryOrder.items" :key="item.id">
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
                                    <td class="px-4 py-3 text-right font-mono tabular-nums">{{ item.so_ordered_qty }}</td>
                                    <td class="px-4 py-3 text-right font-mono tabular-nums text-muted-foreground">{{ item.so_delivered_qty }}</td>
                                    <td class="px-4 py-3 text-right font-mono font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">
                                        {{ item.quantity }}
                                    </td>
                                    <td v-if="canViewMargin" class="px-4 py-3 text-right font-mono tabular-nums">
                                        {{ item.unit_cost !== null ? formatCurrency(item.unit_cost, currencyCode) : '—' }}
                                    </td>
                                    <td v-if="canViewMargin" class="px-4 py-3 text-right font-mono font-medium tabular-nums">
                                        {{ item.line_cogs !== null ? formatCurrency(item.line_cogs, currencyCode) : '—' }}
                                    </td>
                                    <td class="px-4 py-3 text-xs text-muted-foreground">{{ item.notes || '—' }}</td>
                                </tr>
                            </tbody>
                            <tfoot class="border-t bg-muted/20 text-sm">
                                <tr>
                                    <td colspan="4" class="px-4 py-3 text-right text-xs font-semibold uppercase">Totals</td>
                                    <td class="px-4 py-3 text-right font-mono font-semibold tabular-nums">
                                        {{ deliveryOrder.summary.total_quantity }}
                                    </td>
                                    <td v-if="canViewMargin" class="px-4 py-3 text-right text-xs uppercase text-muted-foreground">COGS</td>
                                    <td v-if="canViewMargin" class="px-4 py-3 text-right font-mono text-base font-semibold tabular-nums">
                                        {{
                                            deliveryOrder.summary.total_cogs !== null
                                                ? formatCurrency(deliveryOrder.summary.total_cogs, currencyCode)
                                                : '—'
                                        }}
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
                    <DialogTitle>Post Delivery Order to Stock Ledger?</DialogTitle>
                    <DialogDescription>
                        Posting {{ deliveryOrder.delivery_number }} deducts {{ deliveryOrder.summary.total_quantity }} unit(s) from
                        {{ deliveryOrder.warehouse?.code }}, snapshots the current moving-average COGS per SKU, and updates
                        {{ deliveryOrder.sales_order?.so_number }} delivered quantities atomically.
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
                    <DialogTitle>Cancel Draft Delivery Order?</DialogTitle>
                    <DialogDescription>
                        Cancelling draft {{ deliveryOrder.delivery_number }} leaves warehouse stock and SO delivered quantities unchanged.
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
                        <Label for="do-cancel-draft-reason">Cancellation Reason (Optional)</Label>
                        <textarea
                            id="do-cancel-draft-reason"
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
                    <DialogTitle>Cancel Posted Delivery Order?</DialogTitle>
                    <DialogDescription>
                        This manager-only reversal records a <span class="font-mono">delivery_order_cancel_in</span> ledger entry using each item's
                        snapshotted unit cost (recalculating weighted average) and decrements SO delivered quantities.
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
                        <Label for="do-cancel-posted-reason">Cancellation Reason (Required)</Label>
                        <textarea
                            id="do-cancel-posted-reason"
                            v-model="cancelPostedForm.cancellation_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Explain why this posted delivery order is being reversed..."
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
