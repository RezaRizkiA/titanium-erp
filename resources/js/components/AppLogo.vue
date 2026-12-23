<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Props {
    class?: string;
}

defineProps<Props>();

const page = usePage<SharedData>();
const company = computed(() => page.props.company);
</script>

<template>
    <div
        class="flex aspect-square size-8 shrink-0 items-center justify-center overflow-hidden rounded-md"
        :class="company?.logo_url ? 'border border-sidebar-border bg-background' : 'bg-sidebar-primary text-sidebar-primary-foreground'"
    >
        <img v-if="company?.logo_url" :src="company.logo_url" :alt="company.name" class="size-full object-contain" />
        <AppLogoIcon v-else class="size-5 fill-current text-white dark:text-black" />
    </div>
    <div class="ml-1 grid flex-1 text-left text-sm">
        <span class="mb-0.5 truncate font-semibold leading-none">{{ company?.name ?? 'PT Titanium Jaya Distribusi' }}</span>
    </div>
</template>
