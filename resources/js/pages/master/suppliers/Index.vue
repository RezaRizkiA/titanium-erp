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
import { formatPaymentTerms } from '@/lib/formatters';
import { type BreadcrumbItem, type PaginatedData, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { CheckCircle2, Pencil, Plus, Search, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface SupplierRow {
    id: number;
    code: string;
    name: string;
    contact_person: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    tax_id: string | null;
    payment_terms_days: number;
    notes: string | null;
    is_active: boolean;
}

interface Filters {
    search: string;
    status: string;
}

const props = defineProps<{
    suppliers: PaginatedData<SupplierRow>;
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Suppliers',
        href: '/master/suppliers',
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
const selectedSupplier = ref<SupplierRow | null>(null);

const createForm = useForm({
    code: '',
    name: '',
    contact_person: '',
    email: '',
    phone: '',
    address: '',
    tax_id: '',
    payment_terms_days: '0',
    notes: '',
});

const editForm = useForm({
    code: '',
    name: '',
    contact_person: '',
    email: '',
    phone: '',
    address: '',
    tax_id: '',
    payment_terms_days: '0',
    notes: '',
});

const applyFilters = (): void => {
    router.get(
        route('master.suppliers.index'),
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
    createForm.payment_terms_days = '0';
    isCreateOpen.value = true;
};

const submitCreate = (): void => {
    createForm.post(route('master.suppliers.store'), {
        preserveScroll: true,
        onSuccess: () => {
            isCreateOpen.value = false;
            createForm.reset();
        },
    });
};

const openEditDialog = (supplier: SupplierRow): void => {
    selectedSupplier.value = supplier;
    editForm.clearErrors();
    editForm.code = supplier.code;
    editForm.name = supplier.name;
    editForm.contact_person = supplier.contact_person ?? '';
    editForm.email = supplier.email ?? '';
    editForm.phone = supplier.phone ?? '';
    editForm.address = supplier.address ?? '';
    editForm.tax_id = supplier.tax_id ?? '';
    editForm.payment_terms_days = String(supplier.payment_terms_days);
    editForm.notes = supplier.notes ?? '';
    isEditOpen.value = true;
};

const submitEdit = (): void => {
    if (!selectedSupplier.value) {
        return;
    }

    editForm.put(route('master.suppliers.update', { supplier: selectedSupplier.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            isEditOpen.value = false;
            selectedSupplier.value = null;
        },
    });
};

const toggleStatus = (supplier: SupplierRow): void => {
    router.patch(
        route('master.suppliers.toggle-status', { supplier: supplier.id }),
        {},
        {
            preserveScroll: true,
        },
    );
};
</script>

<template>
    <Head title="Suppliers" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Suppliers</h1>
                    <p class="text-sm text-muted-foreground">Manage vendor contacts, tax IDs, and accounts payable payment terms.</p>
                </div>

                <Button v-if="can('suppliers.create')" @click="openCreateDialog">
                    <Plus class="mr-2 h-4 w-4" />
                    Add Supplier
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
                    <CardDescription>Search by code, name, contact person, or email, or filter by status.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-[1fr_180px_auto]" @submit.prevent="applyFilters">
                        <div class="relative">
                            <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                            <Input v-model="search" class="pl-9" placeholder="Search code, name, contact, or email..." />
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
                                    <th class="px-4 py-3">Supplier &amp; Notes</th>
                                    <th class="px-4 py-3">Contact</th>
                                    <th class="px-4 py-3">Tax ID</th>
                                    <th class="px-4 py-3">Payment Terms</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th v-if="can('suppliers.update')" class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="suppliers.data.length === 0">
                                    <td :colspan="can('suppliers.update') ? 7 : 6" class="px-4 py-10 text-center text-muted-foreground">
                                        No suppliers match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="supplier in suppliers.data" :key="supplier.id" class="hover:bg-muted/20">
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ supplier.code }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-medium">{{ supplier.name }}</div>
                                        <div class="text-xs text-muted-foreground">{{ supplier.notes || supplier.address || '-' }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-medium">{{ supplier.contact_person || '-' }}</div>
                                        <div class="text-xs text-muted-foreground">
                                            {{ [supplier.phone, supplier.email].filter(Boolean).join(' · ') || '-' }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 font-mono text-xs text-muted-foreground">
                                        {{ supplier.tax_id || '-' }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted/60 px-2 py-0.5 text-xs font-medium">
                                            {{ formatPaymentTerms(supplier.payment_terms_days) }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                supplier.is_active
                                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                    : 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
                                            ]"
                                        >
                                            {{ supplier.is_active ? 'Active' : 'Inactive' }}
                                        </span>
                                    </td>
                                    <td v-if="can('suppliers.update')" class="px-4 py-3">
                                        <div class="flex justify-end gap-1">
                                            <Button variant="ghost" size="sm" @click="openEditDialog(supplier)">
                                                <Pencil class="mr-1.5 h-3.5 w-3.5" />
                                                Edit
                                            </Button>
                                            <Button variant="ghost" size="sm" @click="toggleStatus(supplier)">
                                                <component :is="supplier.is_active ? XCircle : CheckCircle2" class="mr-1.5 h-3.5 w-3.5" />
                                                {{ supplier.is_active ? 'Deactivate' : 'Activate' }}
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        :links="suppliers.links"
                        :from="suppliers.from"
                        :to="suppliers.to"
                        :total="suppliers.total"
                        item-label="suppliers"
                    />
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="isCreateOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Add Supplier</DialogTitle>
                    <DialogDescription>Register a new vendor. Codes are stored in uppercase and emails in lowercase.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitCreate">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-supplier-code">Supplier Code</Label>
                            <Input id="create-supplier-code" v-model="createForm.code" placeholder="SUP-001" required />
                            <InputError :message="createForm.errors.code" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-supplier-name">Supplier Name</Label>
                            <Input id="create-supplier-name" v-model="createForm.name" placeholder="PT Kabel Nusantara" required />
                            <InputError :message="createForm.errors.name" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-supplier-contact">Contact Person</Label>
                            <Input id="create-supplier-contact" v-model="createForm.contact_person" placeholder="Rina Kusuma" />
                            <InputError :message="createForm.errors.contact_person" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-supplier-phone">Phone</Label>
                            <Input id="create-supplier-phone" v-model="createForm.phone" placeholder="021-889900" />
                            <InputError :message="createForm.errors.phone" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-supplier-email">Email</Label>
                            <Input id="create-supplier-email" v-model="createForm.email" type="email" placeholder="orders@vendor.com" />
                            <InputError :message="createForm.errors.email" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-supplier-tax">Tax ID (NPWP)</Label>
                            <Input id="create-supplier-tax" v-model="createForm.tax_id" placeholder="01.234.567.8-001.000" />
                            <InputError :message="createForm.errors.tax_id" />
                        </div>
                    </div>

                    <div class="space-y-2">
                        <Label for="create-supplier-terms">Payment Terms (Days, 0 = COD)</Label>
                        <Input
                            id="create-supplier-terms"
                            v-model="createForm.payment_terms_days"
                            type="number"
                            step="1"
                            min="0"
                            max="365"
                            required
                        />
                        <InputError :message="createForm.errors.payment_terms_days" />
                    </div>

                    <div class="space-y-2">
                        <Label for="create-supplier-address">Address</Label>
                        <textarea
                            id="create-supplier-address"
                            v-model="createForm.address"
                            rows="2"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="createForm.errors.address" />
                    </div>

                    <div class="space-y-2">
                        <Label for="create-supplier-notes">Notes</Label>
                        <textarea
                            id="create-supplier-notes"
                            v-model="createForm.notes"
                            rows="2"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="createForm.errors.notes" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isCreateOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="createForm.processing">Save Supplier</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isEditOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Edit Supplier</DialogTitle>
                    <DialogDescription>Update vendor details for {{ selectedSupplier?.code }}.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitEdit">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-supplier-code">Supplier Code</Label>
                            <Input id="edit-supplier-code" v-model="editForm.code" required />
                            <InputError :message="editForm.errors.code" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-supplier-name">Supplier Name</Label>
                            <Input id="edit-supplier-name" v-model="editForm.name" required />
                            <InputError :message="editForm.errors.name" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-supplier-contact">Contact Person</Label>
                            <Input id="edit-supplier-contact" v-model="editForm.contact_person" />
                            <InputError :message="editForm.errors.contact_person" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-supplier-phone">Phone</Label>
                            <Input id="edit-supplier-phone" v-model="editForm.phone" />
                            <InputError :message="editForm.errors.phone" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-supplier-email">Email</Label>
                            <Input id="edit-supplier-email" v-model="editForm.email" type="email" />
                            <InputError :message="editForm.errors.email" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-supplier-tax">Tax ID (NPWP)</Label>
                            <Input id="edit-supplier-tax" v-model="editForm.tax_id" />
                            <InputError :message="editForm.errors.tax_id" />
                        </div>
                    </div>

                    <div class="space-y-2">
                        <Label for="edit-supplier-terms">Payment Terms (Days, 0 = COD)</Label>
                        <Input
                            id="edit-supplier-terms"
                            v-model="editForm.payment_terms_days"
                            type="number"
                            step="1"
                            min="0"
                            max="365"
                            required
                        />
                        <InputError :message="editForm.errors.payment_terms_days" />
                    </div>

                    <div class="space-y-2">
                        <Label for="edit-supplier-address">Address</Label>
                        <textarea
                            id="edit-supplier-address"
                            v-model="editForm.address"
                            rows="2"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="editForm.errors.address" />
                    </div>

                    <div class="space-y-2">
                        <Label for="edit-supplier-notes">Notes</Label>
                        <textarea
                            id="edit-supplier-notes"
                            v-model="editForm.notes"
                            rows="2"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="editForm.errors.notes" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isEditOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="editForm.processing">Update Supplier</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
