<script setup lang="ts">
import { Button } from '@/components/ui/button';
import type { SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ArrowLeft, FileQuestion, RefreshCw, ServerCrash, ShieldAlert, TimerReset, Wrench } from 'lucide-vue-next';
import { computed, type Component } from 'vue';

interface ErrorCopy {
    badge: string;
    title: string;
    description: string;
    icon: Component;
    preferRefresh: boolean;
}

const props = defineProps<{
    status: number;
}>();

const page = usePage<SharedData>();

const isAuthenticated = computed(() => Boolean(page.props?.auth?.user));
const primaryHref = computed(() => (isAuthenticated.value ? '/dashboard' : '/login'));
const primaryLabel = computed(() => (isAuthenticated.value ? 'Back to Dashboard' : 'Go to Sign In'));

const errorMap: Record<number, ErrorCopy> = {
    403: {
        badge: 'Access Restricted',
        title: 'Access denied',
        description: 'You do not have permission to access this resource. Contact your administrator if you believe this is an error.',
        icon: ShieldAlert,
        preferRefresh: false,
    },
    404: {
        badge: 'Not Found',
        title: 'Page not found',
        description: 'The page you are looking for does not exist or may have been moved to another location.',
        icon: FileQuestion,
        preferRefresh: false,
    },
    429: {
        badge: 'Rate Limit Reached',
        title: 'Too many requests',
        description: 'You have sent too many requests in a short period. Please wait a moment before trying again.',
        icon: TimerReset,
        preferRefresh: true,
    },
    500: {
        badge: 'Server Error',
        title: 'Something went wrong',
        description: 'An unexpected error occurred while processing your request. Please try again in a moment.',
        icon: ServerCrash,
        preferRefresh: true,
    },
    503: {
        badge: 'Maintenance',
        title: 'Service temporarily unavailable',
        description: 'The system is currently undergoing maintenance or experiencing high load. Please refresh shortly.',
        icon: Wrench,
        preferRefresh: true,
    },
};

const details = computed<ErrorCopy>(
    () =>
        errorMap[props.status] ?? {
            badge: 'Unexpected Error',
            title: 'Unable to complete request',
            description: 'An unexpected error occurred while loading this page. Please try again or return to the main screen.',
            icon: ServerCrash,
            preferRefresh: true,
        },
);

const goBack = (): void => {
    if (typeof window !== 'undefined' && window.history.length > 1) {
        window.history.back();
        return;
    }

    if (typeof window !== 'undefined') {
        window.location.href = primaryHref.value;
    }
};

const refreshPage = (): void => {
    if (typeof window !== 'undefined') {
        window.location.reload();
    }
};
</script>

<template>
    <Head :title="`${status} - ${details.title}`" />

    <div class="flex min-h-screen items-center justify-center bg-background p-6 text-foreground">
        <main class="w-full max-w-md rounded-xl border border-border bg-card p-8 text-center shadow-sm" role="alert">
            <div class="mx-auto mb-5 flex h-12 w-12 items-center justify-center rounded-full bg-muted text-foreground">
                <component :is="details.icon" class="h-6 w-6" />
            </div>

            <span class="mb-3 inline-block rounded-full bg-muted px-3 py-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                {{ details.badge }} &middot; HTTP {{ status }}
            </span>

            <h1 class="mb-2 text-2xl font-semibold tracking-tight text-foreground">
                {{ details.title }}
            </h1>

            <p class="mb-6 text-sm leading-relaxed text-muted-foreground">
                {{ details.description }}
            </p>

            <div class="flex flex-col justify-center gap-3 sm:flex-row">
                <Button as-child>
                    <Link :href="primaryHref">
                        {{ primaryLabel }}
                    </Link>
                </Button>

                <Button v-if="details.preferRefresh" variant="outline" @click="refreshPage">
                    <RefreshCw class="h-4 w-4" />
                    Refresh Page
                </Button>

                <Button v-else variant="outline" @click="goBack">
                    <ArrowLeft class="h-4 w-4" />
                    Go Back
                </Button>
            </div>
        </main>
    </div>
</template>
