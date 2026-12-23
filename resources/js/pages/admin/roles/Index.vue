<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Eye, Lock, Pencil, Plus, ShieldCheck, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface PermissionOption {
    name: string;
    label: string;
}

interface RoleRow {
    id: number;
    name: string;
    is_system: boolean;
    users_count: number;
    permissions: string[];
}

const SUPER_ADMIN_ROLE = 'Super Admin';

const props = defineProps<{
    roles: RoleRow[];
    permissionGroups: Record<string, PermissionOption[]>;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Roles & Permissions',
        href: '/admin/roles',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const flashSuccess = computed(() => page.props.flash?.success ?? null);
const flashError = computed(() => page.props.flash?.error ?? null);
const actionError = ref<string | null>(null);

const totalPermissionsCount = computed(() => {
    return Object.values(props.permissionGroups).reduce((sum, items) => sum + items.length, 0);
});

const isCreateOpen = ref(false);
const isEditOpen = ref(false);
const isViewOpen = ref(false);
const isDeleteOpen = ref(false);
const selectedRole = ref<RoleRow | null>(null);
const isDeleting = ref(false);

const createForm = useForm<{
    name: string;
    permissions: string[];
}>({
    name: '',
    permissions: [],
});

const editForm = useForm<{
    name: string;
    permissions: string[];
}>({
    name: '',
    permissions: [],
});

const isSuperAdminRole = (role: RoleRow): boolean => role.name === SUPER_ADMIN_ROLE;

const firstPermissionError = (errors: Record<string, string | undefined>): string | undefined => {
    if (errors.permissions) {
        return errors.permissions;
    }

    const nestedKey = Object.keys(errors).find((key) => key.startsWith('permissions.'));
    return nestedKey ? errors[nestedKey] : undefined;
};

const togglePermission = (target: 'create' | 'edit', permissionName: string, checked: boolean): void => {
    const form = target === 'create' ? createForm : editForm;
    const current = new Set(form.permissions);

    if (checked) {
        current.add(permissionName);
    } else {
        current.delete(permissionName);
    }

    form.permissions = Array.from(current);
};

const isGroupFullySelected = (permissions: string[], groupItems: PermissionOption[]): boolean => {
    return groupItems.length > 0 && groupItems.every((item) => permissions.includes(item.name));
};

const togglePermissionGroup = (target: 'create' | 'edit', groupItems: PermissionOption[]): void => {
    const form = target === 'create' ? createForm : editForm;
    const allSelected = isGroupFullySelected(form.permissions, groupItems);
    const current = new Set(form.permissions);

    for (const item of groupItems) {
        if (allSelected) {
            current.delete(item.name);
        } else {
            current.add(item.name);
        }
    }

    form.permissions = Array.from(current);
};

const openCreateDialog = (): void => {
    actionError.value = null;
    createForm.reset();
    createForm.clearErrors();
    isCreateOpen.value = true;
};

const submitCreate = (): void => {
    createForm.post(route('admin.roles.store'), {
        preserveScroll: true,
        onSuccess: () => {
            isCreateOpen.value = false;
            createForm.reset();
        },
    });
};

const openEditDialog = (role: RoleRow): void => {
    if (isSuperAdminRole(role)) {
        return;
    }

    actionError.value = null;
    selectedRole.value = role;
    editForm.clearErrors();
    editForm.name = role.name;
    editForm.permissions = [...role.permissions];
    isEditOpen.value = true;
};

const submitEdit = (): void => {
    if (!selectedRole.value) {
        return;
    }

    editForm.put(route('admin.roles.update', { role: selectedRole.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            isEditOpen.value = false;
            selectedRole.value = null;
        },
    });
};

const openViewDialog = (role: RoleRow): void => {
    selectedRole.value = role;
    isViewOpen.value = true;
};

const openDeleteDialog = (role: RoleRow): void => {
    if (role.is_system || role.users_count > 0) {
        return;
    }

    actionError.value = null;
    selectedRole.value = role;
    isDeleteOpen.value = true;
};

const confirmDelete = (): void => {
    if (!selectedRole.value) {
        return;
    }

    isDeleting.value = true;

    router.delete(route('admin.roles.destroy', { role: selectedRole.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            isDeleteOpen.value = false;
            selectedRole.value = null;
        },
        onError: (errors) => {
            isDeleteOpen.value = false;
            actionError.value = errors.role ?? 'Unable to delete role.';
        },
        onFinish: () => {
            isDeleting.value = false;
        },
    });
};
</script>

<template>
    <Head title="Roles & Permissions" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Roles &amp; Permissions</h1>
                    <p class="text-sm text-muted-foreground">Configure system role permission matrices and custom roles for internal staff.</p>
                </div>

                <Button v-if="can('roles.manage')" @click="openCreateDialog">
                    <Plus class="mr-2 h-4 w-4" />
                    Create Custom Role
                </Button>
            </div>

            <div
                v-if="flashSuccess"
                class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200"
            >
                {{ flashSuccess }}
            </div>

            <div
                v-if="flashError || actionError"
                class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200"
            >
                {{ actionError || flashError }}
            </div>

            <Card>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">Role</th>
                                    <th class="px-4 py-3">Type</th>
                                    <th class="px-4 py-3">Assigned Staff</th>
                                    <th class="px-4 py-3">Active Permissions</th>
                                    <th class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="role in roles" :key="role.id" class="hover:bg-muted/20">
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-2 font-medium">
                                            <ShieldCheck class="h-4 w-4 text-muted-foreground" />
                                            <span>{{ role.name }}</span>
                                        </div>
                                        <div v-if="isSuperAdminRole(role)" class="mt-0.5 text-xs text-muted-foreground">
                                            Full unrestricted access granted automatically via system gate.
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                role.is_system
                                                    ? 'bg-blue-100 text-blue-800 dark:bg-blue-950/60 dark:text-blue-300'
                                                    : 'border bg-secondary text-secondary-foreground',
                                            ]"
                                        >
                                            {{ role.is_system ? 'System' : 'Custom' }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="font-medium">{{ role.users_count }}</span>
                                        <span class="ml-1 text-muted-foreground">{{ role.users_count === 1 ? 'member' : 'members' }}</span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span v-if="isSuperAdminRole(role)" class="text-xs font-medium text-emerald-700 dark:text-emerald-400">
                                            All permissions ({{ totalPermissionsCount }})
                                        </span>
                                        <span v-else class="text-muted-foreground">
                                            {{ role.permissions.length }} of {{ totalPermissionsCount }} permissions
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center justify-end gap-1">
                                            <template v-if="isSuperAdminRole(role)">
                                                <span
                                                    class="inline-flex items-center gap-1 rounded-md bg-muted px-2.5 py-1 text-xs font-medium text-muted-foreground"
                                                >
                                                    <Lock class="h-3.5 w-3.5" />
                                                    Locked
                                                </span>
                                                <Button variant="ghost" size="sm" @click="openViewDialog(role)">
                                                    <Eye class="mr-1 h-3.5 w-3.5" />
                                                    View
                                                </Button>
                                            </template>
                                            <template v-else-if="can('roles.manage')">
                                                <Button variant="ghost" size="sm" @click="openEditDialog(role)">
                                                    <Pencil class="mr-1 h-3.5 w-3.5" />
                                                    {{ role.is_system ? 'Edit Permissions' : 'Edit' }}
                                                </Button>
                                                <Button
                                                    v-if="!role.is_system && role.users_count === 0"
                                                    variant="ghost"
                                                    size="sm"
                                                    class="text-red-600 hover:text-red-700 dark:text-red-400"
                                                    @click="openDeleteDialog(role)"
                                                >
                                                    <Trash2 class="mr-1 h-3.5 w-3.5" />
                                                    Delete
                                                </Button>
                                            </template>
                                            <template v-else>
                                                <Button variant="ghost" size="sm" @click="openViewDialog(role)">
                                                    <Eye class="mr-1 h-3.5 w-3.5" />
                                                    View Matrix
                                                </Button>
                                            </template>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="isCreateOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Create Custom Role</DialogTitle>
                    <DialogDescription>Define a custom role name and select the permissions assigned to it.</DialogDescription>
                </DialogHeader>

                <form class="space-y-5" @submit.prevent="submitCreate">
                    <div class="grid gap-2">
                        <Label for="create-role-name">Role Name</Label>
                        <Input id="create-role-name" v-model="createForm.name" placeholder="e.g. Auditor External" required maxlength="100" />
                        <InputError :message="createForm.errors.name" />
                    </div>

                    <div class="space-y-3">
                        <div class="flex items-center justify-between">
                            <Label>Permission Matrix</Label>
                            <span class="text-xs text-muted-foreground">
                                {{ createForm.permissions.length }} of {{ totalPermissionsCount }} selected
                            </span>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <div v-for="(groupItems, groupName) in permissionGroups" :key="groupName" class="rounded-lg border p-3.5">
                                <div class="mb-2.5 flex items-center justify-between border-b pb-2">
                                    <span class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                                        {{ groupName }}
                                    </span>
                                    <button
                                        type="button"
                                        class="text-xs font-medium text-primary hover:underline"
                                        @click="togglePermissionGroup('create', groupItems)"
                                    >
                                        {{ isGroupFullySelected(createForm.permissions, groupItems) ? 'Clear' : 'Select All' }}
                                    </button>
                                </div>

                                <div class="space-y-2.5">
                                    <label v-for="perm in groupItems" :key="perm.name" class="flex cursor-pointer items-start gap-2.5 text-sm">
                                        <Checkbox
                                            :checked="createForm.permissions.includes(perm.name)"
                                            class="mt-0.5"
                                            @update:checked="(checked: boolean) => togglePermission('create', perm.name, checked === true)"
                                        />
                                        <div class="leading-tight">
                                            <div class="font-medium">{{ perm.label }}</div>
                                            <div class="font-mono text-xs text-muted-foreground">{{ perm.name }}</div>
                                        </div>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <InputError :message="firstPermissionError(createForm.errors)" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isCreateOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="createForm.processing">Create Role</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isEditOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {{ selectedRole?.is_system ? `Edit Permissions — ${selectedRole.name}` : `Edit Role — ${selectedRole?.name}` }}
                    </DialogTitle>
                    <DialogDescription>
                        <template v-if="selectedRole?.is_system">
                            System role names are locked. Changes to permissions take effect immediately for assigned staff.
                        </template>
                        <template v-else> Update the custom role name and permission assignments. </template>
                    </DialogDescription>
                </DialogHeader>

                <form class="space-y-5" @submit.prevent="submitEdit">
                    <div class="grid gap-2">
                        <Label for="edit-role-name">Role Name</Label>
                        <Input id="edit-role-name" v-model="editForm.name" :disabled="selectedRole?.is_system" required maxlength="100" />
                        <p v-if="selectedRole?.is_system" class="text-xs text-muted-foreground">
                            Protected system roles cannot be renamed or deleted.
                        </p>
                        <InputError :message="editForm.errors.name" />
                    </div>

                    <div class="space-y-3">
                        <div class="flex items-center justify-between">
                            <Label>Permission Matrix</Label>
                            <span class="text-xs text-muted-foreground">
                                {{ editForm.permissions.length }} of {{ totalPermissionsCount }} selected
                            </span>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <div v-for="(groupItems, groupName) in permissionGroups" :key="groupName" class="rounded-lg border p-3.5">
                                <div class="mb-2.5 flex items-center justify-between border-b pb-2">
                                    <span class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                                        {{ groupName }}
                                    </span>
                                    <button
                                        type="button"
                                        class="text-xs font-medium text-primary hover:underline"
                                        @click="togglePermissionGroup('edit', groupItems)"
                                    >
                                        {{ isGroupFullySelected(editForm.permissions, groupItems) ? 'Clear' : 'Select All' }}
                                    </button>
                                </div>

                                <div class="space-y-2.5">
                                    <label v-for="perm in groupItems" :key="perm.name" class="flex cursor-pointer items-start gap-2.5 text-sm">
                                        <Checkbox
                                            :checked="editForm.permissions.includes(perm.name)"
                                            class="mt-0.5"
                                            @update:checked="(checked: boolean) => togglePermission('edit', perm.name, checked === true)"
                                        />
                                        <div class="leading-tight">
                                            <div class="font-medium">{{ perm.label }}</div>
                                            <div class="font-mono text-xs text-muted-foreground">{{ perm.name }}</div>
                                        </div>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <InputError :message="firstPermissionError(editForm.errors)" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isEditOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="editForm.processing">Save Changes</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isViewOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Permission Matrix — {{ selectedRole?.name }}</DialogTitle>
                    <DialogDescription>
                        <template v-if="selectedRole && isSuperAdminRole(selectedRole)">
                            Super Admin holds immutable full access to all ERP permissions.
                        </template>
                        <template v-else> Read-only view of permissions currently granted to {{ selectedRole?.name }}. </template>
                    </DialogDescription>
                </DialogHeader>

                <div v-if="selectedRole" class="grid gap-3 sm:grid-cols-2">
                    <div v-for="(groupItems, groupName) in permissionGroups" :key="groupName" class="rounded-lg border p-3.5">
                        <div class="mb-2.5 border-b pb-2 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                            {{ groupName }}
                        </div>

                        <div class="space-y-2.5">
                            <div v-for="perm in groupItems" :key="perm.name" class="flex items-start gap-2.5 text-sm">
                                <Checkbox :checked="selectedRole.permissions.includes(perm.name)" disabled class="mt-0.5" />
                                <div class="leading-tight">
                                    <div class="font-medium">{{ perm.label }}</div>
                                    <div class="font-mono text-xs text-muted-foreground">{{ perm.name }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" @click="isViewOpen = false">Close</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isDeleteOpen">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Delete Custom Role</DialogTitle>
                    <DialogDescription>
                        Are you sure you want to delete the custom role
                        <span class="font-medium text-foreground">{{ selectedRole?.name }}</span
                        >? This role has 0 assigned staff members.
                    </DialogDescription>
                </DialogHeader>

                <DialogFooter>
                    <Button type="button" variant="outline" @click="isDeleteOpen = false">Cancel</Button>
                    <Button type="button" variant="destructive" :disabled="isDeleting" @click="confirmDelete">Delete Role</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
