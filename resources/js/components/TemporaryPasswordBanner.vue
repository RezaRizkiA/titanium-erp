<script setup lang="ts">
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { AlertTriangle } from 'lucide-vue-next';
import { computed } from 'vue';

const page = usePage<SharedData>();
const showBanner = computed(() => Boolean(page.props.auth?.user?.must_change_password));
</script>

<template>
    <div
        v-if="showBanner"
        role="alert"
        class="flex flex-wrap items-center justify-between gap-3 border-b border-amber-300 bg-amber-50 px-4 py-2.5 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"
    >
        <div class="flex items-center gap-2">
            <AlertTriangle class="h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400" />
            <span>You are currently using a temporary password. Please update your password to secure your account.</span>
        </div>
        <Link
            :href="route('password.edit')"
            class="shrink-0 font-medium underline underline-offset-4 hover:text-amber-900 dark:hover:text-amber-100"
        >
            Change Password
        </Link>
    </div>
</template>
