<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { usePermission } from '@/composables/usePermission';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import {
    ArrowLeftRight,
    BookOpen,
    Boxes,
    Briefcase,
    Building2,
    ClipboardCheck,
    CreditCard,
    LayoutGrid,
    Package,
    PackageCheck,
    PackageOpen,
    Receipt,
    ReceiptText,
    Scale,
    ScrollText,
    ShieldCheck,
    ShoppingBag,
    ShoppingCart,
    Tags,
    Truck,
    Users,
    Wallet,
    Warehouse,
} from 'lucide-vue-next';
import { computed } from 'vue';
import AppLogo from './AppLogo.vue';

const { can } = usePermission();
const page = usePage<SharedData>();

const mainNavItems: NavItem[] = [
    {
        title: 'Dashboard',
        href: '/dashboard',
        icon: LayoutGrid,
    },
];

const inventoryNavItems = computed<NavItem[]>(() => {
    const items: NavItem[] = [];

    if (can('inventory-stocks.view')) {
        items.push({
            title: 'Stock Balances',
            href: '/inventory/stocks',
            icon: Boxes,
        });
    }

    if (can('stock-movements.view')) {
        items.push({
            title: 'Stock Card',
            href: '/inventory/stock-movements',
            icon: BookOpen,
        });
    }

    if (can('stock-transfers.view')) {
        items.push({
            title: 'Stock Transfers',
            href: '/inventory/transfers',
            icon: ArrowLeftRight,
        });
    }

    if (can('stock-opnames.view')) {
        items.push({
            title: 'Stock Opnames',
            href: '/inventory/stock-opnames',
            icon: ClipboardCheck,
        });
    }

    return items;
});

const procurementNavItems = computed<NavItem[]>(() => {
    const items: NavItem[] = [];

    if (can('purchase-orders.view')) {
        items.push({
            title: 'Purchase Orders',
            href: '/procurement/purchase-orders',
            icon: ShoppingCart,
        });
    }

    if (can('goods-receipts.view')) {
        items.push({
            title: 'Goods Receipts',
            href: '/procurement/goods-receipts',
            icon: PackageCheck,
        });
    }

    if (can('supplier-invoices.view')) {
        items.push({
            title: 'Supplier Invoices',
            href: '/procurement/supplier-invoices',
            icon: Receipt,
        });
    }

    if (can('supplier-payments.view')) {
        items.push({
            title: 'Supplier Payments',
            href: '/procurement/supplier-payments',
            icon: CreditCard,
        });
    }

    return items;
});

const salesNavItems = computed<NavItem[]>(() => {
    const items: NavItem[] = [];

    if (can('sales-orders.view')) {
        items.push({
            title: 'Sales Orders',
            href: '/sales/sales-orders',
            icon: ShoppingBag,
        });
    }

    if (can('delivery-orders.view')) {
        items.push({
            title: 'Delivery Orders',
            href: '/sales/delivery-orders',
            icon: PackageOpen,
        });
    }

    if (can('sales-invoices.view')) {
        items.push({
            title: 'Sales Invoices',
            href: '/sales/sales-invoices',
            icon: ReceiptText,
        });
    }

    if (can('customer-payments.view')) {
        items.push({
            title: 'Customer Payments',
            href: '/sales/customer-payments',
            icon: Wallet,
        });
    }

    return items;
});

const masterNavItems = computed<NavItem[]>(() => {
    const items: NavItem[] = [];

    if (can('warehouses.view')) {
        items.push({
            title: 'Warehouses',
            href: '/master/warehouses',
            icon: Warehouse,
        });
    }

    if (can('categories.view')) {
        items.push({
            title: 'Categories',
            href: '/master/categories',
            icon: Tags,
        });
    }

    if (can('uoms.view')) {
        items.push({
            title: 'Units of Measure',
            href: '/master/uoms',
            icon: Scale,
        });
    }

    if (can('products.view')) {
        items.push({
            title: 'Products',
            href: '/master/products',
            icon: Package,
        });
    }

    if (can('suppliers.view')) {
        items.push({
            title: 'Suppliers',
            href: '/master/suppliers',
            icon: Truck,
        });
    }

    if (can('customers.view')) {
        items.push({
            title: 'Customers',
            href: '/master/customers',
            icon: Briefcase,
        });
    }

    return items;
});

const adminNavItems = computed<NavItem[]>(() => {
    const items: NavItem[] = [];

    if (can('users.view')) {
        items.push({
            title: 'Staff',
            href: '/admin/users',
            icon: Users,
        });
    }

    if (can('roles.view')) {
        items.push({
            title: 'Roles',
            href: '/admin/roles',
            icon: ShieldCheck,
        });
    }

    if (can('company-profile.view')) {
        items.push({
            title: 'Company Profile',
            href: '/admin/company-profile',
            icon: Building2,
        });
    }

    if (can('audit-logs.view') && page.props.auth.user?.has_all_warehouse_access) {
        items.push({
            title: 'Audit Logs',
            href: '/admin/audit-logs',
            icon: ScrollText,
        });
    }

    return items;
});
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="route('dashboard')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain title="Platform" :items="mainNavItems" />
            <NavMain v-if="inventoryNavItems.length > 0" title="Inventory" :items="inventoryNavItems" />
            <NavMain v-if="procurementNavItems.length > 0" title="Procurement" :items="procurementNavItems" />
            <NavMain v-if="salesNavItems.length > 0" title="Sales" :items="salesNavItems" />
            <NavMain v-if="masterNavItems.length > 0" title="Master Data" :items="masterNavItems" />
            <NavMain v-if="adminNavItems.length > 0" title="Administration" :items="adminNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
