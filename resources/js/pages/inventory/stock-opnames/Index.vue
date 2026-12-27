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
import { CheckCircle2, Eye, Filter, Plus, RotateCcw, Search, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface OpnameRow {
    id: number;
    opname_number: string;
    warehouse_id: number;
    warehouse_code: string;
    warehouse_name: string;
    warehouse_is_active: boolean;
    type: string;
    type_label: string;
    status: string;
    status_label: string;
    counted_at: string | null;
    items_count: number;
    creator_name: string;
    created_at: string | null;
    submitted_at: string | null;
    approved_at: string | null;
    rejected_at: string | null;
    cancelled_at: string | null;
}

interface WarehouseOption {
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
    warehouse_id: string;
    type: string;
    status: string;
}

const props = defineProps<{
    opnames: PaginatedData<OpnameRow>;
    warehouses: WarehouseOption[];
    types: OptionItem[];
    statuses: OptionItem[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Stock Opnames',
        href: '/inventory/stock-opnames',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const flashSuccess = computed(() => page.props.flash?.success);
const flashError = computed(() => page.props.flash?.error);

const search = ref(props.filters.search);
const warehouseFilter = ref(props.filters.warehouse_id);
const typeFilter = ref(props.filters.type);
const statusFilter = ref(props.filters.status);

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        warehouseFilter.value = nextFilters.warehouse_id;
        typeFilter.value = nextFilters.type;
        statusFilter.value = nextFilters.status;
    },
);

const applyFilters = (): void => {
    router.get(
        route('inventory.stock-opnames.index'),
        {
            search: search.value || undefined,
            warehouse_id: warehouseFilter.value || undefined,
            type: typeFilter.value || undefined,
            status: statusFilter.value || undefined,
        },
        {
            preserveState: true,
            replace: true,
        },
    );
};

const resetFilters = (): void => {
    search.value = '';
    warehouseFilter.value = '';
    typeFilter.value = '';
    statusFilter.value = '';
    applyFilters();
};

const formatDateTime = (value: string | null): string => {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString();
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
    <Head title="Stock Opnames" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Stock Opnames</h1>
                    <p class="text-sm text-muted-foreground">
                        Opening stock initialization and periodic physical counts with maker-checker approval and stale count protection.
                    </p>
                </div>

                <Button v-if="can('stock-opnames.create')" as-child>
                    <Link :href="route('inventory.stock-opnames.create')">
                        <Plus class="mr-1.5 h-4 w-4" />
                        New Stock Opname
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
                    <CardDescription>Search by opname number or filter by scoped warehouse, type, and approval status.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-[1fr_200px_180px_180px_auto]" @submit.prevent="applyFilters">
                        <div class="grid gap-1.5">
                            <Label for="opname-search">Search</Label>
                            <div class="relative">
                                <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                                <Input id="opname-search" v-model="search" class="pl-9" placeholder="Search opname number (e.g. OPN-...)..." />
                            </div>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="opname-warehouse">Warehouse</Label>
                            <select
                                id="opname-warehouse"
                                v-model="warehouseFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Scoped Warehouses</option>
                                <option v-for="warehouse in warehouses" :key="warehouse.id" :value="String(warehouse.id)">
                                    {{ warehouse.code }} — {{ warehouse.name }}{{ warehouse.is_active ? '' : ' (Inactive)' }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="opname-type">Type</Label>
                            <select
                                id="opname-type"
                                v-model="typeFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Types</option>
                                <option v-for="option in types" :key="option.value" :value="option.value">
                                    {{ option.label }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="opname-status">Status</Label>
                            <select
                                id="opname-status"
                                v-model="statusFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All Statuses</option>
                                <option v-for="option in statuses" :key="option.value" :value="option.value">
                                    {{ option.label }}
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
                                    <th class="px-4 py-3">Opname #</th>
                                    <th class="px-4 py-3">Warehouse</th>
                                    <th class="px-4 py-3">Type</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3">Counted Date</th>
                                    <th class="px-4 py-3 text-right">Items</th>
                                    <th class="px-4 py-3">Created By</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="opnames.data.length === 0">
                                    <td colspan="8" class="px-4 py-10 text-center text-muted-foreground">
                                        No stock opnames match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="row in opnames.data" :key="row.id" class="hover:bg-muted/20">
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <Link
                                            :href="route('inventory.stock-opnames.show', { stockOpname: row.id })"
                                            class="inline-flex rounded-md border border-input bg-background px-2 py-0.5 font-mono text-xs font-medium text-primary transition-colors hover:bg-accent"
                                        >
                                            {{ row.opname_number }}
                                        </Link>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-1.5">
                                            <span class="font-mono text-xs font-medium">{{ row.warehouse_code }}</span>
                                            <span
                                                v-if="!row.warehouse_is_active"
                                                class="inline-flex rounded-full bg-zinc-200 px-2 py-0.5 text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                                            >
                                                Inactive
                                            </span>
                                        </div>
                                        <div class="text-xs text-muted-foreground">{{ row.warehouse_name }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', typeBadgeClass(row.type)]">
                                            {{ row.type_label }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', statusBadgeClass(row.status)]">
                                            {{ row.status_label }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">
                                        {{ row.counted_at || '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">
                                        {{ row.items_count }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <div class="text-xs font-medium">{{ row.creator_name }}</div>
                                        <div class="text-[11px] text-muted-foreground">{{ formatDateTime(row.created_at) }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Link
                                            :href="route('inventory.stock-opnames.show', { stockOpname: row.id })"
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

                    <TablePagination :links="opnames.links" :from="opnames.from" :to="opnames.to" :total="opnames.total" item-label="opnames" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
