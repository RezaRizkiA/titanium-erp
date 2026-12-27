<script setup lang="ts">
import StockOpnameForm, {
    type OpnameProductOption,
    type OpnameTypeOption,
    type OpnameWarehouseOption,
} from '@/components/inventory/StockOpnameForm.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';

defineProps<{
    warehouses: OpnameWarehouseOption[];
    products: OpnameProductOption[];
    types: OpnameTypeOption[];
    stockByWarehouse: Record<string, Record<string, number>>;
    initializedProductIdsByWarehouse: Record<string, number[]>;
    defaultCountedAt: string;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Stock Opnames',
        href: '/inventory/stock-opnames',
    },
    {
        title: 'New Opname',
        href: '/inventory/stock-opnames/create',
    },
];
</script>

<template>
    <Head title="New Stock Opname" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">New Stock Opname</h1>
                <p class="text-sm text-muted-foreground">Create a draft opening stock initialization or periodic physical count sheet.</p>
            </div>

            <StockOpnameForm
                :warehouses="warehouses"
                :products="products"
                :types="types"
                :stock-by-warehouse="stockByWarehouse"
                :initialized-product-ids-by-warehouse="initializedProductIdsByWarehouse"
                :default-counted-at="defaultCountedAt"
                :submit-url="route('inventory.stock-opnames.store')"
                method="post"
                :cancel-href="route('inventory.stock-opnames.index')"
                submit-label="Create Draft Opname"
            />
        </div>
    </AppLayout>
</template>
