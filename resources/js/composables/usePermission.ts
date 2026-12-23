import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

export function usePermission() {
    const page = usePage<SharedData>();

    const isSuperAdmin = computed(() => Boolean(page.props.auth?.is_super_admin));
    const roles = computed(() => page.props.auth?.roles ?? []);
    const permissions = computed(() => page.props.auth?.permissions ?? []);

    const can = (permission: string): boolean => {
        if (isSuperAdmin.value) {
            return true;
        }

        return permissions.value.includes(permission);
    };

    const hasRole = (role: string): boolean => roles.value.includes(role);

    return {
        can,
        hasRole,
        isSuperAdmin,
    };
}
