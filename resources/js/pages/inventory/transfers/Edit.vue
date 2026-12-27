<script setup lang="ts">
import StockTransferForm, {
    type TransferFormInitialValues,
    type TransferProductOption,
    type TransferWarehouseOption,
} from '@/components/inventory/StockTransferForm.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';

interface EditableTransfer extends TransferFormInitialValues {
    id: number;
    transfer_number: string;
}

const props = defineProps<{
    transfer: EditableTransfer;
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
        title: props.transfer.transfer_number,
        href: `/inventory/transfers/${props.transfer.id}`,
    },
    {
        title: 'Edit Draft',
        href: `/inventory/transfers/${props.transfer.id}/edit`,
    },
];
</script>

<template>
    <Head :title="`Edit ${transfer.transfer_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Edit Draft {{ transfer.transfer_number }}</h1>
                <p class="text-sm text-muted-foreground">Modify route, notes, or SKU quantities before shipping.</p>
            </div>

            <StockTransferForm
                :source-warehouses="sourceWarehouses"
                :destination-warehouses="destinationWarehouses"
                :products="products"
                :stock-by-warehouse="stockByWarehouse"
                :initial-values="transfer"
                :submit-url="route('inventory.transfers.update', { transfer: transfer.id })"
                method="put"
                :cancel-href="route('inventory.transfers.show', { transfer: transfer.id })"
                submit-label="Save Draft Changes"
            />
        </div>
    </AppLayout>
</template>
