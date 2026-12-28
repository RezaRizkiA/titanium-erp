<script setup lang="ts">
import { formatCurrency } from '@/lib/formatters';
import { computed, ref } from 'vue';

interface MonthlyTrendPoint {
    month_key: string;
    label: string;
    sales_dpp: string | null;
    purchases_dpp: string | null;
    gross_profit: string | null;
}

const props = withDefaults(
    defineProps<{
        data: MonthlyTrendPoint[];
        currencyCode?: string;
    }>(),
    {
        currencyCode: 'IDR',
    },
);

const SVG_WIDTH = 720;
const SVG_HEIGHT = 280;
const PAD_TOP = 20;
const PAD_RIGHT = 20;
const PAD_BOTTOM = 44;
const PAD_LEFT = 76;
const PLOT_WIDTH = SVG_WIDTH - PAD_LEFT - PAD_RIGHT;
const PLOT_HEIGHT = SVG_HEIGHT - PAD_TOP - PAD_BOTTOM;

const activeIndex = ref<number | null>(null);

const parseMoney = (value: string | null): number | null => {
    if (value === null) {
        return null;
    }

    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : 0;
};

const hasSales = computed(() => props.data.some((item) => item.sales_dpp !== null));
const hasPurchases = computed(() => props.data.some((item) => item.purchases_dpp !== null));
const hasGrossProfit = computed(() => props.data.some((item) => item.gross_profit !== null));

const parsedPoints = computed(() =>
    props.data.map((item) => ({
        ...item,
        sales: parseMoney(item.sales_dpp),
        purchases: parseMoney(item.purchases_dpp),
        profit: parseMoney(item.gross_profit),
    })),
);

const allActiveValues = computed<number[]>(() => {
    const values: number[] = [];

    for (const point of parsedPoints.value) {
        if (point.sales !== null) {
            values.push(point.sales);
        }
        if (point.purchases !== null) {
            values.push(point.purchases);
        }
        if (point.profit !== null) {
            values.push(point.profit);
        }
    }

    return values;
});

const isEmpty = computed(() => allActiveValues.value.length === 0 || allActiveValues.value.every((value) => value === 0));

const niceStep = (span: number): number => {
    const safeSpan = Number.isFinite(span) && span > 0 ? span : 1;
    const rough = safeSpan / 4;
    const magnitude = Math.pow(10, Math.floor(Math.log10(Math.max(rough, 1e-9))));
    const residual = rough / magnitude;

    let multiplier = 10;
    if (residual <= 1) {
        multiplier = 1;
    } else if (residual <= 2) {
        multiplier = 2;
    } else if (residual <= 5) {
        multiplier = 5;
    }

    return multiplier * magnitude;
};

const scale = computed(() => {
    if (isEmpty.value) {
        return { min: 0, max: 1, step: 0.25, ticks: [0, 0.25, 0.5, 0.75, 1] };
    }

    const rawMin = Math.min(0, ...allActiveValues.value);
    const rawMax = Math.max(0, ...allActiveValues.value);
    const span = rawMax - rawMin;
    const step = niceStep(span > 0 ? span : 1);

    const min = rawMin < 0 ? Math.floor(rawMin / step) * step : 0;
    let max = rawMax > 0 ? Math.ceil(rawMax / step) * step : 0;

    if (max <= min) {
        max = min + 1;
    }

    const ticks: number[] = [];
    const maxIterations = 12;
    let count = 0;

    for (let current = min; current <= max + step * 0.001 && count < maxIterations; current += step) {
        const rounded = Math.abs(current) < step * 1e-6 ? 0 : current;
        ticks.push(rounded);
        count++;
    }

    if (!ticks.some((tick) => tick === 0)) {
        ticks.push(0);
        ticks.sort((a, b) => a - b);
    }

    return { min, max, step, ticks };
});

const yScale = (value: number): number => {
    const range = scale.value.max - scale.value.min;
    const safeRange = Number.isFinite(range) && range > 0 ? range : 1;
    const safeValue = Number.isFinite(value) ? value : 0;

    return PAD_TOP + PLOT_HEIGHT - ((safeValue - scale.value.min) / safeRange) * PLOT_HEIGHT;
};

const zeroY = computed(() => yScale(0));

const columnWidth = computed(() => {
    const count = Math.max(parsedPoints.value.length, 1);

    return PLOT_WIDTH / count;
});

const columnCenterX = (index: number): number => PAD_LEFT + columnWidth.value * index + columnWidth.value / 2;

const barRect = (value: number, x: number, width: number) => {
    const y0 = zeroY.value;
    const yVal = yScale(value);

    return {
        x,
        y: Math.min(y0, yVal),
        width,
        height: value === 0 ? 0 : Math.max(Math.abs(yVal - y0), 1),
    };
};

const bars = computed(() => {
    const showBothBars = hasSales.value && hasPurchases.value;
    const barWidth = showBothBars ? Math.min(24, columnWidth.value * 0.28) : Math.min(34, columnWidth.value * 0.36);
    const gap = showBothBars ? 4 : 0;

    return parsedPoints.value.map((point, index) => {
        const centerX = columnCenterX(index);

        const salesBar =
            point.sales !== null
                ? barRect(point.sales, showBothBars ? centerX - barWidth - gap / 2 : centerX - barWidth / 2, barWidth)
                : null;

        const purchasesBar =
            point.purchases !== null
                ? barRect(point.purchases, showBothBars ? centerX + gap / 2 : centerX - barWidth / 2, barWidth)
                : null;

        return {
            index,
            monthKey: point.month_key,
            label: point.label,
            centerX,
            salesBar,
            purchasesBar,
            salesValue: point.sales,
            purchasesValue: point.purchases,
            profitValue: point.profit,
        };
    });
});

const grossProfitNodes = computed(() => {
    if (!hasGrossProfit.value) {
        return [];
    }

    return parsedPoints.value
        .map((point, index) => {
            if (point.profit === null) {
                return null;
            }

            return {
                index,
                monthKey: point.month_key,
                x: columnCenterX(index),
                y: yScale(point.profit),
                value: point.profit,
                isNegative: point.profit < 0,
            };
        })
        .filter((node): node is NonNullable<typeof node> => node !== null);
});

const grossProfitPolyline = computed(() => grossProfitNodes.value.map((node) => `${node.x.toFixed(2)},${node.y.toFixed(2)}`).join(' '));

const formatCompactAxis = (value: number): string => {
    if (!Number.isFinite(value) || value === 0) {
        return '0';
    }

    const abs = Math.abs(value);
    const sign = value < 0 ? '-' : '';

    if (abs >= 1_000_000_000) {
        return `${sign}${(abs / 1_000_000_000).toFixed(1).replace(/\.0$/, '')}B`;
    }

    if (abs >= 1_000_000) {
        return `${sign}${(abs / 1_000_000).toFixed(1).replace(/\.0$/, '')}M`;
    }

    if (abs >= 1_000) {
        return `${sign}${(abs / 1_000).toFixed(0)}K`;
    }

    return `${sign}${abs.toFixed(abs < 1 && abs > 0 ? 2 : 0)}`;
};

const activePoint = computed(() => (activeIndex.value !== null ? parsedPoints.value[activeIndex.value] ?? null : null));

const tooltipPositionClass = computed(() => {
    if (activeIndex.value === null) {
        return '';
    }

    const total = parsedPoints.value.length;
    if (activeIndex.value <= 1) {
        return 'left-4';
    }
    if (activeIndex.value >= total - 2) {
        return 'right-4';
    }

    return 'left-1/2 -translate-x-1/2';
});

const clearActive = (): void => {
    activeIndex.value = null;
};
</script>

<template>
    <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-4 text-xs text-muted-foreground">
            <div v-if="hasSales" class="flex items-center gap-1.5">
                <span class="inline-block h-2.5 w-2.5 rounded-sm bg-blue-600 dark:bg-blue-500" />
                <span>Net Sales (DPP)</span>
            </div>
            <div v-if="hasPurchases" class="flex items-center gap-1.5">
                <span class="inline-block h-2.5 w-2.5 rounded-sm bg-amber-500 dark:bg-amber-400" />
                <span>Purchases (DPP)</span>
            </div>
            <div v-if="hasGrossProfit" class="flex items-center gap-1.5">
                <span class="inline-block h-0.5 w-4 rounded bg-emerald-600 dark:bg-emerald-400" />
                <span>Gross Profit</span>
                <span class="inline-block h-2 w-2 rounded-full bg-rose-500" title="Negative gross profit" />
                <span class="text-[11px]">(&lt; 0 highlighted)</span>
            </div>
        </div>

        <div class="relative w-full" @mouseleave="clearActive">
            <svg
                :viewBox="`0 0 ${SVG_WIDTH} ${SVG_HEIGHT}`"
                class="h-auto w-full overflow-visible"
                role="img"
                aria-label="6-month sales, purchases, and gross profit trend chart"
            >
                <!-- Horizontal grid lines & Y-axis labels -->
                <g v-for="tick in scale.ticks" :key="`tick-${tick}`">
                    <line
                        :x1="PAD_LEFT"
                        :x2="SVG_WIDTH - PAD_RIGHT"
                        :y1="yScale(tick)"
                        :y2="yScale(tick)"
                        :class="
                            tick === 0
                                ? 'stroke-slate-400 dark:stroke-slate-500'
                                : 'stroke-slate-200 dark:stroke-slate-800'
                        "
                        :stroke-width="tick === 0 ? 1.5 : 1"
                        :stroke-dasharray="tick === 0 ? undefined : '4 4'"
                    />
                    <text
                        :x="PAD_LEFT - 10"
                        :y="yScale(tick) + 4"
                        text-anchor="end"
                        class="fill-slate-500 text-[11px] tabular-nums dark:fill-slate-400"
                    >
                        {{ formatCompactAxis(tick) }}
                    </text>
                </g>

                <!-- Explicit 0 baseline emphasis label when negative values exist -->
                <text
                    v-if="scale.min < 0"
                    :x="SVG_WIDTH - PAD_RIGHT + 4"
                    :y="zeroY + 4"
                    text-anchor="start"
                    class="fill-slate-500 text-[10px] font-medium dark:fill-slate-400"
                >
                    0
                </text>

                <!-- Hover column bands -->
                <rect
                    v-for="item in bars"
                    :key="`band-${item.monthKey}`"
                    :x="PAD_LEFT + columnWidth * item.index"
                    :y="PAD_TOP"
                    :width="columnWidth"
                    :height="PLOT_HEIGHT"
                    class="transition-opacity duration-150"
                    :class="
                        activeIndex === item.index
                            ? 'fill-slate-100 opacity-80 dark:fill-slate-800/60'
                            : 'fill-transparent opacity-0'
                    "
                />

                <!-- Sales & Purchases Bars -->
                <g v-if="!isEmpty">
                    <g v-for="item in bars" :key="`bars-${item.monthKey}`">
                        <rect
                            v-if="item.salesBar"
                            :x="item.salesBar.x"
                            :y="item.salesBar.y"
                            :width="item.salesBar.width"
                            :height="item.salesBar.height"
                            rx="3"
                            class="fill-blue-600 transition-opacity dark:fill-blue-500"
                            :class="activeIndex !== null && activeIndex !== item.index ? 'opacity-55' : 'opacity-95'"
                        />
                        <rect
                            v-if="item.purchasesBar"
                            :x="item.purchasesBar.x"
                            :y="item.purchasesBar.y"
                            :width="item.purchasesBar.width"
                            :height="item.purchasesBar.height"
                            rx="3"
                            class="fill-amber-500 transition-opacity dark:fill-amber-400"
                            :class="activeIndex !== null && activeIndex !== item.index ? 'opacity-55' : 'opacity-95'"
                        />
                    </g>

                    <!-- Gross Profit Line & Markers -->
                    <polyline
                        v-if="grossProfitNodes.length >= 2"
                        :points="grossProfitPolyline"
                        fill="none"
                        stroke-width="2.5"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        class="stroke-emerald-600 dark:stroke-emerald-400"
                    />
                    <g v-for="node in grossProfitNodes" :key="`gp-${node.monthKey}`">
                        <circle
                            :cx="node.x"
                            :cy="node.y"
                            :r="activeIndex === node.index ? 5.5 : 4"
                            stroke-width="2"
                            class="stroke-background transition-all"
                            :class="
                                node.isNegative
                                    ? 'fill-rose-500 dark:fill-rose-400'
                                    : 'fill-emerald-600 dark:fill-emerald-400'
                            "
                        />
                    </g>
                </g>

                <!-- X-axis month labels -->
                <text
                    v-for="item in bars"
                    :key="`xlabel-${item.monthKey}`"
                    :x="item.centerX"
                    :y="SVG_HEIGHT - 16"
                    text-anchor="middle"
                    class="text-[11px] transition-colors"
                    :class="
                        activeIndex === item.index
                            ? 'fill-foreground font-semibold'
                            : 'fill-slate-500 dark:fill-slate-400'
                    "
                >
                    {{ item.label }}
                </text>

                <!-- Interactive hover/focus targets -->
                <rect
                    v-for="item in bars"
                    :key="`hit-${item.monthKey}`"
                    :x="PAD_LEFT + columnWidth * item.index"
                    :y="PAD_TOP"
                    :width="columnWidth"
                    :height="PLOT_HEIGHT + PAD_BOTTOM - 10"
                    fill="transparent"
                    tabindex="0"
                    role="button"
                    :aria-label="`${item.label} trend details`"
                    class="cursor-pointer focus:outline-none focus-visible:stroke-primary focus-visible:stroke-1"
                    @mouseenter="activeIndex = item.index"
                    @focus="activeIndex = item.index"
                    @blur="clearActive"
                />
            </svg>

            <!-- Zero-activity empty overlay -->
            <div
                v-if="isEmpty"
                class="pointer-events-none absolute inset-0 flex items-center justify-center pb-8"
            >
                <div class="rounded-lg border border-dashed border-border bg-background/95 px-4 py-2 text-sm text-muted-foreground shadow-sm">
                    No posted invoice activity in the last 6 months
                </div>
            </div>

            <!-- Interactive tooltip -->
            <div
                v-if="activePoint"
                class="pointer-events-none absolute top-2 z-10 min-w-[210px] rounded-lg border border-border bg-popover p-3 text-xs text-popover-foreground shadow-md"
                :class="tooltipPositionClass"
            >
                <div class="mb-2 font-semibold text-foreground">{{ activePoint.label }}</div>
                <div class="space-y-1.5">
                    <div v-if="activePoint.sales_dpp !== null" class="flex items-center justify-between gap-4">
                        <span class="flex items-center gap-1.5 text-muted-foreground">
                            <span class="h-2 w-2 rounded-sm bg-blue-600 dark:bg-blue-500" />
                            Sales (DPP)
                        </span>
                        <span class="font-medium tabular-nums">{{ formatCurrency(activePoint.sales_dpp, currencyCode) }}</span>
                    </div>
                    <div v-if="activePoint.purchases_dpp !== null" class="flex items-center justify-between gap-4">
                        <span class="flex items-center gap-1.5 text-muted-foreground">
                            <span class="h-2 w-2 rounded-sm bg-amber-500 dark:bg-amber-400" />
                            Purchases (DPP)
                        </span>
                        <span class="font-medium tabular-nums">{{ formatCurrency(activePoint.purchases_dpp, currencyCode) }}</span>
                    </div>
                    <div v-if="activePoint.gross_profit !== null" class="flex items-center justify-between gap-4 border-t border-border/60 pt-1.5">
                        <span class="flex items-center gap-1.5 text-muted-foreground">
                            <span
                                class="h-2 w-2 rounded-full"
                                :class="Number(activePoint.gross_profit) < 0 ? 'bg-rose-500' : 'bg-emerald-600 dark:bg-emerald-400'"
                            />
                            Gross Profit
                        </span>
                        <span
                            class="font-semibold tabular-nums"
                            :class="Number(activePoint.gross_profit) < 0 ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-700 dark:text-emerald-400'"
                        >
                            {{ formatCurrency(activePoint.gross_profit, currencyCode) }}
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
