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
import { formatCurrency, formatPaymentTerms } from '@/lib/formatters';
import { type BreadcrumbItem, type PaginatedData, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { CheckCircle2, CreditCard, Pencil, Plus, Search, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface CustomerRow {
    id: number;
    code: string;
    name: string;
    contact_person: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    tax_id: string | null;
    payment_terms_days: number;
    credit_limit: string;
    notes: string | null;
    is_active: boolean;
}

interface Filters {
    search: string;
    status: string;
}

const props = defineProps<{
    customers: PaginatedData<CustomerRow>;
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Customers',
        href: '/master/customers',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const flashSuccess = computed(() => page.props.flash?.success ?? null);
const flashError = computed(() => page.props.flash?.error ?? null);
const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');
const canManageCredit = computed(() => can('customers.manage-credit'));
const showActionsColumn = computed(() => can('customers.update') || canManageCredit.value);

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
const isCreditOpen = ref(false);
const selectedCustomer = ref<CustomerRow | null>(null);

const createForm = useForm({
    code: '',
    name: '',
    contact_person: '',
    email: '',
    phone: '',
    address: '',
    tax_id: '',
    notes: '',
    payment_terms_days: '0',
    credit_limit: '0',
});

const editForm = useForm({
    code: '',
    name: '',
    contact_person: '',
    email: '',
    phone: '',
    address: '',
    tax_id: '',
    notes: '',
});

const creditForm = useForm({
    payment_terms_days: '0',
    credit_limit: '0',
});

const applyFilters = (): void => {
    router.get(
        route('master.customers.index'),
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
    createForm.credit_limit = '0';
    isCreateOpen.value = true;
};

const submitCreate = (): void => {
    createForm.post(route('master.customers.store'), {
        preserveScroll: true,
        onSuccess: () => {
            isCreateOpen.value = false;
            createForm.reset();
        },
    });
};

const openEditDialog = (customer: CustomerRow): void => {
    selectedCustomer.value = customer;
    editForm.clearErrors();
    editForm.code = customer.code;
    editForm.name = customer.name;
    editForm.contact_person = customer.contact_person ?? '';
    editForm.email = customer.email ?? '';
    editForm.phone = customer.phone ?? '';
    editForm.address = customer.address ?? '';
    editForm.tax_id = customer.tax_id ?? '';
    editForm.notes = customer.notes ?? '';
    isEditOpen.value = true;
};

const submitEdit = (): void => {
    if (!selectedCustomer.value) {
        return;
    }

    editForm.put(route('master.customers.update', { customer: selectedCustomer.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            isEditOpen.value = false;
            selectedCustomer.value = null;
        },
    });
};

const openCreditDialog = (customer: CustomerRow): void => {
    selectedCustomer.value = customer;
    creditForm.clearErrors();
    creditForm.payment_terms_days = String(customer.payment_terms_days);
    creditForm.credit_limit = customer.credit_limit;
    isCreditOpen.value = true;
};

const submitCreditTerms = (): void => {
    if (!selectedCustomer.value) {
        return;
    }

    creditForm.patch(route('master.customers.update-credit-terms', { customer: selectedCustomer.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            isCreditOpen.value = false;
            selectedCustomer.value = null;
        },
    });
};

const toggleStatus = (customer: CustomerRow): void => {
    router.patch(
        route('master.customers.toggle-status', { customer: customer.id }),
        {},
        {
            preserveScroll: true,
        },
    );
};
</script>

<template>
    <Head title="Customers" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Customers</h1>
                    <p class="text-sm text-muted-foreground">Manage customer accounts, contacts, payment terms, and approved credit limits.</p>
                </div>

                <Button v-if="can('customers.create')" @click="openCreateDialog">
                    <Plus class="mr-2 h-4 w-4" />
                    Add Customer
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
                                    <th class="px-4 py-3">Customer &amp; Notes</th>
                                    <th class="px-4 py-3">Contact</th>
                                    <th class="px-4 py-3">Payment Terms</th>
                                    <th class="px-4 py-3 text-right">Credit Limit</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th v-if="showActionsColumn" class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="customers.data.length === 0">
                                    <td :colspan="showActionsColumn ? 7 : 6" class="px-4 py-10 text-center text-muted-foreground">
                                        No customers match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="customer in customers.data" :key="customer.id" class="hover:bg-muted/20">
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ customer.code }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-medium">{{ customer.name }}</div>
                                        <div class="text-xs text-muted-foreground">{{ customer.notes || customer.address || '-' }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-medium">{{ customer.contact_person || '-' }}</div>
                                        <div class="text-xs text-muted-foreground">
                                            {{ [customer.phone, customer.email].filter(Boolean).join(' · ') || '-' }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted/60 px-2 py-0.5 text-xs font-medium">
                                            {{ formatPaymentTerms(customer.payment_terms_days) }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums">
                                        <span v-if="Number(customer.credit_limit) <= 0" class="text-xs font-medium text-muted-foreground">
                                            COD Only
                                        </span>
                                        <span v-else>{{ formatCurrency(customer.credit_limit, currencyCode) }}</span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                customer.is_active
                                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                    : 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
                                            ]"
                                        >
                                            {{ customer.is_active ? 'Active' : 'Inactive' }}
                                        </span>
                                    </td>
                                    <td v-if="showActionsColumn" class="px-4 py-3">
                                        <div class="flex justify-end gap-1">
                                            <Button v-if="can('customers.update')" variant="ghost" size="sm" @click="openEditDialog(customer)">
                                                <Pencil class="mr-1.5 h-3.5 w-3.5" />
                                                Edit
                                            </Button>
                                            <Button v-if="canManageCredit" variant="ghost" size="sm" @click="openCreditDialog(customer)">
                                                <CreditCard class="mr-1.5 h-3.5 w-3.5" />
                                                Credit Terms
                                            </Button>
                                            <Button v-if="can('customers.update')" variant="ghost" size="sm" @click="toggleStatus(customer)">
                                                <component :is="customer.is_active ? XCircle : CheckCircle2" class="mr-1.5 h-3.5 w-3.5" />
                                                {{ customer.is_active ? 'Deactivate' : 'Activate' }}
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        :links="customers.links"
                        :from="customers.from"
                        :to="customers.to"
                        :total="customers.total"
                        item-label="customers"
                    />
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="isCreateOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Add Customer</DialogTitle>
                    <DialogDescription>Register a new customer. Codes are stored in uppercase and emails in lowercase.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitCreate">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-customer-code">Customer Code</Label>
                            <Input id="create-customer-code" v-model="createForm.code" placeholder="CUST-001" required />
                            <InputError :message="createForm.errors.code" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-customer-name">Customer Name</Label>
                            <Input id="create-customer-name" v-model="createForm.name" placeholder="PT Maju Bersama" required />
                            <InputError :message="createForm.errors.name" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-customer-contact">Contact Person</Label>
                            <Input id="create-customer-contact" v-model="createForm.contact_person" placeholder="Dewi Lestari" />
                            <InputError :message="createForm.errors.contact_person" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-customer-phone">Phone</Label>
                            <Input id="create-customer-phone" v-model="createForm.phone" placeholder="021-777888" />
                            <InputError :message="createForm.errors.phone" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-customer-email">Email</Label>
                            <Input id="create-customer-email" v-model="createForm.email" type="email" placeholder="buyer@client.com" />
                            <InputError :message="createForm.errors.email" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-customer-tax">Tax ID (NPWP)</Label>
                            <Input id="create-customer-tax" v-model="createForm.tax_id" placeholder="02.345.678.9-001.000" />
                            <InputError :message="createForm.errors.tax_id" />
                        </div>
                    </div>

                    <div v-if="canManageCredit" class="grid gap-4 rounded-md border bg-muted/30 p-3 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-customer-terms">Payment Terms (Days, 0 = COD)</Label>
                            <Input
                                id="create-customer-terms"
                                v-model="createForm.payment_terms_days"
                                type="number"
                                step="1"
                                min="0"
                                max="365"
                            />
                            <InputError :message="createForm.errors.payment_terms_days" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-customer-credit-limit">Credit Limit ({{ currencyCode }})</Label>
                            <Input id="create-customer-credit-limit" v-model="createForm.credit_limit" type="number" step="0.01" min="0" />
                            <InputError :message="createForm.errors.credit_limit" />
                        </div>
                    </div>

                    <div v-else class="rounded-md border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                        New customers default to <strong>COD (0 days, credit limit 0)</strong>. Credit terms can be assigned by Finance or an
                        Operational Manager.
                    </div>

                    <div class="space-y-2">
                        <Label for="create-customer-address">Address</Label>
                        <textarea
                            id="create-customer-address"
                            v-model="createForm.address"
                            rows="2"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="createForm.errors.address" />
                    </div>

                    <div class="space-y-2">
                        <Label for="create-customer-notes">Notes</Label>
                        <textarea
                            id="create-customer-notes"
                            v-model="createForm.notes"
                            rows="2"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="createForm.errors.notes" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isCreateOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="createForm.processing">Save Customer</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isEditOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Edit Customer Profile</DialogTitle>
                    <DialogDescription>
                        Update basic profile information for {{ selectedCustomer?.code }}. Credit limits and payment terms are managed separately.
                    </DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitEdit">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-customer-code">Customer Code</Label>
                            <Input id="edit-customer-code" v-model="editForm.code" required />
                            <InputError :message="editForm.errors.code" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-customer-name">Customer Name</Label>
                            <Input id="edit-customer-name" v-model="editForm.name" required />
                            <InputError :message="editForm.errors.name" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-customer-contact">Contact Person</Label>
                            <Input id="edit-customer-contact" v-model="editForm.contact_person" />
                            <InputError :message="editForm.errors.contact_person" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-customer-phone">Phone</Label>
                            <Input id="edit-customer-phone" v-model="editForm.phone" />
                            <InputError :message="editForm.errors.phone" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-customer-email">Email</Label>
                            <Input id="edit-customer-email" v-model="editForm.email" type="email" />
                            <InputError :message="editForm.errors.email" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-customer-tax">Tax ID (NPWP)</Label>
                            <Input id="edit-customer-tax" v-model="editForm.tax_id" />
                            <InputError :message="editForm.errors.tax_id" />
                        </div>
                    </div>

                    <div class="space-y-2">
                        <Label for="edit-customer-address">Address</Label>
                        <textarea
                            id="edit-customer-address"
                            v-model="editForm.address"
                            rows="2"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="editForm.errors.address" />
                    </div>

                    <div class="space-y-2">
                        <Label for="edit-customer-notes">Notes</Label>
                        <textarea
                            id="edit-customer-notes"
                            v-model="editForm.notes"
                            rows="2"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="editForm.errors.notes" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isEditOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="editForm.processing">Update Customer</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isCreditOpen">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Manage Credit Terms</DialogTitle>
                    <DialogDescription>
                        Configure payment terms and credit limit for {{ selectedCustomer?.code }} ({{ selectedCustomer?.name }}).
                    </DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitCreditTerms">
                    <div class="rounded-md border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                        Set both values to <strong>0</strong> for COD, or both values <strong>greater than 0</strong> for a credit facility.
                    </div>

                    <div class="space-y-2">
                        <Label for="credit-payment-terms">Payment Terms (Days, 0 = COD)</Label>
                        <Input
                            id="credit-payment-terms"
                            v-model="creditForm.payment_terms_days"
                            type="number"
                            step="1"
                            min="0"
                            max="365"
                            required
                        />
                        <InputError :message="creditForm.errors.payment_terms_days" />
                    </div>

                    <div class="space-y-2">
                        <Label for="credit-limit">Credit Limit ({{ currencyCode }})</Label>
                        <Input id="credit-limit" v-model="creditForm.credit_limit" type="number" step="0.01" min="0" required />
                        <InputError :message="creditForm.errors.credit_limit" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isCreditOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="creditForm.processing">Save Credit Terms</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
