<script setup lang="ts">
import StockOpnameForm, {
    type OpnameFormInitialValues,
    type OpnameProductOption,
    type OpnameTypeOption,
    type OpnameWarehouseOption,
} from '@/components/inventory/StockOpnameForm.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';

interface EditableOpname extends OpnameFormInitialValues {
    id: number;
    opname_number: string;
}

const props = defineProps<{
    opname: EditableOpname;
    warehouses: OpnameWarehouseOption[];
    products: OpnameProductOption[];
    types: OpnameTypeOption[];
    stockByWarehouse: Record<string, Record<string, number>>;
    initializedProductIdsByWarehouse: Record<string, number[]>;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Stock Opnames',
        href: '/inventory/stock-opnames',
    },
    {
        title: props.opname.opname_number,
        href: `/inventory/stock-opnames/${props.opname.id}`,
    },
    {
        title: 'Edit Draft',
        href: `/inventory/stock-opnames/${props.opname.id}/edit`,
    },
];
</script>

<template>
    <Head :title="`Edit ${opname.opname_number}`" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Edit Draft {{ opname.opname_number }}</h1>
                <p class="text-sm text-muted-foreground">Modify warehouse, type, counted date, or SKU quantities before submitting for approval.</p>
            </div>

            <StockOpnameForm
                :warehouses="warehouses"
                :products="products"
                :types="types"
                :stock-by-warehouse="stockByWarehouse"
                :initialized-product-ids-by-warehouse="initializedProductIdsByWarehouse"
                :initial-values="opname"
                :submit-url="route('inventory.stock-opnames.update', { stockOpname: opname.id })"
                method="put"
                :cancel-href="route('inventory.stock-opnames.show', { stockOpname: opname.id })"
                submit-label="Save Draft Changes"
            />
        </div>
    </AppLayout>
</template>
