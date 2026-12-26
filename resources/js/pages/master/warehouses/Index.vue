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

interface WarehouseRow {
    id: number;
    code: string;
    name: string;
    address: string | null;
    phone: string | null;
    pic_name: string | null;
    is_active: boolean;
}

interface Filters {
    search: string;
    status: string;
}

const props = defineProps<{
    warehouses: PaginatedData<WarehouseRow>;
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Warehouses',
        href: '/master/warehouses',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const warehouseScope = computed(
    () =>
        page.props.auth.warehouse_scope ?? {
            has_all_access: false,
            warehouse_ids: [],
        },
);
const canCreateWarehouse = computed(() => can('warehouses.create') && warehouseScope.value.has_all_access);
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
const selectedWarehouse = ref<WarehouseRow | null>(null);

const createForm = useForm({
    code: '',
    name: '',
    pic_name: '',
    phone: '',
    address: '',
});

const editForm = useForm({
    code: '',
    name: '',
    pic_name: '',
    phone: '',
    address: '',
});

const applyFilters = (): void => {
    router.get(
        route('master.warehouses.index'),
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
    createForm.post(route('master.warehouses.store'), {
        preserveScroll: true,
        onSuccess: () => {
            isCreateOpen.value = false;
            createForm.reset();
        },
    });
};

const openEditDialog = (warehouse: WarehouseRow): void => {
    selectedWarehouse.value = warehouse;
    editForm.clearErrors();
    editForm.code = warehouse.code;
    editForm.name = warehouse.name;
    editForm.pic_name = warehouse.pic_name ?? '';
    editForm.phone = warehouse.phone ?? '';
    editForm.address = warehouse.address ?? '';
    isEditOpen.value = true;
};

const submitEdit = (): void => {
    if (!selectedWarehouse.value) {
        return;
    }

    editForm.put(route('master.warehouses.update', { warehouse: selectedWarehouse.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            isEditOpen.value = false;
            selectedWarehouse.value = null;
        },
    });
};

const toggleStatus = (warehouse: WarehouseRow): void => {
    router.patch(
        route('master.warehouses.toggle-status', { warehouse: warehouse.id }),
        {},
        {
            preserveScroll: true,
        },
    );
};
</script>

<template>
    <Head title="Warehouses" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Warehouses</h1>
                    <p class="text-sm text-muted-foreground">Manage company distribution warehouses, branch contacts, and operational status.</p>
                </div>

                <Button v-if="canCreateWarehouse" @click="openCreateDialog">
                    <Plus class="mr-2 h-4 w-4" />
                    Add Warehouse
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
                    <CardDescription>Search by warehouse code, name, or person in charge, or filter by status.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-[1fr_180px_auto]" @submit.prevent="applyFilters">
                        <div class="relative">
                            <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                            <Input v-model="search" class="pl-9" placeholder="Search code, name, or PIC..." />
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
                                    <th class="px-4 py-3">Warehouse &amp; Address</th>
                                    <th class="px-4 py-3">PIC &amp; Phone</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th v-if="can('warehouses.update')" class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="warehouses.data.length === 0">
                                    <td :colspan="can('warehouses.update') ? 5 : 4" class="px-4 py-10 text-center text-muted-foreground">
                                        No warehouses match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="warehouse in warehouses.data" :key="warehouse.id" class="hover:bg-muted/20">
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ warehouse.code }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-medium">{{ warehouse.name }}</div>
                                        <div class="text-xs text-muted-foreground">{{ warehouse.address || '-' }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div>{{ warehouse.pic_name || '-' }}</div>
                                        <div class="text-xs text-muted-foreground">{{ warehouse.phone || '-' }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                warehouse.is_active
                                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                    : 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
                                            ]"
                                        >
                                            {{ warehouse.is_active ? 'Active' : 'Inactive' }}
                                        </span>
                                    </td>
                                    <td v-if="can('warehouses.update')" class="px-4 py-3">
                                        <div class="flex justify-end gap-1">
                                            <Button variant="ghost" size="sm" @click="openEditDialog(warehouse)">
                                                <Pencil class="mr-1.5 h-3.5 w-3.5" />
                                                Edit
                                            </Button>
                                            <Button variant="ghost" size="sm" @click="toggleStatus(warehouse)">
                                                <component :is="warehouse.is_active ? XCircle : CheckCircle2" class="mr-1.5 h-3.5 w-3.5" />
                                                {{ warehouse.is_active ? 'Deactivate' : 'Activate' }}
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        :links="warehouses.links"
                        :from="warehouses.from"
                        :to="warehouses.to"
                        :total="warehouses.total"
                        item-label="warehouses"
                    />
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="isCreateOpen">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Add Warehouse</DialogTitle>
                    <DialogDescription>Register a new distribution warehouse. Codes are automatically stored in uppercase.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitCreate">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-warehouse-code">Warehouse Code</Label>
                            <Input id="create-warehouse-code" v-model="createForm.code" placeholder="WH-JKT-01" required />
                            <InputError :message="createForm.errors.code" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-warehouse-name">Warehouse Name</Label>
                            <Input id="create-warehouse-name" v-model="createForm.name" placeholder="Jakarta Central Warehouse" required />
                            <InputError :message="createForm.errors.name" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-warehouse-pic">Person in Charge (PIC)</Label>
                            <Input id="create-warehouse-pic" v-model="createForm.pic_name" placeholder="Andi Wijaya" />
                            <InputError :message="createForm.errors.pic_name" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-warehouse-phone">Phone</Label>
                            <Input id="create-warehouse-phone" v-model="createForm.phone" placeholder="021-4601234" />
                            <InputError :message="createForm.errors.phone" />
                        </div>
                    </div>

                    <div class="space-y-2">
                        <Label for="create-warehouse-address">Address</Label>
                        <textarea
                            id="create-warehouse-address"
                            v-model="createForm.address"
                            rows="3"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            placeholder="Warehouse street address..."
                        />
                        <InputError :message="createForm.errors.address" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isCreateOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="createForm.processing">Save Warehouse</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isEditOpen">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Edit Warehouse</DialogTitle>
                    <DialogDescription>Update warehouse details for {{ selectedWarehouse?.code }}.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitEdit">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-warehouse-code">Warehouse Code</Label>
                            <Input id="edit-warehouse-code" v-model="editForm.code" required />
                            <InputError :message="editForm.errors.code" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-warehouse-name">Warehouse Name</Label>
                            <Input id="edit-warehouse-name" v-model="editForm.name" required />
                            <InputError :message="editForm.errors.name" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-warehouse-pic">Person in Charge (PIC)</Label>
                            <Input id="edit-warehouse-pic" v-model="editForm.pic_name" />
                            <InputError :message="editForm.errors.pic_name" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-warehouse-phone">Phone</Label>
                            <Input id="edit-warehouse-phone" v-model="editForm.phone" />
                            <InputError :message="editForm.errors.phone" />
                        </div>
                    </div>

                    <div class="space-y-2">
                        <Label for="edit-warehouse-address">Address</Label>
                        <textarea
                            id="edit-warehouse-address"
                            v-model="editForm.address"
                            rows="3"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="editForm.errors.address" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isEditOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="editForm.processing">Update Warehouse</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
