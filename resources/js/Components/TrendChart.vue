<script setup>
import { computed, ref, watch } from 'vue';
import Chart from 'primevue/chart';
import Select from 'primevue/select';
import SelectButton from 'primevue/selectbutton';
import ChartCard from './ChartCard.vue';
import { TOKENS } from '../theme';
import { baseOptions, categoryAxis, legend, rwf, tooltip, valueAxis } from '../charts';
import { share } from '../composables/useFormat';

/**
 * The register across time, by the day each letter went out.
 *
 * A fine lands in the period its letter was issued - the day the
 * premises was actually told what it owes - not the day the platform
 * confirmed it, which is an internal event the owner never saw. See
 * Fine::registeredOn().
 *
 * Both series come from the same cohort, so each bar is everything
 * issued that period and the split is what has since been paid of it.
 * That is why the two can be stacked at all: they are one figure cut
 * in two, not two figures put side by side.
 */
const props = defineProps({
    monthly: { type: Array, required: true },
    yearly: { type: Array, required: true },
    monthlyByYear: { type: Object, required: true },
    yearOptions: { type: Array, required: true },
});

const unit = ref('month');
const year = ref(null);

const units = [
    { value: 'month', label: 'Monthly' },
    { value: 'year', label: 'Yearly' },
];

/* The year picker has a say over the monthly view alone - the yearly
   view already is every year, and narrowing it to one defeats it. */
watch(unit, (u) => {
    if (u === 'year') year.value = null;
});

const rows = computed(() => {
    if (unit.value === 'year') return props.yearly;

    return year.value ? props.monthlyByYear[year.value] ?? [] : props.monthly;
});

/* A year of months and a handful of years are both drawn here. Thin
   bars spread across a wide card read as a sparse scatter rather than
   a trend, so the thickness follows the count. */
const thickness = computed(() => (rows.value.length <= 6 ? 64 : 38));

const data = computed(() => ({
    labels: rows.value.map((r) => r.label),
    datasets: [
        {
            label: 'Collected',
            data: rows.value.map((r) => r.collected),
            backgroundColor: TOKENS.collected,
            stack: 'total',
            maxBarThickness: thickness.value,
        },
        {
            label: 'Unpaid',
            data: rows.value.map((r) => r.unpaid),
            backgroundColor: TOKENS.unpaid,
            stack: 'total',
            maxBarThickness: thickness.value,
            borderRadius: { topLeft: 3, topRight: 3 },
        },
    ],
}));

const chartOptions = computed(() =>
    baseOptions({
        /* One pointer, one period, both halves at once - reading a
           stacked bar one segment at a time is reading the same
           period twice. It also makes an empty period hoverable, so a
           gap gets a label instead of being a silence. */
        interaction: { mode: 'index', intersect: false },
        plugins: {
            legend: legend(true),
            tooltip: tooltip({
                label: (ctx) => ` ${ctx.dataset.label}: ${rwf(ctx.parsed.y)}`,
                footer: (items) => {
                    const total = items.reduce((n, i) => n + (i.parsed.y || 0), 0);

                    if (!total) return 'No letters issued in this period';

                    const paid = items.reduce(
                        (n, i) => n + (i.dataset.label === 'Collected' ? i.parsed.y || 0 : 0),
                        0,
                    );

                    return `Issued: ${rwf(total)}  ·  ${share(paid, total)} recovered`;
                },
            }),
        },
        scales: {
            y: valueAxis({ stacked: true }),
            x: categoryAxis({
                stacked: true,
                ticks: { autoSkip: true, maxRotation: 0 },
                scale: {
                    title: {
                        display: true,
                        text: 'Letter issue date',
                        color: TOKENS.muted,
                        font: { size: 10, weight: '700' },
                        padding: { top: 6 },
                    },
                },
            }),
        },
    }),
);
</script>

<template>
    <ChartCard
        title="Fine over time"
        unit="by letter issue date"
        :height="186"
        :full-height="470"
    >
        <template #controls>
            <Select
                v-model="year"
                :options="yearOptions"
                placeholder="All years"
                show-clear
                size="small"
                :disabled="unit === 'year'"
                class="w-[120px]"
                aria-label="Year"
            />
            <SelectButton
                v-model="unit"
                :options="units"
                option-label="label"
                option-value="value"
                :allow-empty="false"
                size="small"
                aria-label="Monthly or yearly"
            />
        </template>

        <template #default>
            <Chart
                type="bar"
                :data="data"
                :options="chartOptions"
                class="h-full w-full"
            />
        </template>
    </ChartCard>
</template>
