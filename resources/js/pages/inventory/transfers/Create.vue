<script setup lang="ts">
import StockTransferForm, { type TransferProductOption, type TransferWarehouseOption } from '@/components/inventory/StockTransferForm.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';

defineProps<{
    sourceWarehouses: TransferWarehouseOption[];
    destinationWarehouses: TransferWarehouseOption[];
    products: TransferProductOption[];
    stockByWarehouse: Record<string, Record<string, number>>;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Stock Transfers',
        href: '/inventory/transfers',
    },
    {
        title: 'New Transfer',
        href: '/inventory/transfers/create',
    },
];
</script>

<template>
    <Head title="New Stock Transfer" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">New Stock Transfer</h1>
                <p class="text-sm text-muted-foreground">Create a draft inter-warehouse stock transfer. No stock moves until shipped.</p>
            </div>

            <StockTransferForm
                :source-warehouses="sourceWarehouses"
                :destination-warehouses="destinationWarehouses"
                :products="products"
                :stock-by-warehouse="stockByWarehouse"
                :submit-url="route('inventory.transfers.store')"
                method="post"
                :cancel-href="route('inventory.transfers.index')"
                submit-label="Create Draft Transfer"
            />
        </div>
    </AppLayout>
</template>
