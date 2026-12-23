<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, Filter, Lock, Monitor, RotateCcw } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface AuditLogRow {
    id: number;
    created_at: string | null;
    log_name: string | null;
    event: string | null;
    description: string;
    causer_name: string;
    ip_address: string | null;
    user_agent: string | null;
    old: Record<string, unknown>;
    attributes: Record<string, unknown>;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface PaginatedLogs {
    data: AuditLogRow[];
    links: PaginationLink[];
    from: number | null;
    to: number | null;
    total: number;
}

interface UserOption {
    id: number;
    name: string;
}

interface Filters {
    causer_id: string;
    category: string;
    event: string;
    date_from: string;
    date_to: string;
}

const props = defineProps<{
    logs: PaginatedLogs;
    users: UserOption[];
    categories: string[];
    events: string[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Audit Logs',
        href: '/admin/audit-logs',
    },
];

const causerFilter = ref(props.filters.causer_id);
const categoryFilter = ref(props.filters.category);
const eventFilter = ref(props.filters.event);
const dateFromFilter = ref(props.filters.date_from);
const dateToFilter = ref(props.filters.date_to);

const isDetailOpen = ref(false);
const selectedLog = ref<AuditLogRow | null>(null);

const applyFilters = (): void => {
    router.get(
        route('admin.audit-logs.index'),
        {
            causer_id: causerFilter.value || undefined,
            category: categoryFilter.value || undefined,
            event: eventFilter.value || undefined,
            date_from: dateFromFilter.value || undefined,
            date_to: dateToFilter.value || undefined,
        },
        {
            preserveState: true,
            replace: true,
        },
    );
};

const resetFilters = (): void => {
    causerFilter.value = '';
    categoryFilter.value = '';
    eventFilter.value = '';
    dateFromFilter.value = '';
    dateToFilter.value = '';
    applyFilters();
};

const openDetails = (log: AuditLogRow): void => {
    selectedLog.value = log;
    isDetailOpen.value = true;
};

const formatDateTime = (value: string | null): string => {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString();
};

const formatValue = (value: unknown): string => {
    if (value === undefined) {
        return '—';
    }

    if (value === null) {
        return 'null';
    }

    if (typeof value === 'boolean') {
        return value ? 'true' : 'false';
    }

    if (typeof value === 'object') {
        return JSON.stringify(value, null, 2);
    }

    return String(value);
};

const diffRows = computed(() => {
    if (!selectedLog.value) {
        return [];
    }

    const oldData = selectedLog.value.old ?? {};
    const newData = selectedLog.value.attributes ?? {};
    const keys = Array.from(new Set([...Object.keys(oldData), ...Object.keys(newData)])).sort();

    return keys.map((key) => ({
        key,
        oldValue: oldData[key],
        newValue: newData[key],
    }));
});
</script>

<template>
    <Head title="Audit Logs" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Audit Logs</h1>
                    <p class="text-sm text-muted-foreground">Read-only forensic history of authentication, RBAC, staff, and company changes.</p>
                </div>

                <div
                    class="inline-flex w-fit items-center gap-1.5 rounded-full border border-muted-foreground/20 bg-muted/50 px-3 py-1 text-xs font-medium text-muted-foreground"
                >
                    <Lock class="h-3.5 w-3.5" />
                    <span>100% Read-Only</span>
                </div>
            </div>

            <Card>
                <CardHeader class="pb-4">
                    <CardTitle class="text-base">Filters</CardTitle>
                    <CardDescription>Narrow audit records by actor, category, event name, or date range.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-2 xl:grid-cols-6" @submit.prevent="applyFilters">
                        <div class="grid gap-1.5">
                            <Label for="audit-causer">Actor</Label>
                            <select
                                id="audit-causer"
                                v-model="causerFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All actors</option>
                                <option v-for="user in users" :key="user.id" :value="String(user.id)">
                                    {{ user.name }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="audit-category">Category</Label>
                            <select
                                id="audit-category"
                                v-model="categoryFilter"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="">All categories</option>
                                <option v-for="category in categories" :key="category" :value="category">
                                    {{ category }}
                                </option>
                            </select>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="audit-event">Event</Label>
                            <Input id="audit-event" v-model="eventFilter" list="audit-event-options" placeholder="e.g. updated, login" />
                            <datalist id="audit-event-options">
                                <option v-for="eventName in events" :key="eventName" :value="eventName" />
                            </datalist>
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="audit-date-from">Date From</Label>
                            <Input id="audit-date-from" v-model="dateFromFilter" type="date" />
                        </div>

                        <div class="grid gap-1.5">
                            <Label for="audit-date-to">Date To</Label>
                            <Input id="audit-date-to" v-model="dateToFilter" type="date" />
                        </div>

                        <div class="flex items-end gap-2">
                            <Button type="submit" class="flex-1">
                                <Filter class="mr-1.5 h-4 w-4" />
                                Apply
                            </Button>
                            <Button type="button" variant="outline" @click="resetFilters">
                                <RotateCcw class="h-4 w-4" />
                            </Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b bg-muted/40 text-xs uppercase text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Timestamp</th>
                                    <th class="px-4 py-3 font-medium">Actor</th>
                                    <th class="px-4 py-3 font-medium">Category</th>
                                    <th class="px-4 py-3 font-medium">Event</th>
                                    <th class="px-4 py-3 font-medium">Description</th>
                                    <th class="px-4 py-3 text-right font-medium">Details</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="logs.data.length === 0">
                                    <td colspan="6" class="px-4 py-10 text-center text-muted-foreground">No audit log entries match your filters.</td>
                                </tr>
                                <tr v-for="log in logs.data" :key="log.id" class="hover:bg-muted/30">
                                    <td class="whitespace-nowrap px-4 py-3 text-xs text-muted-foreground">
                                        {{ formatDateTime(log.created_at) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 font-medium">
                                        {{ log.causer_name }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <span
                                            class="inline-flex rounded-full bg-secondary px-2.5 py-0.5 text-xs font-medium text-secondary-foreground"
                                        >
                                            {{ log.log_name ?? '—' }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        <code class="rounded bg-muted px-1.5 py-0.5 text-xs">{{ log.event ?? '—' }}</code>
                                    </td>
                                    <td class="px-4 py-3">
                                        {{ log.description }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right">
                                        <Button type="button" variant="outline" size="sm" @click="openDetails(log)">
                                            <Eye class="mr-1.5 h-3.5 w-3.5" />
                                            View Details
                                        </Button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div
                        v-if="logs.total > 0"
                        class="flex flex-col items-center justify-between gap-3 border-t px-4 py-3 text-xs text-muted-foreground sm:flex-row"
                    >
                        <span>Showing {{ logs.from ?? 0 }}–{{ logs.to ?? 0 }} of {{ logs.total }} entries</span>
                        <div class="flex flex-wrap items-center gap-1">
                            <template v-for="(link, index) in logs.links" :key="index">
                                <Link
                                    v-if="link.url"
                                    :href="link.url"
                                    preserve-scroll
                                    class="inline-flex h-8 min-w-8 items-center justify-center rounded-md border px-2.5 text-xs transition-colors"
                                    :class="
                                        link.active
                                            ? 'border-primary bg-primary text-primary-foreground'
                                            : 'border-input bg-background hover:bg-muted'
                                    "
                                    v-html="link.label"
                                />
                                <span
                                    v-else
                                    class="inline-flex h-8 min-w-8 items-center justify-center rounded-md border border-input/60 px-2.5 text-xs opacity-50"
                                    v-html="link.label"
                                />
                            </template>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="isDetailOpen">
            <DialogContent class="max-h-[85vh] max-w-2xl overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Audit Log Details</DialogTitle>
                    <DialogDescription>Forensic context and field-level changes captured for this event.</DialogDescription>
                </DialogHeader>

                <div v-if="selectedLog" class="space-y-5 text-sm">
                    <div class="grid gap-3 rounded-lg border bg-muted/30 p-4 sm:grid-cols-2">
                        <div>
                            <p class="text-xs font-medium text-muted-foreground">Timestamp</p>
                            <p class="mt-0.5 font-medium">{{ formatDateTime(selectedLog.created_at) }}</p>
                        </div>
                        <div>
                            <p class="text-xs font-medium text-muted-foreground">Actor</p>
                            <p class="mt-0.5 font-medium">{{ selectedLog.causer_name }}</p>
                        </div>
                        <div>
                            <p class="text-xs font-medium text-muted-foreground">Category</p>
                            <p class="mt-0.5 font-medium">{{ selectedLog.log_name ?? '—' }}</p>
                        </div>
                        <div>
                            <p class="text-xs font-medium text-muted-foreground">Event</p>
                            <p class="mt-0.5">
                                <code class="rounded bg-background px-1.5 py-0.5 text-xs">{{ selectedLog.event ?? '—' }}</code>
                            </p>
                        </div>
                        <div class="sm:col-span-2">
                            <p class="text-xs font-medium text-muted-foreground">Description</p>
                            <p class="mt-0.5">{{ selectedLog.description }}</p>
                        </div>
                    </div>

                    <div class="space-y-2 rounded-lg border p-4">
                        <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <Monitor class="h-3.5 w-3.5" />
                            <span>Request Context</span>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <p class="text-xs font-medium text-muted-foreground">IP Address</p>
                                <p class="mt-0.5 font-mono text-xs">{{ selectedLog.ip_address ?? '—' }}</p>
                            </div>
                            <div class="sm:col-span-2">
                                <p class="text-xs font-medium text-muted-foreground">User-Agent</p>
                                <p class="mt-0.5 break-all font-mono text-xs">{{ selectedLog.user_agent ?? '—' }}</p>
                            </div>
                        </div>
                    </div>

                    <div class="space-y-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Attribute Changes (Old vs New)</p>
                        <div v-if="diffRows.length === 0" class="rounded-lg border border-dashed px-4 py-6 text-center text-xs text-muted-foreground">
                            No attribute changes were recorded for this event.
                        </div>
                        <div v-else class="overflow-x-auto rounded-lg border">
                            <table class="w-full text-left text-xs">
                                <thead class="border-b bg-muted/40 text-muted-foreground">
                                    <tr>
                                        <th class="px-3 py-2 font-medium">Field</th>
                                        <th class="px-3 py-2 font-medium">Old Value</th>
                                        <th class="px-3 py-2 font-medium">New Value</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr v-for="row in diffRows" :key="row.key">
                                        <td class="whitespace-nowrap px-3 py-2 align-top font-mono font-medium">{{ row.key }}</td>
                                        <td class="px-3 py-2 align-top text-red-700 dark:text-red-300">
                                            <pre class="whitespace-pre-wrap break-all font-mono">{{ formatValue(row.oldValue) }}</pre>
                                        </td>
                                        <td class="px-3 py-2 align-top text-emerald-700 dark:text-emerald-300">
                                            <pre class="whitespace-pre-wrap break-all font-mono">{{ formatValue(row.newValue) }}</pre>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" @click="isDetailOpen = false">Close</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
