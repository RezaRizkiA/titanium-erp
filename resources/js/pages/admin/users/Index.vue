<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Check, Copy, KeyRound, Pencil, Plus, RefreshCw, Search, UserCheck, UserX } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface StaffRow {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    position: string | null;
    is_active: boolean;
    must_change_password: boolean;
    last_login_at: string | null;
    role: string | null;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface PaginatedUsers {
    data: StaffRow[];
    links: PaginationLink[];
    from: number | null;
    to: number | null;
    total: number;
}

interface Filters {
    search: string;
    role: string;
    status: string;
}

const props = defineProps<{
    users: PaginatedUsers;
    roles: string[];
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
const flashSuccess = computed(() => page.props.flash?.success ?? null);
const flashError = computed(() => page.props.flash?.error ?? null);

const search = ref(props.filters.search);
const roleFilter = ref(props.filters.role);
const statusFilter = ref(props.filters.status);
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
});

const editForm = useForm({
    name: '',
    email: '',
    phone: '',
    position: '',
    role: '',
});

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
    statusFilter.value = '';
    applyFilters();
};

const openCreateDialog = (): void => {
    createForm.reset();
    createForm.clearErrors();
    createForm.role = props.roles[0] ?? '';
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

const formatPaginationLabel = (label: string): string => {
    return label.replace(/&laquo;/g, '«').replace(/&raquo;/g, '»');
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
                    <CardDescription>Search by name or email, or narrow by role and account status.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-[1fr_200px_180px_auto]" @submit.prevent="applyFilters">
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
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3">Last Login</th>
                                    <th v-if="can('users.update')" class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="users.data.length === 0">
                                    <td :colspan="can('users.update') ? 6 : 5" class="px-4 py-10 text-center text-muted-foreground">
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

                    <div
                        v-if="users.total > 0"
                        class="flex flex-col items-center justify-between gap-3 border-t px-4 py-3 text-xs text-muted-foreground sm:flex-row"
                    >
                        <div>Showing {{ users.from }}–{{ users.to }} of {{ users.total }} staff members</div>
                        <div class="flex flex-wrap items-center gap-1">
                            <template v-for="(link, index) in users.links" :key="index">
                                <Link
                                    v-if="link.url"
                                    :href="link.url"
                                    preserve-scroll
                                    :class="[
                                        'inline-flex h-8 min-w-8 items-center justify-center rounded-md border px-2.5 text-xs transition-colors',
                                        link.active
                                            ? 'border-primary bg-primary text-primary-foreground'
                                            : 'hover:bg-accent hover:text-accent-foreground',
                                    ]"
                                >
                                    {{ formatPaginationLabel(link.label) }}
                                </Link>
                                <span v-else class="inline-flex h-8 min-w-8 items-center justify-center rounded-md border px-2.5 text-xs opacity-50">
                                    {{ formatPaginationLabel(link.label) }}
                                </span>
                            </template>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="isCreateOpen">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Add Staff Member</DialogTitle>
                    <DialogDescription>Create an internal staff account with a temporary password.</DialogDescription>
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
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Edit Staff Member</DialogTitle>
                    <DialogDescription>Update profile details and assigned role for {{ selectedStaff?.name }}.</DialogDescription>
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
