<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import TablePagination from '@/components/TablePagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type PaginatedData, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Check, Copy, KeyRound, Pencil, Plus, RefreshCw, Search, UserCheck, UserX } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface WarehouseOption {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface StaffRow {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    position: string | null;
    is_active: boolean;
    must_change_password: boolean;
    has_all_warehouse_access: boolean;
    warehouses: WarehouseOption[];
    last_login_at: string | null;
    role: string | null;
}

interface Filters {
    search: string;
    role: string;
    status: string;
    warehouse: string;
}

const props = defineProps<{
    users: PaginatedData<StaffRow>;
    roles: string[];
    warehouses: WarehouseOption[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Staff Management',
        href: '/admin/users',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const currentUserId = computed(() => page.props.auth.user?.id ?? null);
const actorWarehouseScope = computed(
    () =>
        page.props.auth.warehouse_scope ?? {
            has_all_access: false,
            warehouse_ids: [],
        },
);
const flashSuccess = computed(() => page.props.flash?.success ?? null);
const flashError = computed(() => page.props.flash?.error ?? null);

const search = ref(props.filters.search);
const roleFilter = ref(props.filters.role);
const statusFilter = ref(props.filters.status);
const warehouseFilter = ref(props.filters.warehouse ?? '');

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        roleFilter.value = nextFilters.role;
        statusFilter.value = nextFilters.status;
        warehouseFilter.value = nextFilters.warehouse ?? '';
    },
);
const statusActionError = ref<string | null>(null);

const isCreateOpen = ref(false);
const isEditOpen = ref(false);
const isResetOpen = ref(false);
const selectedStaff = ref<StaffRow | null>(null);
const copiedTarget = ref<'create' | 'reset' | null>(null);

const createForm = useForm({
    name: '',
    email: '',
    phone: '',
    position: '',
    role: props.roles[0] ?? '',
    password: '',
    has_all_warehouse_access: true as boolean,
    warehouse_ids: [] as number[],
});

const editForm = useForm({
    name: '',
    email: '',
    phone: '',
    position: '',
    role: '',
    has_all_warehouse_access: true as boolean,
    warehouse_ids: [] as number[],
});

const createWarehouseOptions = computed<WarehouseOption[]>(() => props.warehouses.filter((warehouse) => warehouse.is_active));

const editWarehouseOptions = computed<WarehouseOption[]>(() => {
    const map = new Map<number, WarehouseOption>();

    for (const warehouse of props.warehouses) {
        if (warehouse.is_active) {
            map.set(warehouse.id, warehouse);
        }
    }

    for (const assigned of selectedStaff.value?.warehouses ?? []) {
        if (!assigned.is_active && !map.has(assigned.id)) {
            map.set(assigned.id, assigned);
        }
    }

    return Array.from(map.values()).sort((left, right) => left.code.localeCompare(right.code));
});

const isCreateSuperAdminRole = computed(() => createForm.role === 'Super Admin');
const isEditSuperAdminRole = computed(() => editForm.role === 'Super Admin');

watch(
    () => createForm.role,
    (nextRole) => {
        if (nextRole === 'Super Admin') {
            createForm.has_all_warehouse_access = true;
            createForm.warehouse_ids = [];
        } else if (!actorWarehouseScope.value.has_all_access) {
            createForm.has_all_warehouse_access = false;
        }
    },
);

watch(
    () => editForm.role,
    (nextRole) => {
        if (nextRole === 'Super Admin') {
            editForm.has_all_warehouse_access = true;
            editForm.warehouse_ids = [];
        } else if (!actorWarehouseScope.value.has_all_access) {
            editForm.has_all_warehouse_access = false;
        }
    },
);

const setWarehouseScopeMode = (mode: 'create' | 'edit', hasAllAccess: boolean): void => {
    const targetForm = mode === 'create' ? createForm : editForm;
    const isSuperAdmin = mode === 'create' ? isCreateSuperAdminRole.value : isEditSuperAdminRole.value;

    if (isSuperAdmin) {
        targetForm.has_all_warehouse_access = true;
        targetForm.warehouse_ids = [];

        return;
    }

    if (hasAllAccess && !actorWarehouseScope.value.has_all_access) {
        return;
    }

    targetForm.has_all_warehouse_access = hasAllAccess;

    if (hasAllAccess) {
        targetForm.warehouse_ids = [];
    }
};

const toggleWarehouse = (mode: 'create' | 'edit', warehouseId: number, checked: boolean): void => {
    const targetForm = mode === 'create' ? createForm : editForm;
    const current = new Set(targetForm.warehouse_ids);

    if (checked) {
        current.add(warehouseId);
    } else {
        current.delete(warehouseId);
    }

    targetForm.warehouse_ids = Array.from(current);
};

const firstWarehouseError = (errors: Record<string, string | undefined>): string | undefined => {
    if (errors.warehouse_ids) {
        return errors.warehouse_ids;
    }

    if (errors.has_all_warehouse_access) {
        return errors.has_all_warehouse_access;
    }

    const nestedKey = Object.keys(errors).find((key) => key.startsWith('warehouse_ids.'));

    return nestedKey ? errors[nestedKey] : undefined;
};

const resetForm = useForm({
    password: '',
});

const generateTemporaryPassword = (): string => {
    const alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$%';
    const bytes = new Uint32Array(12);
    crypto.getRandomValues(bytes);

    return Array.from(bytes, (value) => alphabet[value % alphabet.length]).join('');
};

const fillGeneratedPassword = (target: 'create' | 'reset'): void => {
    const generated = generateTemporaryPassword();

    if (target === 'create') {
        createForm.password = generated;
    } else {
        resetForm.password = generated;
    }

    copiedTarget.value = null;
};

const copyPassword = async (target: 'create' | 'reset'): Promise<void> => {
    const value = target === 'create' ? createForm.password : resetForm.password;

    if (!value || !navigator.clipboard) {
        return;
    }

    await navigator.clipboard.writeText(value);
    copiedTarget.value = target;

    window.setTimeout(() => {
        if (copiedTarget.value === target) {
            copiedTarget.value = null;
        }
    }, 2000);
};

const applyFilters = (): void => {
    router.get(
        route('admin.users.index'),
        {
            search: search.value || undefined,
            role: roleFilter.value || undefined,
            warehouse: warehouseFilter.value || undefined,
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
    roleFilter.value = '';
    warehouseFilter.value = '';
    statusFilter.value = '';
    applyFilters();
};

const openCreateDialog = (): void => {
    createForm.reset();
    createForm.clearErrors();

    const defaultRole = actorWarehouseScope.value.has_all_access
        ? (props.roles[0] ?? '')
        : (props.roles.find((role) => role !== 'Super Admin') ?? props.roles[0] ?? '');

    createForm.role = defaultRole;

    if (defaultRole === 'Super Admin' || actorWarehouseScope.value.has_all_access) {
        createForm.has_all_warehouse_access = true;
        createForm.warehouse_ids = [];
    } else {
        createForm.has_all_warehouse_access = false;
        createForm.warehouse_ids = createWarehouseOptions.value.length === 1 ? [createWarehouseOptions.value[0].id] : [];
    }

    copiedTarget.value = null;
    isCreateOpen.value = true;
};

const submitCreate = (): void => {
    createForm.post(route('admin.users.store'), {
        preserveScroll: true,
        onSuccess: () => {
            isCreateOpen.value = false;
            createForm.reset();
            copiedTarget.value = null;
        },
    });
};

const openEditDialog = (staff: StaffRow): void => {
    selectedStaff.value = staff;
    editForm.clearErrors();
    editForm.name = staff.name;
    editForm.email = staff.email;
    editForm.phone = staff.phone ?? '';
    editForm.position = staff.position ?? '';
    editForm.role = staff.role ?? '';
    editForm.has_all_warehouse_access = staff.role === 'Super Admin' ? true : staff.has_all_warehouse_access;
    editForm.warehouse_ids = editForm.has_all_warehouse_access ? [] : staff.warehouses.map((warehouse) => warehouse.id);
    isEditOpen.value = true;
};

const submitEdit = (): void => {
    if (!selectedStaff.value) {
        return;
    }

    editForm.put(route('admin.users.update', { user: selectedStaff.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            isEditOpen.value = false;
            selectedStaff.value = null;
        },
    });
};

const openResetDialog = (staff: StaffRow): void => {
    selectedStaff.value = staff;
    resetForm.reset();
    resetForm.clearErrors();
    copiedTarget.value = null;
    isResetOpen.value = true;
};

const submitReset = (): void => {
    if (!selectedStaff.value) {
        return;
    }

    resetForm.post(route('admin.users.reset-password', { user: selectedStaff.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            isResetOpen.value = false;
            selectedStaff.value = null;
            resetForm.reset();
            copiedTarget.value = null;
        },
    });
};

const toggleStatus = (staff: StaffRow): void => {
    statusActionError.value = null;

    router.patch(
        route('admin.users.toggle-status', { user: staff.id }),
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                statusActionError.value = errors.status ?? 'Unable to update staff status.';
            },
        },
    );
};

const formatLastLogin = (value: string | null): string => {
    if (!value) {
        return 'Never';
    }

    return new Intl.DateTimeFormat('en-GB', {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(new Date(value));
};
</script>

<template>
    <Head title="Staff Management" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Staff Management</h1>
                    <p class="text-sm text-muted-foreground">
                        Manage internal staff accounts, assigned roles, temporary passwords, and access status.
                    </p>
                </div>

                <Button v-if="can('users.create')" @click="openCreateDialog">
                    <Plus class="mr-2 h-4 w-4" />
                    Add Staff
                </Button>
            </div>

            <div
                v-if="flashSuccess"
                class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200"
            >
                {{ flashSuccess }}
            </div>

            <div
                v-if="flashError || statusActionError"
                class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200"
            >
                {{ statusActionError || flashError }}
            </div>

            <Card>
                <CardHeader class="pb-4">
                    <CardTitle class="text-base">Filters</CardTitle>
                    <CardDescription>Search by name or email, or narrow by role, warehouse access, and account status.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-3 lg:grid-cols-[1fr_180px_210px_150px_auto]" @submit.prevent="applyFilters">
                        <div class="relative">
                            <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                            <Input v-model="search" class="pl-9" placeholder="Search name or email..." />
                        </div>

                        <select
                            v-model="roleFilter"
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option value="">All Roles</option>
                            <option v-for="role in roles" :key="role" :value="role">{{ role }}</option>
                        </select>

                        <select
                            v-model="warehouseFilter"
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option value="">All Staff</option>
                            <option value="all">All Warehouses</option>
                            <option v-for="warehouse in warehouses" :key="warehouse.id" :value="String(warehouse.id)">
                                {{ warehouse.code }} — {{ warehouse.name }}{{ !warehouse.is_active ? ' (Inactive)' : '' }}
                            </option>
                        </select>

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
                                    <th class="px-4 py-3">Staff</th>
                                    <th class="px-4 py-3">Contact &amp; Position</th>
                                    <th class="px-4 py-3">Role</th>
                                    <th class="px-4 py-3">Warehouse Access</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3">Last Login</th>
                                    <th v-if="can('users.update')" class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="users.data.length === 0">
                                    <td :colspan="can('users.update') ? 7 : 6" class="px-4 py-10 text-center text-muted-foreground">
                                        No staff members match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="staff in users.data" :key="staff.id" class="hover:bg-muted/20">
                                    <td class="px-4 py-3">
                                        <div class="font-medium">{{ staff.name }}</div>
                                        <div class="text-xs text-muted-foreground">{{ staff.email }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div>{{ staff.position || '-' }}</div>
                                        <div class="text-xs text-muted-foreground">{{ staff.phone || '-' }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            class="inline-flex rounded-full border bg-secondary px-2.5 py-0.5 text-xs font-medium text-secondary-foreground"
                                        >
                                            {{ staff.role || 'Unassigned' }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            v-if="staff.has_all_warehouse_access || staff.role === 'Super Admin'"
                                            class="inline-flex rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-800 dark:bg-blue-950/60 dark:text-blue-300"
                                        >
                                            All Warehouses
                                        </span>
                                        <div
                                            v-else-if="staff.warehouses.length > 0"
                                            class="flex flex-wrap items-center gap-1"
                                            :title="staff.warehouses.map((wh) => `${wh.code} (${wh.name})`).join(', ')"
                                        >
                                            <span
                                                :class="[
                                                    'inline-flex rounded-md border px-2 py-0.5 font-mono text-xs font-medium',
                                                    staff.warehouses[0].is_active
                                                        ? 'bg-muted text-foreground'
                                                        : 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-300',
                                                ]"
                                            >
                                                {{ staff.warehouses[0].code }}{{ !staff.warehouses[0].is_active ? ' (Inactive)' : '' }}
                                            </span>
                                            <span
                                                v-if="staff.warehouses.length > 1"
                                                class="inline-flex rounded-full bg-secondary px-2 py-0.5 text-xs font-medium text-secondary-foreground"
                                            >
                                                +{{ staff.warehouses.length - 1 }}
                                            </span>
                                        </div>
                                        <span v-else class="text-xs text-muted-foreground">None</span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span
                                                :class="[
                                                    'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                    staff.is_active
                                                        ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                        : 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
                                                ]"
                                            >
                                                {{ staff.is_active ? 'Active' : 'Inactive' }}
                                            </span>
                                            <span
                                                v-if="staff.must_change_password"
                                                class="inline-flex rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                                            >
                                                Temp Password
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-muted-foreground">
                                        {{ formatLastLogin(staff.last_login_at) }}
                                    </td>
                                    <td v-if="can('users.update')" class="px-4 py-3">
                                        <div class="flex justify-end gap-1">
                                            <Button variant="ghost" size="sm" @click="openEditDialog(staff)">
                                                <Pencil class="mr-1 h-3.5 w-3.5" />
                                                Edit
                                            </Button>
                                            <Button variant="ghost" size="sm" @click="openResetDialog(staff)">
                                                <KeyRound class="mr-1 h-3.5 w-3.5" />
                                                Reset Password
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                :disabled="staff.is_active && staff.id === currentUserId"
                                                @click="toggleStatus(staff)"
                                            >
                                                <component :is="staff.is_active ? UserX : UserCheck" class="mr-1 h-3.5 w-3.5" />
                                                {{ staff.is_active ? 'Deactivate' : 'Activate' }}
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination :links="users.links" :from="users.from" :to="users.to" :total="users.total" item-label="staff members" />
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="isCreateOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Add Staff Member</DialogTitle>
                    <DialogDescription>Create an internal staff account with a temporary password and warehouse scope.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitCreate">
                    <div class="grid gap-2">
                        <Label for="create-name">Full Name</Label>
                        <Input id="create-name" v-model="createForm.name" required />
                        <InputError :message="createForm.errors.name" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="create-email">Email Address</Label>
                        <Input id="create-email" v-model="createForm.email" type="email" required />
                        <InputError :message="createForm.errors.email" />
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="create-phone">Phone (Optional)</Label>
                            <Input id="create-phone" v-model="createForm.phone" />
                            <InputError :message="createForm.errors.phone" />
                        </div>

                        <div class="grid gap-2">
                            <Label for="create-position">Position (Optional)</Label>
                            <Input id="create-position" v-model="createForm.position" placeholder="e.g. Warehouse Lead" />
                            <InputError :message="createForm.errors.position" />
                        </div>
                    </div>

                    <div class="grid gap-2">
                        <Label for="create-role">Role</Label>
                        <select
                            id="create-role"
                            v-model="createForm.role"
                            required
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option v-for="role in roles" :key="role" :value="role">{{ role }}</option>
                        </select>
                        <InputError :message="createForm.errors.role" />
                    </div>

                    <div class="space-y-3 rounded-lg border p-3.5">
                        <div class="space-y-1">
                            <Label>Warehouse Scope</Label>
                            <p v-if="isCreateSuperAdminRole" class="text-xs text-muted-foreground">
                                Super Admin accounts always have access to all warehouses.
                            </p>
                            <p v-else-if="!actorWarehouseScope.has_all_access" class="text-xs text-muted-foreground">
                                Your account is limited to specific warehouses. You can only assign warehouses within your scope.
                            </p>
                        </div>

                        <div class="grid grid-cols-2 gap-2">
                            <Button
                                type="button"
                                size="sm"
                                :variant="createForm.has_all_warehouse_access ? 'default' : 'outline'"
                                :disabled="isCreateSuperAdminRole || !actorWarehouseScope.has_all_access"
                                @click="setWarehouseScopeMode('create', true)"
                            >
                                All Warehouses
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                :variant="!createForm.has_all_warehouse_access ? 'default' : 'outline'"
                                :disabled="isCreateSuperAdminRole"
                                @click="setWarehouseScopeMode('create', false)"
                            >
                                Specific Warehouses
                            </Button>
                        </div>

                        <div v-if="!createForm.has_all_warehouse_access && !isCreateSuperAdminRole" class="space-y-2">
                            <div v-if="createWarehouseOptions.length === 0" class="rounded-md border border-dashed p-3 text-xs text-muted-foreground">
                                No active warehouses are available for assignment.
                            </div>
                            <div v-else class="max-h-44 space-y-2 overflow-y-auto rounded-md border p-2.5">
                                <label
                                    v-for="warehouse in createWarehouseOptions"
                                    :key="warehouse.id"
                                    class="flex cursor-pointer items-start gap-2.5 text-sm"
                                >
                                    <Checkbox
                                        :checked="createForm.warehouse_ids.includes(warehouse.id)"
                                        class="mt-0.5"
                                        @update:checked="(checked: boolean) => toggleWarehouse('create', warehouse.id, checked)"
                                    />
                                    <div class="leading-tight">
                                        <div class="font-mono text-xs font-medium">{{ warehouse.code }}</div>
                                        <div class="text-xs text-muted-foreground">{{ warehouse.name }}</div>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <InputError :message="firstWarehouseError(createForm.errors)" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="create-password">Temporary Password</Label>
                        <div class="flex gap-2">
                            <Input id="create-password" v-model="createForm.password" type="text" required minlength="8" />
                            <Button type="button" variant="outline" size="icon" title="Generate password" @click="fillGeneratedPassword('create')">
                                <RefreshCw class="h-4 w-4" />
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                title="Copy password"
                                :disabled="!createForm.password"
                                @click="copyPassword('create')"
                            >
                                <Check v-if="copiedTarget === 'create'" class="h-4 w-4 text-emerald-600" />
                                <Copy v-else class="h-4 w-4" />
                            </Button>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            Share this password securely. The staff member will see a reminder banner until changed.
                        </p>
                        <InputError :message="createForm.errors.password" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isCreateOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="createForm.processing">Create Staff</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isEditOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Edit Staff Member</DialogTitle>
                    <DialogDescription>Update profile details, assigned role, and warehouse scope for {{ selectedStaff?.name }}.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitEdit">
                    <div class="grid gap-2">
                        <Label for="edit-name">Full Name</Label>
                        <Input id="edit-name" v-model="editForm.name" required />
                        <InputError :message="editForm.errors.name" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="edit-email">Email Address</Label>
                        <Input id="edit-email" v-model="editForm.email" type="email" required />
                        <InputError :message="editForm.errors.email" />
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="edit-phone">Phone (Optional)</Label>
                            <Input id="edit-phone" v-model="editForm.phone" />
                            <InputError :message="editForm.errors.phone" />
                        </div>

                        <div class="grid gap-2">
                            <Label for="edit-position">Position (Optional)</Label>
                            <Input id="edit-position" v-model="editForm.position" />
                            <InputError :message="editForm.errors.position" />
                        </div>
                    </div>

                    <div class="grid gap-2">
                        <Label for="edit-role">Role</Label>
                        <select
                            id="edit-role"
                            v-model="editForm.role"
                            required
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option v-for="role in roles" :key="role" :value="role">{{ role }}</option>
                        </select>
                        <InputError :message="editForm.errors.role" />
                    </div>

                    <div class="space-y-3 rounded-lg border p-3.5">
                        <div class="space-y-1">
                            <Label>Warehouse Scope</Label>
                            <p v-if="isEditSuperAdminRole" class="text-xs text-muted-foreground">
                                Super Admin accounts always have access to all warehouses.
                            </p>
                            <p v-else-if="!actorWarehouseScope.has_all_access" class="text-xs text-muted-foreground">
                                Your account is limited to specific warehouses. You can only assign warehouses within your scope.
                            </p>
                        </div>

                        <div class="grid grid-cols-2 gap-2">
                            <Button
                                type="button"
                                size="sm"
                                :variant="editForm.has_all_warehouse_access ? 'default' : 'outline'"
                                :disabled="isEditSuperAdminRole || !actorWarehouseScope.has_all_access"
                                @click="setWarehouseScopeMode('edit', true)"
                            >
                                All Warehouses
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                :variant="!editForm.has_all_warehouse_access ? 'default' : 'outline'"
                                :disabled="isEditSuperAdminRole"
                                @click="setWarehouseScopeMode('edit', false)"
                            >
                                Specific Warehouses
                            </Button>
                        </div>

                        <div v-if="!editForm.has_all_warehouse_access && !isEditSuperAdminRole" class="space-y-2">
                            <div v-if="editWarehouseOptions.length === 0" class="rounded-md border border-dashed p-3 text-xs text-muted-foreground">
                                No warehouses are available for assignment.
                            </div>
                            <div v-else class="max-h-44 space-y-2 overflow-y-auto rounded-md border p-2.5">
                                <label
                                    v-for="warehouse in editWarehouseOptions"
                                    :key="warehouse.id"
                                    class="flex cursor-pointer items-start gap-2.5 text-sm"
                                >
                                    <Checkbox
                                        :checked="editForm.warehouse_ids.includes(warehouse.id)"
                                        class="mt-0.5"
                                        @update:checked="(checked: boolean) => toggleWarehouse('edit', warehouse.id, checked)"
                                    />
                                    <div class="leading-tight">
                                        <div class="flex items-center gap-1.5 font-mono text-xs font-medium">
                                            <span>{{ warehouse.code }}</span>
                                            <span
                                                v-if="!warehouse.is_active"
                                                class="rounded bg-amber-100 px-1.5 py-0.5 font-sans text-[10px] font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                                            >
                                                (Inactive)
                                            </span>
                                        </div>
                                        <div class="text-xs text-muted-foreground">{{ warehouse.name }}</div>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <InputError :message="firstWarehouseError(editForm.errors)" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isEditOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="editForm.processing">Save Changes</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isResetOpen">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Reset Temporary Password</DialogTitle>
                    <DialogDescription
                        >Set a new temporary password for {{ selectedStaff?.name }}. They will be reminded to change it on next
                        login.</DialogDescription
                    >
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitReset">
                    <div class="grid gap-2">
                        <Label for="reset-password">New Temporary Password</Label>
                        <div class="flex gap-2">
                            <Input id="reset-password" v-model="resetForm.password" type="text" required minlength="8" />
                            <Button type="button" variant="outline" size="icon" title="Generate password" @click="fillGeneratedPassword('reset')">
                                <RefreshCw class="h-4 w-4" />
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                title="Copy password"
                                :disabled="!resetForm.password"
                                @click="copyPassword('reset')"
                            >
                                <Check v-if="copiedTarget === 'reset'" class="h-4 w-4 text-emerald-600" />
                                <Copy v-else class="h-4 w-4" />
                            </Button>
                        </div>
                        <InputError :message="resetForm.errors.password" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isResetOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="resetForm.processing">Reset Password</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
