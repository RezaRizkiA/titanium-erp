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
import { AlertTriangle, ArrowLeft, ArrowRight, Ban, BookOpen, CheckCircle2, Edit3, PackageCheck, Truck, XCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface WarehouseRef {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface TransferItemRow {
    id: number;
    product_id: number;
    sku: string;
    product_name: string;
    product_is_active: boolean;
    uom_code: string;
    quantity: number;
    unit_cost: string | null;
    line_value: string | null;
    source_qty_on_hand: number;
    notes: string | null;
}

interface TransferDetail {
    id: number;
    transfer_number: string;
    status: 'draft' | 'shipped' | 'received' | 'cancelled';
    status_label: string;
    source_warehouse: WarehouseRef | null;
    destination_warehouse: WarehouseRef | null;
    notes: string | null;
    created_by: string;
    created_at: string | null;
    shipped_by: string | null;
    shipped_at: string | null;
    received_by: string | null;
    received_at: string | null;
    cancelled_by: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    total_value: string | null;
    items: TransferItemRow[];
}

const props = defineProps<{
    transfer: TransferDetail;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Stock Transfers',
        href: '/inventory/transfers',
    },
    {
        title: props.transfer.transfer_number,
        href: `/inventory/transfers/${props.transfer.id}`,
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

const canEditOrCancelDraft = computed(
    () => props.transfer.status === 'draft' && can('stock-transfers.create') && canAccessWarehouse(props.transfer.source_warehouse?.id),
);

const canShip = computed(
    () => props.transfer.status === 'draft' && can('stock-transfers.ship') && canAccessWarehouse(props.transfer.source_warehouse?.id),
);

const canReceive = computed(
    () => props.transfer.status === 'shipped' && can('stock-transfers.receive') && canAccessWarehouse(props.transfer.destination_warehouse?.id),
);

const canCancelInTransit = computed(
    () => props.transfer.status === 'shipped' && can('stock-transfers.cancel-in-transit') && canAccessWarehouse(props.transfer.source_warehouse?.id),
);

const showShipDialog = ref(false);
const showReceiveDialog = ref(false);
const showCancelDraftDialog = ref(false);
const showCancelInTransitDialog = ref(false);
const actionProcessing = ref(false);

const cancelDraftForm = useForm({
    cancellation_reason: '',
});

const cancelInTransitForm = useForm({
    cancellation_reason: '',
});

const cancelDraftOtherErrors = computed(() => {
    const errors = cancelDraftForm.errors as Record<string, string | undefined>;
    return Object.entries(errors)
        .filter(([key, value]) => key !== 'cancellation_reason' && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
});

const cancelInTransitOtherErrors = computed(() => {
    const errors = cancelInTransitForm.errors as Record<string, string | undefined>;
    return Object.entries(errors)
        .filter(([key, value]) => key !== 'cancellation_reason' && typeof value === 'string' && value.length > 0)
        .map(([, value]) => value as string);
});

const openCancelDraftDialog = (): void => {
    cancelDraftForm.clearErrors();
    showCancelDraftDialog.value = true;
};

const closeCancelDraftDialog = (): void => {
    showCancelDraftDialog.value = false;
    cancelDraftForm.clearErrors();
};

const handleCancelDraftOpenChange = (open: boolean): void => {
    showCancelDraftDialog.value = open;
    cancelDraftForm.clearErrors();
};

const openCancelInTransitDialog = (): void => {
    cancelInTransitForm.clearErrors();
    showCancelInTransitDialog.value = true;
};

const closeCancelInTransitDialog = (): void => {
    showCancelInTransitDialog.value = false;
    cancelInTransitForm.clearErrors();
};

const handleCancelInTransitOpenChange = (open: boolean): void => {
    showCancelInTransitDialog.value = open;
    cancelInTransitForm.clearErrors();
};

const confirmShip = (): void => {
    actionProcessing.value = true;
    router.post(
        route('inventory.transfers.ship', { transfer: props.transfer.id }),
        {},
        {
            onFinish: () => {
                actionProcessing.value = false;
                showShipDialog.value = false;
            },
        },
    );
};

const confirmReceive = (): void => {
    actionProcessing.value = true;
    router.post(
        route('inventory.transfers.receive', { transfer: props.transfer.id }),
        {},
        {
            onFinish: () => {
                actionProcessing.value = false;
                showReceiveDialog.value = false;
            },
        },
    );
};

const confirmCancelDraft = (): void => {
    cancelDraftForm.post(route('inventory.transfers.cancel', { transfer: props.transfer.id }), {
        onSuccess: () => {
            showCancelDraftDialog.value = false;
            cancelDraftForm.reset();
            cancelDraftForm.clearErrors();
        },
    });
};

const confirmCancelInTransit = (): void => {
    cancelInTransitForm.post(route('inventory.transfers.cancel-in-transit', { transfer: props.transfer.id }), {
        onSuccess: () => {
            showCancelInTransitDialog.value = false;
            cancelInTransitForm.reset();
            cancelInTransitForm.clearErrors();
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
        case 'shipped':
            return 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300';
        case 'received':
            return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300';
        case 'cancelled':
            return 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300';
        default:
            return 'bg-muted text-muted-foreground';
    }
};

const hasCostColumns = computed(() => props.transfer.items.some((item) => item.unit_cost !== null));
</script>

<template>
    <Head :title="`Transfer ${transfer.transfer_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-3">
                        <Button as-child variant="outline" size="sm">
                            <Link :href="route('inventory.transfers.index')">
                                <ArrowLeft class="mr-1.5 h-4 w-4" />
                                Back
                            </Link>
                        </Button>
                        <h1 class="font-mono text-2xl font-semibold tracking-tight">{{ transfer.transfer_number }}</h1>
                        <span :class="['inline-flex rounded-full px-3 py-1 text-xs font-medium', statusBadgeClass(transfer.status)]">
                            {{ transfer.status_label }}
                        </span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <span class="font-mono font-medium text-foreground">
                            {{ transfer.source_warehouse?.code }}
                        </span>
                        <span>({{ transfer.source_warehouse?.name }})</span>
                        <span
                            v-if="transfer.source_warehouse && !transfer.source_warehouse.is_active"
                            class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            Inactive
                        </span>
                        <ArrowRight class="h-4 w-4 text-muted-foreground" />
                        <span class="font-mono font-medium text-foreground">
                            {{ transfer.destination_warehouse?.code }}
                        </span>
                        <span>({{ transfer.destination_warehouse?.name }})</span>
                        <span
                            v-if="transfer.destination_warehouse && !transfer.destination_warehouse.is_active"
                            class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            Inactive
                        </span>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="transfer.shipped_at && can('stock-movements.view')" as-child variant="outline" size="sm">
                        <Link :href="`/inventory/stock-movements?search=${encodeURIComponent(transfer.transfer_number)}`">
                            <BookOpen class="mr-1.5 h-4 w-4" />
                            View Stock Card
                        </Link>
                    </Button>

                    <Button v-if="canEditOrCancelDraft" as-child variant="outline" size="sm">
                        <Link :href="route('inventory.transfers.edit', { transfer: transfer.id })">
                            <Edit3 class="mr-1.5 h-4 w-4" />
                            Edit Draft
                        </Link>
                    </Button>

                    <Button v-if="canEditOrCancelDraft" variant="outline" size="sm" @click="openCancelDraftDialog">
                        <Ban class="mr-1.5 h-4 w-4" />
                        Cancel Draft
                    </Button>

                    <Button v-if="canShip" size="sm" @click="showShipDialog = true">
                        <Truck class="mr-1.5 h-4 w-4" />
                        Ship Transfer
                    </Button>

                    <Button v-if="canReceive" size="sm" @click="showReceiveDialog = true">
                        <PackageCheck class="mr-1.5 h-4 w-4" />
                        Receive Transfer
                    </Button>

                    <Button v-if="canCancelInTransit" variant="destructive" size="sm" @click="openCancelInTransitDialog">
                        <XCircle class="mr-1.5 h-4 w-4" />
                        Cancel In-Transit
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
                v-if="errorMessages.length > 0"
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

            <div class="grid gap-6 lg:grid-cols-3">
                <Card class="lg:col-span-2">
                    <CardHeader>
                        <CardTitle class="text-base">Transfer Details</CardTitle>
                        <CardDescription>Document notes and cancellation information if applicable.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4 text-sm">
                        <div>
                            <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Notes</div>
                            <p class="mt-1 whitespace-pre-wrap">{{ transfer.notes || 'No notes provided.' }}</p>
                        </div>

                        <div
                            v-if="transfer.status === 'cancelled'"
                            class="rounded-md border border-rose-200 bg-rose-50/70 p-3 dark:border-rose-900 dark:bg-rose-950/30"
                        >
                            <div class="text-xs font-medium uppercase tracking-wider text-rose-700 dark:text-rose-300">Cancellation Reason</div>
                            <p class="mt-1 text-rose-900 dark:text-rose-200">
                                {{ transfer.cancellation_reason || 'No cancellation reason recorded.' }}
                            </p>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Status Timeline</CardTitle>
                        <CardDescription>Recorded actors and timestamps for each lifecycle step.</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-3 text-sm">
                        <div class="flex items-start justify-between gap-2 border-b pb-2.5">
                            <div>
                                <div class="font-medium">Created (Draft)</div>
                                <div class="text-xs text-muted-foreground">{{ transfer.created_by }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(transfer.created_at) }}</div>
                        </div>

                        <div v-if="transfer.status === 'cancelled' && !transfer.shipped_at" class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-medium text-rose-700 dark:text-rose-400">Cancelled</div>
                                <div class="text-xs text-muted-foreground">{{ transfer.cancelled_by || '—' }}</div>
                            </div>
                            <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(transfer.cancelled_at) }}</div>
                        </div>

                        <template v-else>
                            <div class="flex items-start justify-between gap-2 border-b pb-2.5">
                                <div>
                                    <div class="font-medium">Shipped (In-Transit)</div>
                                    <div class="text-xs text-muted-foreground">{{ transfer.shipped_by || 'Pending' }}</div>
                                </div>
                                <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(transfer.shipped_at) }}</div>
                            </div>

                            <div v-if="transfer.received_at" class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="font-medium text-emerald-700 dark:text-emerald-400">Received</div>
                                    <div class="text-xs text-muted-foreground">{{ transfer.received_by }}</div>
                                </div>
                                <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(transfer.received_at) }}</div>
                            </div>

                            <div v-else-if="transfer.cancelled_at" class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="font-medium text-rose-700 dark:text-rose-400">Cancelled</div>
                                    <div class="text-xs text-muted-foreground">{{ transfer.cancelled_by }}</div>
                                </div>
                                <div class="text-right text-xs text-muted-foreground">{{ formatDateTime(transfer.cancelled_at) }}</div>
                            </div>

                            <div v-else class="flex items-start justify-between gap-2 text-muted-foreground">
                                <div>
                                    <div class="font-medium">Received</div>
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
                    <CardTitle class="text-base">Line Items</CardTitle>
                    <CardDescription> Unit costs are locked from the source warehouse moving average at the moment of shipment. </CardDescription>
                </CardHeader>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">SKU &amp; Product</th>
                                    <th class="px-4 py-3">UoM</th>
                                    <th v-if="transfer.status === 'draft'" class="px-4 py-3 text-right">Source On Hand</th>
                                    <th class="px-4 py-3 text-right">Quantity</th>
                                    <th v-if="hasCostColumns" class="px-4 py-3 text-right">Locked Unit Cost</th>
                                    <th v-if="hasCostColumns" class="px-4 py-3 text-right">Line Value</th>
                                    <th class="px-4 py-3">Notes</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="item in transfer.items" :key="item.id">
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
                                    <td v-if="transfer.status === 'draft'" class="px-4 py-3 text-right font-mono tabular-nums">
                                        <span :class="item.quantity > item.source_qty_on_hand ? 'font-semibold text-destructive' : ''">
                                            {{ item.source_qty_on_hand }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono font-semibold tabular-nums">
                                        {{ item.quantity }}
                                    </td>
                                    <td v-if="hasCostColumns" class="px-4 py-3 text-right tabular-nums">
                                        {{ item.unit_cost !== null ? formatCurrency(item.unit_cost, currencyCode) : '—' }}
                                    </td>
                                    <td v-if="hasCostColumns" class="px-4 py-3 text-right font-medium tabular-nums">
                                        {{ item.line_value !== null ? formatCurrency(item.line_value, currencyCode) : '—' }}
                                    </td>
                                    <td class="px-4 py-3 text-xs text-muted-foreground">
                                        {{ item.notes || '—' }}
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot v-if="hasCostColumns && transfer.total_value !== null" class="border-t bg-muted/20">
                                <tr>
                                    <td :colspan="transfer.status === 'draft' ? 5 : 4" class="px-4 py-3 text-right text-xs font-medium uppercase">
                                        Total Transfer Value
                                    </td>
                                    <td class="px-4 py-3 text-right font-semibold tabular-nums">
                                        {{ formatCurrency(transfer.total_value, currencyCode) }}
                                    </td>
                                    <td />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="showShipDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Ship Stock Transfer?</DialogTitle>
                    <DialogDescription>
                        Shipping {{ transfer.transfer_number }} will immediately deduct stock from {{ transfer.source_warehouse?.code }} and lock
                        moving average unit costs for all items.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="showShipDialog = false">Keep Draft</Button>
                    <Button :disabled="actionProcessing" @click="confirmShip">Confirm Shipment</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="showReceiveDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Receive Stock Transfer?</DialogTitle>
                    <DialogDescription>
                        Receiving {{ transfer.transfer_number }} will add the shipped quantities into {{ transfer.destination_warehouse?.code }} at
                        their locked unit costs and recalculate moving average cost.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="showReceiveDialog = false">Not Yet</Button>
                    <Button :disabled="actionProcessing" @click="confirmReceive">Confirm Receipt</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog :open="showCancelDraftDialog" @update:open="handleCancelDraftOpenChange">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Cancel Draft Transfer?</DialogTitle>
                    <DialogDescription>
                        No stock movements will be recorded because {{ transfer.transfer_number }} has not been shipped.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmCancelDraft">
                    <div
                        v-if="cancelDraftOtherErrors.length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li v-for="(msg, index) in cancelDraftOtherErrors" :key="index">{{ msg }}</li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="draft-cancel-reason">Cancellation Reason (Optional)</Label>
                        <textarea
                            id="draft-cancel-reason"
                            v-model="cancelDraftForm.cancellation_reason"
                            rows="3"
                            maxlength="500"
                            placeholder="Explain why this draft is being cancelled..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="cancelDraftForm.errors.cancellation_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="closeCancelDraftDialog">Keep Draft</Button>
                        <Button type="submit" variant="destructive" :disabled="cancelDraftForm.processing">Cancel Draft</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog :open="showCancelInTransitDialog" @update:open="handleCancelInTransitOpenChange">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Cancel In-Transit Transfer</DialogTitle>
                    <DialogDescription>
                        This manager action will return all shipped quantities of {{ transfer.transfer_number }} back to
                        {{ transfer.source_warehouse?.code }} at their locked unit costs and recalculate moving average cost.
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="confirmCancelInTransit">
                    <div
                        v-if="cancelInTransitOtherErrors.length > 0"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        <ul class="list-disc space-y-0.5 pl-4">
                            <li v-for="(msg, index) in cancelInTransitOtherErrors" :key="index">{{ msg }}</li>
                        </ul>
                    </div>

                    <div class="grid gap-1.5">
                        <Label for="in-transit-cancel-reason">Cancellation Reason (Required)</Label>
                        <textarea
                            id="in-transit-cancel-reason"
                            v-model="cancelInTransitForm.cancellation_reason"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Provide mandatory reason for reversing this in-transit shipment..."
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="cancelInTransitForm.errors.cancellation_reason" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="closeCancelInTransitDialog">Keep In-Transit</Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            :disabled="cancelInTransitForm.processing || !cancelInTransitForm.cancellation_reason.trim()"
                        >
                            Confirm Cancel In-Transit
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
