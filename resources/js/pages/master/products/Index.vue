<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import TablePagination from '@/components/TablePagination.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermission } from '@/composables/usePermission';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency } from '@/lib/formatters';
import { type BreadcrumbItem, type PaginatedData, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2, Pencil, Plus, Search, XCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface CatalogOption {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
}

interface ProductRow {
    id: number;
    sku: string;
    name: string;
    category_id: number;
    uom_id: number;
    category: CatalogOption | null;
    uom: CatalogOption | null;
    purchase_price: string;
    selling_price: string;
    min_stock: number;
    description: string | null;
    is_active: boolean;
}

interface Filters {
    search: string;
    category_id: string;
    uom_id: string;
    status: string;
}

const props = defineProps<{
    products: PaginatedData<ProductRow>;
    categories: CatalogOption[];
    uoms: CatalogOption[];
    filters: Filters;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Products',
        href: '/master/products',
    },
];

const page = usePage<SharedData>();
const { can } = usePermission();

const flashSuccess = computed(() => page.props.flash?.success ?? null);
const flashError = computed(() => page.props.flash?.error ?? null);
const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');

const search = ref(props.filters.search);
const categoryFilter = ref(props.filters.category_id);
const uomFilter = ref(props.filters.uom_id);
const statusFilter = ref(props.filters.status);

watch(
    () => props.filters,
    (nextFilters) => {
        search.value = nextFilters.search;
        categoryFilter.value = nextFilters.category_id;
        uomFilter.value = nextFilters.uom_id;
        statusFilter.value = nextFilters.status;
    },
);

const isCreateOpen = ref(false);
const isEditOpen = ref(false);
const selectedProduct = ref<ProductRow | null>(null);

const createForm = useForm({
    sku: '',
    name: '',
    category_id: '' as number | string,
    uom_id: '' as number | string,
    purchase_price: '0',
    selling_price: '0',
    min_stock: '0',
    description: '',
});

const editForm = useForm({
    sku: '',
    name: '',
    category_id: '' as number | string,
    uom_id: '' as number | string,
    purchase_price: '0',
    selling_price: '0',
    min_stock: '0',
    description: '',
});

const activeCategories = computed(() => props.categories.filter((category) => category.is_active));
const activeUoms = computed(() => props.uoms.filter((uom) => uom.is_active));

const editCategories = computed(() => {
    const currentId = selectedProduct.value?.category_id;
    return props.categories.filter((category) => category.is_active || category.id === currentId);
});

const editUoms = computed(() => {
    const currentId = selectedProduct.value?.uom_id;
    return props.uoms.filter((uom) => uom.is_active || uom.id === currentId);
});

const isBelowCost = (purchasePrice: number | string, sellingPrice: number | string): boolean => {
    return Number(sellingPrice) < Number(purchasePrice);
};

const isCreateBelowCost = computed(() => isBelowCost(createForm.purchase_price, createForm.selling_price));
const isEditBelowCost = computed(() => isBelowCost(editForm.purchase_price, editForm.selling_price));

const optionLabel = (option: CatalogOption): string => {
    return option.is_active ? `${option.code} — ${option.name}` : `${option.code} — ${option.name} (Inactive)`;
};

const applyFilters = (): void => {
    router.get(
        route('master.products.index'),
        {
            search: search.value || undefined,
            category_id: categoryFilter.value || undefined,
            uom_id: uomFilter.value || undefined,
            status: statusFilter.value || undefined,
        },
        {
            preserveState: true,
            replace: true,
        },
    );
};

const resetFilters = (): void => {
    search.value = '';
    categoryFilter.value = '';
    uomFilter.value = '';
    statusFilter.value = '';
    applyFilters();
};

const openCreateDialog = (): void => {
    createForm.reset();
    createForm.clearErrors();
    createForm.purchase_price = '0';
    createForm.selling_price = '0';
    createForm.min_stock = '0';
    isCreateOpen.value = true;
};

const submitCreate = (): void => {
    createForm.post(route('master.products.store'), {
        preserveScroll: true,
        onSuccess: () => {
            isCreateOpen.value = false;
            createForm.reset();
        },
    });
};

const openEditDialog = (product: ProductRow): void => {
    selectedProduct.value = product;
    editForm.clearErrors();
    editForm.sku = product.sku;
    editForm.name = product.name;
    editForm.category_id = product.category_id;
    editForm.uom_id = product.uom_id;
    editForm.purchase_price = product.purchase_price;
    editForm.selling_price = product.selling_price;
    editForm.min_stock = String(product.min_stock);
    editForm.description = product.description ?? '';
    isEditOpen.value = true;
};

const submitEdit = (): void => {
    if (!selectedProduct.value) {
        return;
    }

    editForm.put(route('master.products.update', { product: selectedProduct.value.id }), {
        preserveScroll: true,
        onSuccess: () => {
            isEditOpen.value = false;
            selectedProduct.value = null;
        },
    });
};

const toggleStatus = (product: ProductRow): void => {
    router.patch(
        route('master.products.toggle-status', { product: product.id }),
        {},
        {
            preserveScroll: true,
        },
    );
};
</script>

<template>
    <Head title="Products" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4 md:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">Products</h1>
                    <p class="text-sm text-muted-foreground">Manage catalog SKUs with a single base unit of measure and reference prices.</p>
                </div>

                <Button v-if="can('products.create')" @click="openCreateDialog">
                    <Plus class="mr-2 h-4 w-4" />
                    Add Product
                </Button>
            </div>

            <div
                v-if="flashSuccess"
                class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200"
            >
                {{ flashSuccess }}
            </div>

            <div
                v-if="flashError"
                class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200"
            >
                {{ flashError }}
            </div>

            <Card>
                <CardHeader class="pb-4">
                    <CardTitle class="text-base">Filters</CardTitle>
                    <CardDescription>Search by SKU or product name, or narrow by category, unit of measure, and status.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-[1fr_180px_160px_150px_auto]" @submit.prevent="applyFilters">
                        <div class="relative">
                            <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-muted-foreground" />
                            <Input v-model="search" class="pl-9" placeholder="Search SKU or name..." />
                        </div>

                        <select
                            v-model="categoryFilter"
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option value="">All Categories</option>
                            <option v-for="category in categories" :key="category.id" :value="String(category.id)">
                                {{ optionLabel(category) }}
                            </option>
                        </select>

                        <select
                            v-model="uomFilter"
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option value="">All UoMs</option>
                            <option v-for="uom in uoms" :key="uom.id" :value="String(uom.id)">
                                {{ optionLabel(uom) }}
                            </option>
                        </select>

                        <select
                            v-model="statusFilter"
                            class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        >
                            <option value="">All Statuses</option>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>

                        <div class="flex gap-2">
                            <Button type="submit">Apply</Button>
                            <Button type="button" variant="outline" @click="resetFilters">Reset</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="p-0">
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b bg-muted/40 text-left text-xs font-medium uppercase tracking-wider text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-3">SKU</th>
                                    <th class="px-4 py-3">Product &amp; Description</th>
                                    <th class="px-4 py-3">Category</th>
                                    <th class="px-4 py-3">UoM</th>
                                    <th class="px-4 py-3 text-right">Ref. Purchase Price</th>
                                    <th class="px-4 py-3 text-right">Ref. Selling Price</th>
                                    <th class="px-4 py-3 text-right">Min Stock</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th v-if="can('products.update')" class="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-if="products.data.length === 0">
                                    <td :colspan="can('products.update') ? 9 : 8" class="px-4 py-10 text-center text-muted-foreground">
                                        No products match the selected filters.
                                    </td>
                                </tr>
                                <tr v-for="product in products.data" :key="product.id" class="hover:bg-muted/20">
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-md border bg-muted px-2 py-0.5 font-mono text-xs font-medium">
                                            {{ product.sku }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-medium">{{ product.name }}</div>
                                        <div class="text-xs text-muted-foreground">{{ product.description || '-' }}</div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div v-if="product.category" class="flex flex-col">
                                            <span class="font-mono text-xs font-medium">{{ product.category.code }}</span>
                                            <span class="text-xs text-muted-foreground">
                                                {{ product.category.name }}
                                                <span v-if="!product.category.is_active">(Inactive)</span>
                                            </span>
                                        </div>
                                        <span v-else>-</span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span v-if="product.uom" class="inline-flex rounded-md border bg-muted/60 px-2 py-0.5 font-mono text-xs">
                                            {{ product.uom.code }}
                                        </span>
                                        <span v-else>-</span>
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums">
                                        {{ formatCurrency(product.purchase_price, currencyCode) }}
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums">
                                        <div>{{ formatCurrency(product.selling_price, currencyCode) }}</div>
                                        <span
                                            v-if="isBelowCost(product.purchase_price, product.selling_price)"
                                            class="mt-0.5 inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                                        >
                                            <AlertTriangle class="h-3 w-3" />
                                            Below Cost
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums">
                                        {{ product.min_stock }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium',
                                                product.is_active
                                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                    : 'bg-zinc-200 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
                                            ]"
                                        >
                                            {{ product.is_active ? 'Active' : 'Inactive' }}
                                        </span>
                                    </td>
                                    <td v-if="can('products.update')" class="px-4 py-3">
                                        <div class="flex justify-end gap-1">
                                            <Button variant="ghost" size="sm" @click="openEditDialog(product)">
                                                <Pencil class="mr-1.5 h-3.5 w-3.5" />
                                                Edit
                                            </Button>
                                            <Button variant="ghost" size="sm" @click="toggleStatus(product)">
                                                <component :is="product.is_active ? XCircle : CheckCircle2" class="mr-1.5 h-3.5 w-3.5" />
                                                {{ product.is_active ? 'Deactivate' : 'Activate' }}
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        :links="products.links"
                        :from="products.from"
                        :to="products.to"
                        :total="products.total"
                        item-label="products"
                    />
                </CardContent>
            </Card>
        </div>

        <Dialog v-model:open="isCreateOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Add Product</DialogTitle>
                    <DialogDescription>Register a new catalog SKU. SKUs are automatically stored in uppercase.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitCreate">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-product-sku">SKU</Label>
                            <Input id="create-product-sku" v-model="createForm.sku" placeholder="ELK-CBL-NYM315" required />
                            <InputError :message="createForm.errors.sku" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-product-name">Product Name</Label>
                            <Input id="create-product-name" v-model="createForm.name" placeholder="NYM Cable 3x1.5mm" required />
                            <InputError :message="createForm.errors.name" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="create-product-category">Category</Label>
                            <select
                                id="create-product-category"
                                v-model="createForm.category_id"
                                required
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="" disabled>Select category</option>
                                <option v-for="category in activeCategories" :key="category.id" :value="category.id">
                                    {{ optionLabel(category) }}
                                </option>
                            </select>
                            <InputError :message="createForm.errors.category_id" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-product-uom">Base Unit of Measure</Label>
                            <select
                                id="create-product-uom"
                                v-model="createForm.uom_id"
                                required
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option value="" disabled>Select UoM</option>
                                <option v-for="uom in activeUoms" :key="uom.id" :value="uom.id">
                                    {{ optionLabel(uom) }}
                                </option>
                            </select>
                            <InputError :message="createForm.errors.uom_id" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-3">
                        <div class="space-y-2">
                            <Label for="create-product-purchase-price">Ref. Purchase Price ({{ currencyCode }})</Label>
                            <Input
                                id="create-product-purchase-price"
                                v-model="createForm.purchase_price"
                                type="number"
                                step="0.01"
                                min="0"
                                required
                            />
                            <InputError :message="createForm.errors.purchase_price" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-product-selling-price">Ref. Selling Price ({{ currencyCode }})</Label>
                            <Input
                                id="create-product-selling-price"
                                v-model="createForm.selling_price"
                                type="number"
                                step="0.01"
                                min="0"
                                required
                            />
                            <InputError :message="createForm.errors.selling_price" />
                        </div>

                        <div class="space-y-2">
                            <Label for="create-product-min-stock">Min Stock</Label>
                            <Input id="create-product-min-stock" v-model="createForm.min_stock" type="number" step="1" min="0" required />
                            <InputError :message="createForm.errors.min_stock" />
                        </div>
                    </div>

                    <div
                        v-if="isCreateBelowCost"
                        class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200"
                    >
                        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
                        <span>Reference selling price is lower than reference purchase price. Verify if this is intentional.</span>
                    </div>

                    <div class="space-y-2">
                        <Label for="create-product-description">Description</Label>
                        <textarea
                            id="create-product-description"
                            v-model="createForm.description"
                            rows="3"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            placeholder="Optional product specifications..."
                        />
                        <InputError :message="createForm.errors.description" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isCreateOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="createForm.processing">Save Product</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="isEditOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Edit Product</DialogTitle>
                    <DialogDescription>Update product catalog details for {{ selectedProduct?.sku }}.</DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submitEdit">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-product-sku">SKU</Label>
                            <Input id="edit-product-sku" v-model="editForm.sku" required />
                            <InputError :message="editForm.errors.sku" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-product-name">Product Name</Label>
                            <Input id="edit-product-name" v-model="editForm.name" required />
                            <InputError :message="editForm.errors.name" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <Label for="edit-product-category">Category</Label>
                            <select
                                id="edit-product-category"
                                v-model="editForm.category_id"
                                required
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option v-for="category in editCategories" :key="category.id" :value="category.id">
                                    {{ optionLabel(category) }}
                                </option>
                            </select>
                            <InputError :message="editForm.errors.category_id" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-product-uom">Base Unit of Measure</Label>
                            <select
                                id="edit-product-uom"
                                v-model="editForm.uom_id"
                                required
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            >
                                <option v-for="uom in editUoms" :key="uom.id" :value="uom.id">
                                    {{ optionLabel(uom) }}
                                </option>
                            </select>
                            <InputError :message="editForm.errors.uom_id" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-3">
                        <div class="space-y-2">
                            <Label for="edit-product-purchase-price">Ref. Purchase Price ({{ currencyCode }})</Label>
                            <Input
                                id="edit-product-purchase-price"
                                v-model="editForm.purchase_price"
                                type="number"
                                step="0.01"
                                min="0"
                                required
                            />
                            <InputError :message="editForm.errors.purchase_price" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-product-selling-price">Ref. Selling Price ({{ currencyCode }})</Label>
                            <Input
                                id="edit-product-selling-price"
                                v-model="editForm.selling_price"
                                type="number"
                                step="0.01"
                                min="0"
                                required
                            />
                            <InputError :message="editForm.errors.selling_price" />
                        </div>

                        <div class="space-y-2">
                            <Label for="edit-product-min-stock">Min Stock</Label>
                            <Input id="edit-product-min-stock" v-model="editForm.min_stock" type="number" step="1" min="0" required />
                            <InputError :message="editForm.errors.min_stock" />
                        </div>
                    </div>

                    <div
                        v-if="isEditBelowCost"
                        class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200"
                    >
                        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
                        <span>Reference selling price is lower than reference purchase price. Verify if this is intentional.</span>
                    </div>

                    <div class="space-y-2">
                        <Label for="edit-product-description">Description</Label>
                        <textarea
                            id="edit-product-description"
                            v-model="editForm.description"
                            rows="3"
                            class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        />
                        <InputError :message="editForm.errors.description" />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="isEditOpen = false">Cancel</Button>
                        <Button type="submit" :disabled="editForm.processing">Update Product</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
