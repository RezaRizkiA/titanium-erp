<script setup lang="ts">
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { Info } from 'lucide-vue-next';
import { computed } from 'vue';

const page = usePage<SharedData>();
const showBanner = computed(() => Boolean(page.props.demo?.enabled));
const resetTime = computed(() => page.props.demo?.reset_time ?? '03:00');
const resetTimezone = computed(() => page.props.demo?.reset_timezone ?? 'Asia/Jakarta');
</script>

<template>
    <div
        v-if="showBanner"
        role="status"
        class="flex flex-wrap items-center justify-between gap-3 border-b border-sky-200 bg-sky-50 px-4 py-2.5 text-sm text-sky-950 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
    >
        <div class="flex items-center gap-2">
            <Info class="h-4 w-4 shrink-0 text-sky-600 dark:text-sky-400" />
            <span>
                Public Demo Mode — Explore freely. Seeded demo accounts are protected and data resets daily at {{ resetTime }} {{ resetTimezone }}.
            </span>
        </div>
    </div>
</template>
