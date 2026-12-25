<script setup lang="ts">
import { type PaginationLink } from '@/types';
import { Link } from '@inertiajs/vue3';

withDefaults(
    defineProps<{
        links: PaginationLink[];
        from: number | null;
        to: number | null;
        total: number;
        itemLabel?: string;
    }>(),
    {
        itemLabel: 'entries',
    },
);

const formatPaginationLabel = (label: string): string => {
    return label
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»')
        .replace(/&hellip;/g, '…')
        .replace(/&amp;/g, '&');
};
</script>

<template>
    <div v-if="total > 0" class="flex flex-col items-center justify-between gap-3 border-t px-4 py-3 text-xs text-muted-foreground sm:flex-row">
        <span>Showing {{ from ?? 0 }}–{{ to ?? 0 }} of {{ total }} {{ itemLabel }}</span>
        <nav aria-label="Pagination" class="flex flex-wrap items-center gap-1">
            <template v-for="(link, index) in links" :key="index">
                <Link
                    v-if="link.url"
                    :href="link.url"
                    preserve-scroll
                    :aria-current="link.active ? 'page' : undefined"
                    class="inline-flex h-8 min-w-8 items-center justify-center rounded-md border px-2.5 text-xs transition-colors"
                    :class="
                        link.active
                            ? 'border-primary bg-primary text-primary-foreground'
                            : 'border-input bg-background hover:bg-accent hover:text-accent-foreground'
                    "
                >
                    {{ formatPaginationLabel(link.label) }}
                </Link>
                <span
                    v-else
                    aria-disabled="true"
                    class="inline-flex h-8 min-w-8 items-center justify-center rounded-md border border-input/60 px-2.5 text-xs opacity-50"
                >
                    {{ formatPaginationLabel(link.label) }}
                </span>
            </template>
        </nav>
    </div>
</template>
