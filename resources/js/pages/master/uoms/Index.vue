<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import TablePagination from '@/components/TablePagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type PaginatedData, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { CheckCircle2, Pencil, Plus, Search, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface UomRow {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
    products_count?: number;
}

interface Filters {
    search: string;
    status: string;
}

const props = defineProps<{
    uoms: PaginatedData<UomRow>;
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Units of Measure',
        href: '/master/uoms',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const flashSuccess = computed(() => page.props.flash?.success ?? null);
const flashError = computed(() => page.props.flash?.error ?? null);

const search = ref(props.filters.search);
const statusFilter = ref(props.filters.status);

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        statusFilter.value = nextFilters.status;
    },
);

const isCreateOpen = ref(false);
const isEditOpen = ref(false);
const selectedUom = ref<UomRow | null>(null);

const createForm = useForm({
    code: '',
    name: '',
});

const editForm = useForm({
    code: '',
    name: '',
});

const applyFilters = (): void => {
    router.get(
        route('master.uoms.index'),
        {
            search: search.value || undefined,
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
    statusFilter.value = '';
    applyFilters();
};

const openCreateDialog = (): void => {
    createForm.reset();
    createForm.clearErrors();
    isCreateOpen.value = true;
};

const submitCreate = (): void => {
    createForm.post(route('master.uoms.store'), {
        preserveScroll: true,
        onSuccess: () => {
            isCreateOpen.value = false;
            createForm.reset();
        },
    });
};

const openEditDialog = (uom: UomRow): void => {
    selectedUom.value = uom;
    editForm.clearErrors();
    editForm.code = uom.code;
    editForm.name = uom.name;
    isEditOpen.value = true;
};

const submitEdit = (): void => {
    if (!selectedUom.value) {
        return;
    }

    editForm.put(route('master.uoms.update', { uom: selectedUom.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            isEditOpen.value = false;
            selectedUom.value = null;
        },
    });
};

const toggleStatus = (uom: UomRow): void => {
    router.patch(
        route('master.uoms.toggle-status', { uom: uom.id }),
        {},
        {
            preserveScroll: true,
        },
    );
};
</script>

<template>
    <Head title="Units of Measure" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Units of Measure</h1>
                    <p class="text-sm text-muted-foreground">Manage base units of measure assigned to catalog products.</p>
                </div>

                <Button v-if="can('uoms.create')" @click="openCreateDialog">
                    <Plus class="mr-2 h-4 w-4" />
                    Add Unit
                </Button>
            </div>

            <div
                v-if="flashSuccess"
                class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200"
            >
                {{ flashSuccess }}
            </div>

            <div
                v-if="flashError"
                class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200"
            >
                {{ flashError }}
            </div>

            <Card>
                <CardHeader class="pb-4">
                    <CardTitle class="text-base">Filters</CardTitle>
                    <CardDescription>Search by unit code or name, or filter by status.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-[1fr_180px_auto]" @submit.prevent="applyFilters">
                        <div class="relative">
                            <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                            <Input v-model="search" class="pl-9" placeholder="Search code or name..." />
                        </div>

                        <select
                            v-model="statusFilter"
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option value="">All Statuses</option>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>

                        <div class="flex gap-2">
                            <Button type="submit">Apply</Button>
                            <Button type="button" variant="outline" @click="resetFilters">Reset</Button>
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
                                    <th class="px-4 py-3">Code</th>
                                    <th class="px-4 py-3">Unit Name</th>
                                    <th class="px-4 py-3">Products</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th v-if="can('uoms.update')" class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="uoms.data.length === 0">
                                    <td :colspan="can('uoms.update') ? 5 : 4" class="px-4 py-10 text-center text-muted-foreground">
                                        No units of measure match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="uom in uoms.data" :key="uom.id" class="hover:bg-muted/20">
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ uom.code }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 font-medium">
                                        {{ uom.name }}
                                    </td>
                                    <td class="px-4 py-3 tabular-nums">
                                        {{ uom.products_count ?? 0 }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                uom.is_active
                                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                    : 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
                                            ]"
                                        >
                                            {{ uom.is_active ? 'Active' : 'Inactive' }}
                                        </span>
                                    </td>
                                    <td v-if="can('uoms.update')" class="px-4 py-3">
                                        <div class="flex justify-end gap-1">
                                            <Button variant="ghost" size="sm" @click="openEditDialog(uom)">
                                                <Pencil class="mr-1.5 h-3.5 w-3.5" />
                                                Edit
                                            </Button>
                                            <Button variant="ghost" size="sm" @click="toggleStatus(uom)">
                                                <component :is="uom.is_active ? XCircle : CheckCircle2" class="mr-1.5 h-3.5 w-3.5" />
                                                {{ uom.is_active ? 'Deactivate' : 'Activate' }}
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination :links="uoms.links" :from="uoms.from" :to="uoms.to" :total="uoms.total" item-label="units of measure" />
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="isCreateOpen">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Add Unit of Measure</DialogTitle>
                    <DialogDescription>Register a new base unit of measure. Codes are automatically stored in uppercase.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitCreate">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-uom-code">Unit Code</Label>
                            <Input id="create-uom-code" v-model="createForm.code" placeholder="PCS" required />
                            <InputError :message="createForm.errors.code" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-uom-name">Unit Name</Label>
                            <Input id="create-uom-name" v-model="createForm.name" placeholder="Pieces" required />
                            <InputError :message="createForm.errors.name" />
                        </div>
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isCreateOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="createForm.processing">Save Unit</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isEditOpen">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Edit Unit of Measure</DialogTitle>
                    <DialogDescription>Update unit details for {{ selectedUom?.code }}.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitEdit">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-uom-code">Unit Code</Label>
                            <Input id="edit-uom-code" v-model="editForm.code" required />
                            <InputError :message="editForm.errors.code" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-uom-name">Unit Name</Label>
                            <Input id="edit-uom-name" v-model="editForm.name" required />
                            <InputError :message="editForm.errors.name" />
                        </div>
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isEditOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="editForm.processing">Update Unit</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
