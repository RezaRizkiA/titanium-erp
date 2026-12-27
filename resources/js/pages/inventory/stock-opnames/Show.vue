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
import { AlertTriangle, ArrowLeft, Ban, BookOpen, CheckCircle2, Edit3, Send, ThumbsDown, ThumbsUp, XCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface WarehouseRef {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface OpnameItemRow {
    id: number;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    system_qty: number;
    counted_qty: number;
    difference_qty: number;
    unit_cost: string | null;
    line_value: string | null;
    notes: string | null;
}

interface OpnameSummary {
    items_count: number;
    total_system_qty: number;
    total_counted_qty: number;
    total_difference_qty: number;
    total_value: string | null;
}

interface OpnameDetail {
    id: number;
    opname_number: string;
    type: 'opening_stock' | 'periodic_count';
    type_label: string;
    status: 'draft' | 'pending_approval' | 'approved' | 'rejected' | 'cancelled';
    status_label: string;
    counted_at: string | null;
    warehouse: WarehouseRef | null;
    notes: string | null;
    created_by: string;
    created_at: string | null;
    submitted_by: string | null;
    submitted_at: string | null;
    approved_by: string | null;
    approved_at: string | null;
    rejected_by: string | null;
    rejected_at: string | null;
    rejection_reason: string | null;
    cancelled_by: string | null;
    cancelled_at: string | null;
    summary: OpnameSummary;
    items: OpnameItemRow[];
}

const props = defineProps<{
    opname: OpnameDetail;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Stock Opnames',
        href: '/inventory/stock-opnames',
    },
    {
        title: props.opname.opname_number,
        href: `/inventory/stock-opnames/${props.opname.id}`,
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

const canManageDraft = computed(
    () => props.opname.status === 'draft' && can('stock-opnames.create') && canAccessWarehouse(props.opname.warehouse?.id),
);

const canApproveOrReject = computed(
    () => props.opname.status === 'pending_approval' && can('stock-opnames.approve') && canAccessWarehouse(props.opname.warehouse?.id),
);

const hasCostColumns = computed(() => props.opname.items.some((item) => item.unit_cost !== null));

const showSubmitDialog = ref(false);
const showCancelDialog = ref(false);
const showApproveDialog = ref(false);
const showRejectDialog = ref(false);
const actionProcessing = ref(false);

const rejectForm = useForm({
    rejection_reason: '',
});

const rejectOtherErrors = computed(() => {
    const errors = rejectForm.errors as Record<string, string | undefined>;
    return Object.entries(errors)
        .filter(([key, value]) => key !== 'rejection_reason' && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
});

const confirmSubmit = (): void => {
    actionProcessing.value = true;
    router.post(
        route('inventory.stock-opnames.submit', { stockOpname: props.opname.id }),
        {},
        {
            onFinish: () => {
                actionProcessing.value = false;
                showSubmitDialog.value = false;
            },
        },
    );
};

const confirmCancel = (): void => {
    actionProcessing.value = true;
    router.post(
        route('inventory.stock-opnames.cancel', { stockOpname: props.opname.id }),
        {},
        {
            onFinish: () => {
                actionProcessing.value = false;
                showCancelDialog.value = false;
            },
        },
    );
};

const confirmApprove = (): void => {
    actionProcessing.value = true;
    router.post(
        route('inventory.stock-opnames.approve', { stockOpname: props.opname.id }),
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
    rejectForm.post(route('inventory.stock-opnames.reject', { stockOpname: props.opname.id }), {
        preserveScroll: true,
        onSuccess: () => {
            showRejectDialog.value = false;
            rejectForm.reset();
            rejectForm.clearErrors();
        },
    });
};

const handleRejectDialogOpenChange = (open: boolean): void => {
    showRejectDialog.value = open;
    if (!open) {
        rejectForm.clearErrors();
    }
};

const closeRejectDialog = (): void => {
    showRejectDialog.value = false;
    rejectForm.clearErrors();
};

const formatDateTime = (value: string | null): string => {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString();
};

const formatDiff = (diff: number): string => (diff > 0 ? `+${diff}` : String(diff));

const diffClass = (diff: number): string => {
    if (diff > 0) {
        return 'text-emerald-700 dark:text-emerald-400';
    }
    if (diff < 0) {
        return 'text-rose-700 dark:text-rose-400';
    }
    return 'text-muted-foreground';
};

const typeBadgeClass = (type: string): string => {
    return type === 'opening_stock'
        ? 'bg-sky-100 text-sky-800 dark:bg-sky-950/60 dark:text-sky-300'
        : 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950/60 dark:text-indigo-300';
};

const statusBadgeClass = (status: string): string => {
    switch (status) {
        case 'draft':
            return 'bg-zinc-100 text-zinc-800 dark:bg-zinc-800 dark:text-zinc-200';
        case 'pending_approval':
            return 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'approved':
            return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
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
    <Head :title="`Stock Opname ${opname.opname_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-3">
                        <Button as-child variant="outline" size="sm">
                            <Link :href="route('inventory.stock-opnames.index')">
                                <ArrowLeft class="mr-1.5 h-4 w-4" />
                                Back
                            </Link>
                        </Button>
                        <h1 class="font-mono text-2xl font-semibold tracking-tight">{{ opname.opname_number }}</h1>
                        <span :class="['inline-flex rounded-full px-3 py-1 text-xs font-medium', typeBadgeClass(opname.type)]">
                            {{ opname.type_label }}
                        </span>
                        <span :class="['inline-flex rounded-full px-3 py-1 text-xs font-medium', statusBadgeClass(opname.status)]">
                            {{ opname.status_label }}
                        </span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <span class="font-mono font-medium text-foreground">{{ opname.warehouse?.code }}</span>
                        <span>({{ opname.warehouse?.name }})</span>
                        <span
                            v-if="opname.warehouse && !opname.warehouse.is_active"
                            class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            Inactive
                        </span>
                        <span>•</span>
                        <span
                            >Counted Date: <span class="font-mono text-foreground">{{ opname.counted_at || '—' }}</span></span
                        >
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="opname.status === 'approved' && can('stock-movements.view')" as-child variant="outline" size="sm">
                        <Link :href="`/inventory/stock-movements?search=${encodeURIComponent(opname.opname_number)}`">
                            <BookOpen class="mr-1.5 h-4 w-4" />
                            View Stock Card
                        </Link>
                    </Button>

                    <Button v-if="canManageDraft" as-child variant="outline" size="sm">
                        <Link :href="route('inventory.stock-opnames.edit', { stockOpname: opname.id })">
                            <Edit3 class="mr-1.5 h-4 w-4" />
                            Edit Draft
                        </Link>
                    </Button>

                    <Button v-if="canManageDraft" variant="outline" size="sm" @click="showCancelDialog = true">
                        <Ban class="mr-1.5 h-4 w-4" />
                        Cancel Draft
                    </Button>

                    <Button v-if="canManageDraft" size="sm" @click="showSubmitDialog = true">
                        <Send class="mr-1.5 h-4 w-4" />
                        Submit for Approval
                    </Button>

                    <Button v-if="canApproveOrReject" variant="destructive" size="sm" @click="showRejectDialog = true">
                        <ThumbsDown class="mr-1.5 h-4 w-4" />
                        Reject
                    </Button>

                    <Button v-if="canApproveOrReject" size="sm" @click="showApproveDialog = true">
                        <ThumbsUp class="mr-1.5 h-4 w-4" />
                        Approve &amp; Post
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
                v-if="errorMessages.length > 0 && !showRejectDialog"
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

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Items</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">{{ opname.summary.items_count }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Total System Qty</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">{{ opname.summary.total_system_qty }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Total Counted Qty</div>
                        <div class="mt-1 font-mono text-2xl font-semibold tabular-nums">{{ opname.summary.total_counted_qty }}</div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Net Difference</div>
                        <div :class="['mt-1 font-mono text-2xl font-semibold tabular-nums', diffClass(opname.summary.total_difference_qty)]">
                            {{ formatDiff(opname.summary.total_difference_qty) }}
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">
                            {{ opname.type === 'opening_stock' ? 'Total Opening Value' : 'Net Adjustment Value' }}
                        </div>
                        <div class="mt-1 font-mono text-xl font-semibold tabular-nums">
                            {{ opname.summary.total_value !== null ? formatCurrency(opname.summary.total_value, currencyCode) : '—' }}
                        </div>
                    </CardContent>
                </Card>
            </div>

            <div class="grid gap-6 lg:grid-cols-3">
                <Card class="lg:col-span-2">
                    <CardHeader>
                        <CardTitle class="text-base">Opname Details</CardTitle>
                        <CardDescription>Document notes and rejection reason if applicable.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4 text-sm">
                        <div>
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Notes</div>
                            <p class="mt-1 whitespace-pre-wrap">{{ opname.notes || 'No notes provided.' }}</p>
                        </div>

                        <div
                            v-if="opname.status === 'rejected'"
                            class="rounded-md border border-rose-200 bg-rose-50/70 p-3 dark:border-rose-900 dark:bg-rose-950/30"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-rose-700 dark:text-rose-300">Rejection Reason</div>
                            <p class="mt-1 whitespace-pre-wrap text-rose-900 dark:text-rose-200">
                                {{ opname.rejection_reason || 'No rejection reason recorded.' }}
                            </p>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Approval Timeline</CardTitle>
                        <CardDescription>Recorded actors and timestamps for each lifecycle step.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-3 text-sm">
                        <div
                            :class="[
                                'flex items-start justify-between gap-2',
                                opname.status === 'cancelled' || opname.submitted_at || opname.status === 'draft' ? 'border-b pb-2.5' : '',
                            ]"
                        >
                            <div>
                                <div class="font-medium">Created (Draft)</div>
                                <div class="text-xs text-muted-foreground">{{ opname.created_by }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(opname.created_at) }}</div>
                        </div>

                        <div v-if="opname.status === 'cancelled'" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-zinc-700 dark:text-zinc-300">Cancelled</div>
                                <div class="text-xs text-muted-foreground">{{ opname.cancelled_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(opname.cancelled_at) }}</div>
                        </div>

                        <template v-else>
                            <div class="flex items-start justify-between gap-2 border-b pb-2.5">
                                <div :class="!opname.submitted_at ? 'text-muted-foreground' : ''">
                                    <div class="font-medium">Submitted for Approval</div>
                                    <div class="text-xs text-muted-foreground">{{ opname.submitted_by || 'Pending' }}</div>
                                </div>
                                <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(opname.submitted_at) }}</div>
                            </div>

                            <div v-if="opname.status === 'approved'" class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="font-medium text-emerald-700 dark:text-emerald-400">Approved &amp; Posted</div>
                                    <div class="text-xs text-muted-foreground">{{ opname.approved_by || '—' }}</div>
                                </div>
                                <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(opname.approved_at) }}</div>
                            </div>

                            <div v-else-if="opname.status === 'rejected'" class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="font-medium text-rose-700 dark:text-rose-400">Rejected</div>
                                    <div class="text-xs text-muted-foreground">{{ opname.rejected_by || '—' }}</div>
                                </div>
                                <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(opname.rejected_at) }}</div>
                            </div>

                            <div v-else class="flex items-start justify-between gap-2 text-muted-foreground">
                                <div>
                                    <div class="font-medium">Approved &amp; Posted</div>
                                    <div class="text-xs">Pending</div>
                                </div>
                                <div class="text-right text-xs">—</div>
                            </div>
                        </template>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader>
                    <CardTitle class="text-base">Count Comparison</CardTitle>
                    <CardDescription v-if="opname.type === 'opening_stock'">
                        Opening stock rows initialize untouched SKUs with their explicit unit cost upon approval.
                    </CardDescription>
                    <CardDescription v-else>
                        Approval verifies live stock still matches System Qty for every row. Zero-difference rows are skipped from stock movements.
                    </CardDescription>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">SKU &amp; Product</th>
                                    <th class="px-4 py-3">UoM</th>
                                    <th class="px-4 py-3 text-right">System Qty</th>
                                    <th class="px-4 py-3 text-right">Counted Qty</th>
                                    <th class="px-4 py-3 text-right">Difference</th>
                                    <th v-if="hasCostColumns" class="px-4 py-3 text-right">Unit Cost</th>
                                    <th v-if="hasCostColumns" class="px-4 py-3 text-right">Line Value</th>
                                    <th class="px-4 py-3">Notes</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="item in opname.items" :key="item.id">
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
                                    <td class="px-4 py-3 text-right font-mono tabular-nums">{{ item.system_qty }}</td>
                                    <td class="px-4 py-3 text-right font-mono font-semibold tabular-nums">{{ item.counted_qty }}</td>
                                    <td :class="['px-4 py-3 text-right font-mono font-semibold tabular-nums', diffClass(item.difference_qty)]">
                                        {{ formatDiff(item.difference_qty) }}
                                    </td>
                                    <td v-if="hasCostColumns" class="px-4 py-3 text-right tabular-nums">
                                        {{ item.unit_cost !== null ? formatCurrency(item.unit_cost, currencyCode) : '—' }}
                                    </td>
                                    <td v-if="hasCostColumns" class="px-4 py-3 text-right font-medium tabular-nums">
                                        {{ item.line_value !== null ? formatCurrency(item.line_value, currencyCode) : '—' }}
                                    </td>
                                    <td class="px-4 py-3 text-xs text-muted-foreground">{{ item.notes || '—' }}</td>
                                </tr>
                            </tbody>
                            <tfoot v-if="hasCostColumns && opname.summary.total_value !== null" class="border-t bg-muted/20">
                                <tr>
                                    <td colspan="6" class="px-4 py-3 text-right text-xs font-medium uppercase">
                                        {{ opname.type === 'opening_stock' ? 'Total Opening Value' : 'Net Adjustment Value' }}
                                    </td>
                                    <td class="px-4 py-3 text-right font-semibold tabular-nums">
                                        {{ formatCurrency(opname.summary.total_value, currencyCode) }}
                                    </td>
                                    <td />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="showSubmitDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Submit Stock Opname for Approval?</DialogTitle>
                    <DialogDescription>
                        Submitting {{ opname.opname_number }} locks the draft for manager review.
                        <template v-if="opname.type === 'periodic_count'">
                            System Qty will be refreshed from live stock at submission time.
                        </template>
                        <template v-else> All SKUs will be verified to ensure they remain uninitialized in {{ opname.warehouse?.code }}. </template>
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="showSubmitDialog = false">Keep Draft</Button>
                    <Button :disabled="actionProcessing" @click="confirmSubmit">Confirm Submit</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="showCancelDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Cancel Draft Opname?</DialogTitle>
                    <DialogDescription>
                        Cancelling {{ opname.opname_number }} closes the draft permanently with zero stock movements recorded.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="showCancelDialog = false">Keep Draft</Button>
                    <Button variant="destructive" :disabled="actionProcessing" @click="confirmCancel">Cancel Draft</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="showApproveDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Approve &amp; Post Stock Opname?</DialogTitle>
                    <DialogDescription>
                        Approving {{ opname.opname_number }} will atomically verify stock guards and post immutable movements into the stock ledger
                        for {{ opname.warehouse?.code }}.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="showApproveDialog = false">Not Yet</Button>
                    <Button :disabled="actionProcessing" @click="confirmApprove">Confirm Approve</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog :open="showRejectDialog" @update:open="handleRejectDialogOpenChange">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Reject Stock Opname</DialogTitle>
                    <DialogDescription>
                        Rejecting {{ opname.opname_number }} closes it as terminal Rejected with zero stock movements posted.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmReject">
                    <div
                        v-if="rejectOtherErrors.length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li v-for="(msg, index) in rejectOtherErrors" :key="index">{{ msg }}</li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="opname-rejection-reason">Rejection Reason (Required)</Label>
                        <textarea
                            id="opname-rejection-reason"
                            v-model="rejectForm.rejection_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Explain why this opname is being rejected..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="rejectForm.errors.rejection_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="closeRejectDialog">Cancel</Button>
                        <Button type="submit" variant="destructive" :disabled="rejectForm.processing || !rejectForm.rejection_reason.trim()">
                            Confirm Rejection
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
