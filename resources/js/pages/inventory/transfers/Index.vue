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
import { ArrowRight, CheckCircle2, Eye, Filter, Plus, RotateCcw, Search, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface TransferRow {
    id: number;
    transfer_number: string;
    source_warehouse_id: number;
    source_warehouse_code: string;
    source_warehouse_name: string;
    destination_warehouse_id: number;
    destination_warehouse_code: string;
    destination_warehouse_name: string;
    status: string;
    status_label: string;
    items_count: number;
    creator_name: string;
    created_at: string | null;
    shipped_at: string | null;
    received_at: string | null;
    cancelled_at: string | null;
}

interface WarehouseOption {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface StatusOption {
    value: string;
    label: string;
}

interface Filters {
    search: string;
    status: string;
    warehouse_id: string;
}

const props = defineProps<{
    transfers: PaginatedData<TransferRow>;
    warehouses: WarehouseOption[];
    statuses: StatusOption[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Stock Transfers',
        href: '/inventory/transfers',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const flashSuccess = computed(() => page.props.flash?.success);
const flashError = computed(() => page.props.flash?.error);

const search = ref(props.filters.search);
const statusFilter = ref(props.filters.status);
const warehouseFilter = ref(props.filters.warehouse_id);

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        statusFilter.value = nextFilters.status;
        warehouseFilter.value = nextFilters.warehouse_id;
    },
);

const applyFilters = (): void => {
    router.get(
        route('inventory.transfers.index'),
        {
            search: search.value || undefined,
            status: statusFilter.value || undefined,
            warehouse_id: warehouseFilter.value || undefined,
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
    warehouseFilter.value = '';
    applyFilters();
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
</script>

<template>
    <Head title="Stock Transfers" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Stock Transfers</h1>
                    <p class="text-sm text-muted-foreground">
                        Two-step in-transit inter-warehouse stock movements with locked unit costs and forensic audit history.
                    </p>
                </div>

                <Button v-if="can('stock-transfers.create')" as-child>
                    <Link :href="route('inventory.transfers.create')">
                        <Plus class="mr-1.5 h-4 w-4" />
                        New Transfer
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

            <Card>
                <CardHeader class="pb-4">
                    <CardTitle class="text-base">Filters</CardTitle>
                    <CardDescription>Search by transfer number or filter by workflow status and scoped warehouse.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-[1fr_220px_240px_auto]" @submit.prevent="applyFilters">
                        <div class="grid gap-1.5">
                            <Label for="transfer-search">Search</Label>
                            <div class="relative">
                                <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                                <Input id="transfer-search" v-model="search" class="pl-9" placeholder="Search transfer number (e.g. TRF-...)..." />
                            </div>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="transfer-status">Status</Label>
                            <select
                                id="transfer-status"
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
                            <Label for="transfer-warehouse">Warehouse</Label>
                            <select
                                id="transfer-warehouse"
                                v-model="warehouseFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Scoped Warehouses</option>
                                <option v-for="warehouse in warehouses" :key="warehouse.id" :value="String(warehouse.id)">
                                    {{ warehouse.code }} — {{ warehouse.name }}{{ warehouse.is_active ? '' : ' (Inactive)' }}
                                </option>
                            </select>
                        </div>

                        <div class="flex items-end gap-2">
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
                                    <th class="px-4 py-3">Transfer #</th>
                                    <th class="px-4 py-3">Route</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-right">Items</th>
                                    <th class="px-4 py-3">Created By</th>
                                    <th class="px-4 py-3">Created At</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="transfers.data.length === 0">
                                    <td colspan="7" class="px-4 py-10 text-center text-muted-foreground">
                                        No stock transfers match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="row in transfers.data" :key="row.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <Link
                                            :href="route('inventory.transfers.show', { transfer: row.id })"
                                            class="inline-flex rounded-md border border-input bg-background px-2 py-0.5 font-mono text-xs font-medium text-primary transition-colors hover:bg-accent"
                                        >
                                            {{ row.transfer_number }}
                                        </Link>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-mono text-xs font-medium">{{ row.source_warehouse_code }}</span>
                                            <ArrowRight class="h-3.5 w-3.5 text-muted-foreground" />
                                            <span class="font-mono text-xs font-medium">{{ row.destination_warehouse_code }}</span>
                                        </div>
                                        <div class="text-xs text-muted-foreground">
                                            {{ row.source_warehouse_name }} → {{ row.destination_warehouse_name }}
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', statusBadgeClass(row.status)]">
                                            {{ row.status_label }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">
                                        {{ row.items_count }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-xs font-medium">
                                        {{ row.creator_name }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-xs text-muted-foreground">
                                        {{ formatDateTime(row.created_at) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Link
                                            :href="route('inventory.transfers.show', { transfer: row.id })"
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
                        :links="transfers.links"
                        :from="transfers.from"
                        :to="transfers.to"
                        :total="transfers.total"
                        item-label="transfers"
                    />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
