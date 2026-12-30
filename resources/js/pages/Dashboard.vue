<script setup lang="ts">
import SalesPurchaseTrendChart from '@/components/dashboard/SalesPurchaseTrendChart.vue';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatCurrency } from '@/lib/formatters';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowRight,
    Boxes,
    Clock,
    Compass,
    Percent,
    ReceiptText,
    ShoppingBag,
    TrendingUp,
    Users,
    Wallet,
    Warehouse,
} from 'lucide-vue-next';
import { computed } from 'vue';

interface PeriodRange {
    start: string;
    end: string;
    label: string;
}

interface SalesMargin {
    total_cogs: string;
    gross_profit: string;
    gross_margin_percent: string | null;
}

interface SalesKpis {
    net_sales_dpp: string;
    invoice_count: number;
    outstanding_ar: string;
    overdue_ar: string;
    overdue_count: number;
    margin: SalesMargin | null;
}

interface ProcurementKpis {
    outstanding_ap: string;
    overdue_ap: string;
    overdue_count: number;
}

interface InventoryKpis {
    total_valuation: string;
    low_stock_count: number;
    out_of_stock_count: number;
}

interface MonthlyTrendPoint {
    month_key: string;
    label: string;
    sales_dpp: string | null;
    purchases_dpp: string | null;
    gross_profit: string | null;
}

interface TopCustomer {
    customer_id: number;
    customer_name: string;
    invoice_count: number;
    net_sales_dpp: string;
}

interface StockAttentionItem {
    warehouse_id: number;
    warehouse_code: string;
    warehouse_name: string;
    product_id: number;
    sku: string;
    product_name: string;
    uom_code: string;
    qty_on_hand: number;
    min_stock: number;
    stock_status: string;
}

interface PendingAction {
    key: string;
    label: string;
    count: number;
    href: string;
}

interface WelcomeShortcut {
    label: string;
    href: string;
}

const props = defineProps<{
    period: string;
    period_range: PeriodRange;
    is_warehouse_scoped: boolean;
    sales_kpis: SalesKpis | null;
    procurement_kpis: ProcurementKpis | null;
    inventory_kpis: InventoryKpis | null;
    monthly_trend: MonthlyTrendPoint[] | null;
    top_customers: TopCustomer[] | null;
    stock_attention: StockAttentionItem[] | null;
    pending_actions: PendingAction[];
    welcome_shortcuts: WelcomeShortcut[];
}>();

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Dashboard',
        href: '/dashboard',
    },
];

const periodOptions = [
    { value: 'this_month', label: 'This Month' },
    { value: 'last_30_days', label: 'Last 30 Days' },
    { value: 'this_quarter', label: 'This Quarter' },
    { value: 'ytd', label: 'YTD' },
];

const page = usePage<SharedData>();
const currencyCode = computed(() => page.props.company?.currency_code || 'IDR');
const userName = computed(() => page.props.auth?.user?.name || 'there');

const hasPeriodBlocks = computed(() => props.sales_kpis !== null || props.top_customers !== null);

const hasAnyKpiBlock = computed(
    () =>
        props.sales_kpis !== null ||
        props.procurement_kpis !== null ||
        props.inventory_kpis !== null ||
        props.monthly_trend !== null ||
        props.top_customers !== null ||
        props.stock_attention !== null,
);

const selectPeriod = (nextPeriod: string): void => {
    if (nextPeriod === props.period) {
        return;
    }

    router.get(
        '/dashboard',
        { period: nextPeriod },
        {
            preserveState: true,
            preserveScroll: true,
        },
    );
};

const totalAttentionCount = computed(() =>
    props.inventory_kpis ? props.inventory_kpis.low_stock_count + props.inventory_kpis.out_of_stock_count : 0,
);
</script>

<template>
    <Head title="Dashboard" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
            <!-- Header & Period Filter -->
            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight text-foreground">Executive Dashboard</h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        <template v-if="hasPeriodBlocks">
                            Period metrics: {{ period_range.label }} ({{ period_range.start }} to {{ period_range.end }})
                        </template>
                        <template v-else> Operational overview tailored to your assigned permissions </template>
                    </p>
                    <div
                        v-if="is_warehouse_scoped"
                        class="mt-2 inline-flex w-fit items-center gap-1.5 rounded-md border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-300"
                    >
                        <Warehouse class="h-3.5 w-3.5 shrink-0" />
                        <span>Showing figures scoped to your assigned warehouses</span>
                    </div>
                </div>

                <div
                    v-if="hasPeriodBlocks"
                    class="inline-flex w-fit items-center rounded-lg border border-border bg-muted/40 p-1"
                    role="group"
                    aria-label="Dashboard reporting period"
                >
                    <button
                        v-for="option in periodOptions"
                        :key="option.value"
                        type="button"
                        class="rounded-md px-3 py-1.5 text-xs font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        :class="period === option.value ? 'bg-background text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'"
                        @click="selectPeriod(option.value)"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>

            <!-- Welcome Fallback Card (Custom Roles without KPI blocks) -->
            <Card v-if="!hasAnyKpiBlock">
                <CardHeader>
                    <div class="flex items-center gap-2">
                        <Compass class="h-5 w-5 text-primary" />
                        <CardTitle>Welcome back, {{ userName }}</CardTitle>
                    </div>
                    <CardDescription>
                        Your role does not include executive financial or stock overview widgets. Use the shortcuts below to open your available
                        workspaces.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <div v-if="welcome_shortcuts.length > 0" class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <Link
                            v-for="shortcut in welcome_shortcuts"
                            :key="shortcut.href"
                            :href="shortcut.href"
                            class="group flex items-center justify-between rounded-lg border border-border bg-card px-4 py-3 text-sm font-medium text-foreground transition-colors hover:border-primary/40 hover:bg-muted/40"
                        >
                            <span>{{ shortcut.label }}</span>
                            <ArrowRight
                                class="h-4 w-4 text-muted-foreground transition-transform group-hover:translate-x-0.5 group-hover:text-foreground"
                            />
                        </Link>
                    </div>
                    <p v-else class="text-sm text-muted-foreground">
                        No modules are currently assigned to your account. Contact an administrator if you need access.
                    </p>
                </CardContent>
            </Card>

            <!-- KPI Cards Grid -->
            <div v-if="sales_kpis || procurement_kpis || inventory_kpis" class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <!-- Net Sales (Period) -->
                <Card v-if="sales_kpis">
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <CardTitle class="text-sm font-medium text-muted-foreground">Net Sales (DPP)</CardTitle>
                        <TrendingUp class="h-4 w-4 text-blue-600 dark:text-blue-400" />
                    </CardHeader>
                    <CardContent>
                        <div class="text-2xl font-bold tabular-nums">{{ formatCurrency(sales_kpis.net_sales_dpp, currencyCode) }}</div>
                        <p class="mt-1 text-xs text-muted-foreground">
                            {{ sales_kpis.invoice_count }} posted {{ sales_kpis.invoice_count === 1 ? 'invoice' : 'invoices' }} ·
                            {{ period_range.label }}
                        </p>
                    </CardContent>
                </Card>

                <!-- Gross Profit (Period, margin-gated) -->
                <Card v-if="sales_kpis && sales_kpis.margin">
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <CardTitle class="text-sm font-medium text-muted-foreground">Gross Profit</CardTitle>
                        <Wallet
                            class="h-4 w-4"
                            :class="
                                Number(sales_kpis.margin.gross_profit) < 0
                                    ? 'text-rose-600 dark:text-rose-400'
                                    : 'text-emerald-600 dark:text-emerald-400'
                            "
                        />
                    </CardHeader>
                    <CardContent>
                        <div
                            class="text-2xl font-bold tabular-nums"
                            :class="Number(sales_kpis.margin.gross_profit) < 0 ? 'text-rose-600 dark:text-rose-400' : ''"
                        >
                            {{ formatCurrency(sales_kpis.margin.gross_profit, currencyCode) }}
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">
                            COGS {{ formatCurrency(sales_kpis.margin.total_cogs, currencyCode) }} · {{ period_range.label }}
                        </p>
                    </CardContent>
                </Card>

                <!-- Gross Margin % (Period, margin-gated) -->
                <Card v-if="sales_kpis && sales_kpis.margin">
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <CardTitle class="text-sm font-medium text-muted-foreground">Gross Margin</CardTitle>
                        <Percent class="h-4 w-4 text-emerald-600 dark:text-emerald-400" />
                    </CardHeader>
                    <CardContent>
                        <div
                            class="text-2xl font-bold tabular-nums"
                            :class="
                                sales_kpis.margin.gross_margin_percent !== null && Number(sales_kpis.margin.gross_margin_percent) < 0
                                    ? 'text-rose-600 dark:text-rose-400'
                                    : ''
                            "
                        >
                            {{ sales_kpis.margin.gross_margin_percent !== null ? `${sales_kpis.margin.gross_margin_percent}%` : '—' }}
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">Gross profit divided by Net Sales (DPP)</p>
                    </CardContent>
                </Card>

                <!-- Outstanding AR (Live Snapshot) -->
                <Card v-if="sales_kpis">
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <div class="flex items-center gap-2">
                            <CardTitle class="text-sm font-medium text-muted-foreground">Outstanding AR</CardTitle>
                            <span class="rounded bg-muted px-1.5 py-0.5 text-[10px] font-medium text-muted-foreground">As of today</span>
                        </div>
                        <ReceiptText class="h-4 w-4 text-amber-600 dark:text-amber-400" />
                    </CardHeader>
                    <CardContent>
                        <div class="text-2xl font-bold tabular-nums">{{ formatCurrency(sales_kpis.outstanding_ar, currencyCode) }}</div>
                        <p class="mt-1 text-xs" :class="sales_kpis.overdue_count > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-muted-foreground'">
                            Overdue: {{ formatCurrency(sales_kpis.overdue_ar, currencyCode) }} ({{ sales_kpis.overdue_count }})
                        </p>
                    </CardContent>
                </Card>

                <!-- Outstanding AP (Live Snapshot) -->
                <Card v-if="procurement_kpis">
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <div class="flex items-center gap-2">
                            <CardTitle class="text-sm font-medium text-muted-foreground">Outstanding AP</CardTitle>
                            <span class="rounded bg-muted px-1.5 py-0.5 text-[10px] font-medium text-muted-foreground">As of today</span>
                        </div>
                        <ShoppingBag class="h-4 w-4 text-amber-600 dark:text-amber-400" />
                    </CardHeader>
                    <CardContent>
                        <div class="text-2xl font-bold tabular-nums">{{ formatCurrency(procurement_kpis.outstanding_ap, currencyCode) }}</div>
                        <p
                            class="mt-1 text-xs"
                            :class="procurement_kpis.overdue_count > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-muted-foreground'"
                        >
                            Overdue: {{ formatCurrency(procurement_kpis.overdue_ap, currencyCode) }} ({{ procurement_kpis.overdue_count }})
                        </p>
                    </CardContent>
                </Card>

                <!-- Inventory Valuation (Live Snapshot) -->
                <Card v-if="inventory_kpis">
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <div class="flex items-center gap-2">
                            <CardTitle class="text-sm font-medium text-muted-foreground">Inventory Valuation</CardTitle>
                            <span class="rounded bg-muted px-1.5 py-0.5 text-[10px] font-medium text-muted-foreground">As of today</span>
                        </div>
                        <Boxes class="h-4 w-4 text-indigo-600 dark:text-indigo-400" />
                    </CardHeader>
                    <CardContent>
                        <div class="text-2xl font-bold tabular-nums">{{ formatCurrency(inventory_kpis.total_valuation, currencyCode) }}</div>
                        <p class="mt-1 text-xs" :class="totalAttentionCount > 0 ? 'text-amber-700 dark:text-amber-400' : 'text-muted-foreground'">
                            {{ inventory_kpis.low_stock_count }} low stock · {{ inventory_kpis.out_of_stock_count }} out of stock
                        </p>
                    </CardContent>
                </Card>
            </div>

            <!-- Main Row: Trend Chart + Pending Actions -->
            <div
                v-if="monthly_trend !== null || pending_actions.length > 0"
                class="grid grid-cols-1 gap-4"
                :class="monthly_trend !== null && pending_actions.length > 0 ? 'xl:grid-cols-3' : ''"
            >
                <Card v-if="monthly_trend !== null" :class="pending_actions.length > 0 ? 'xl:col-span-2' : ''">
                    <CardHeader>
                        <CardTitle class="text-base">6-Month Sales &amp; Purchases Trend</CardTitle>
                        <CardDescription>Posted invoice totals (DPP) across the last 6 calendar months (fixed window)</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <SalesPurchaseTrendChart :data="monthly_trend" :currency-code="currencyCode" />
                    </CardContent>
                </Card>

                <Card v-if="pending_actions.length > 0">
                    <CardHeader class="flex flex-row items-start justify-between space-y-0">
                        <div>
                            <CardTitle class="text-base">Pending Actions</CardTitle>
                            <CardDescription>Actionable queues requiring follow-up</CardDescription>
                        </div>
                        <span class="inline-flex items-center gap-1 rounded bg-muted px-2 py-0.5 text-[10px] font-medium text-muted-foreground">
                            <Clock class="h-3 w-3" />
                            As of today
                        </span>
                    </CardHeader>
                    <CardContent class="space-y-2">
                        <Link
                            v-for="action in pending_actions"
                            :key="action.key"
                            :href="action.href"
                            class="group flex items-center justify-between rounded-lg border border-border px-3 py-2.5 text-sm transition-colors hover:border-primary/40 hover:bg-muted/40"
                        >
                            <span class="font-medium text-foreground">{{ action.label }}</span>
                            <div class="flex items-center gap-2">
                                <span
                                    class="inline-flex min-w-[2rem] items-center justify-center rounded-full px-2 py-0.5 text-xs font-semibold tabular-nums"
                                    :class="
                                        action.count > 0
                                            ? 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                            : 'bg-muted text-muted-foreground'
                                    "
                                >
                                    {{ action.count }}
                                </span>
                                <ArrowRight
                                    class="h-3.5 w-3.5 text-muted-foreground transition-transform group-hover:translate-x-0.5 group-hover:text-foreground"
                                />
                            </div>
                        </Link>
                    </CardContent>
                </Card>
            </div>

            <!-- Bottom Row: Top 5 Customers + Stock Attention -->
            <div
                v-if="top_customers !== null || stock_attention !== null"
                class="grid grid-cols-1 gap-4"
                :class="top_customers !== null && stock_attention !== null ? 'xl:grid-cols-2' : ''"
            >
                <Card v-if="top_customers !== null">
                    <CardHeader>
                        <div class="flex items-center gap-2">
                            <Users class="h-4 w-4 text-muted-foreground" />
                            <CardTitle class="text-base">Top 5 Customers</CardTitle>
                        </div>
                        <CardDescription>Ranked by posted Net Sales (DPP) in {{ period_range.label }}</CardDescription>
                    </CardHeader>
                    <CardContent class="p-0">
                        <div v-if="top_customers.length === 0" class="px-6 pb-6 text-sm text-muted-foreground">
                            No posted sales invoices in {{ period_range.label.toLowerCase() }}.
                        </div>
                        <div v-else class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-y border-border bg-muted/30 text-left text-xs font-medium text-muted-foreground">
                                        <th class="px-6 py-2.5">Customer</th>
                                        <th class="px-4 py-2.5 text-right">Invoices</th>
                                        <th class="px-6 py-2.5 text-right">Net Sales (DPP)</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-border">
                                    <tr v-for="customer in top_customers" :key="customer.customer_id" class="hover:bg-muted/20">
                                        <td class="px-6 py-3 font-medium text-foreground">{{ customer.customer_name }}</td>
                                        <td class="px-4 py-3 text-right tabular-nums text-muted-foreground">{{ customer.invoice_count }}</td>
                                        <td class="px-6 py-3 text-right font-medium tabular-nums">
                                            {{ formatCurrency(customer.net_sales_dpp, currencyCode) }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </CardContent>
                </Card>

                <Card v-if="stock_attention !== null">
                    <CardHeader class="flex flex-row items-start justify-between space-y-0">
                        <div>
                            <div class="flex items-center gap-2">
                                <AlertTriangle class="h-4 w-4 text-amber-600 dark:text-amber-400" />
                                <CardTitle class="text-base">Stock Attention</CardTitle>
                                <span class="rounded bg-muted px-1.5 py-0.5 text-[10px] font-medium text-muted-foreground">As of today</span>
                            </div>
                            <CardDescription class="mt-1">Out-of-stock and low-stock SKUs within your warehouse scope</CardDescription>
                        </div>
                        <Link
                            href="/inventory/stocks?stock_status=attention"
                            class="inline-flex shrink-0 items-center gap-1 text-xs font-medium text-primary hover:underline"
                        >
                            View all
                            <ArrowRight class="h-3.5 w-3.5" />
                        </Link>
                    </CardHeader>
                    <CardContent class="p-0">
                        <div v-if="stock_attention.length === 0" class="px-6 pb-6 text-sm text-muted-foreground">
                            All tracked SKUs are above minimum stock levels.
                        </div>
                        <div v-else class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-y border-border bg-muted/30 text-left text-xs font-medium text-muted-foreground">
                                        <th class="px-6 py-2.5">SKU / Product</th>
                                        <th class="px-4 py-2.5">Warehouse</th>
                                        <th class="px-4 py-2.5 text-right">On Hand / Min</th>
                                        <th class="px-6 py-2.5 text-right">Status</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-border">
                                    <tr v-for="item in stock_attention" :key="`${item.warehouse_id}-${item.product_id}`" class="hover:bg-muted/20">
                                        <td class="px-6 py-3">
                                            <div class="font-medium text-foreground">{{ item.product_name }}</div>
                                            <div class="text-xs text-muted-foreground">{{ item.sku }}</div>
                                        </td>
                                        <td class="px-4 py-3 text-muted-foreground">{{ item.warehouse_code }}</td>
                                        <td class="px-4 py-3 text-right tabular-nums">
                                            <span class="font-medium text-foreground">{{ item.qty_on_hand }}</span>
                                            <span class="text-muted-foreground"> / {{ item.min_stock }} {{ item.uom_code }}</span>
                                        </td>
                                        <td class="px-6 py-3 text-right">
                                            <span
                                                class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                                                :class="
                                                    item.stock_status === 'out_of_stock'
                                                        ? 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                                        : 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                                "
                                            >
                                                {{ item.stock_status === 'out_of_stock' ? 'Out of Stock' : 'Low Stock' }}
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </div>
    </AppLayout>
</template>
