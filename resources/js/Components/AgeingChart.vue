<script setup>
import { computed } from 'vue';
import Chart from 'primevue/chart';
import ChartCard from './ChartCard.vue';
import { TOKENS } from '../theme';
import { barValueLabels, baseOptions, categoryAxis, legend, rwf, tooltip, valueAxis } from '../charts';
import { plural, share } from '../composables/useFormat';

/**
 * How old the arrears are.
 *
 * The question a collections desk is actually run on, and the one the
 * status column cannot answer: a fine three days past its date and
 * one three years past it are both just "overdue". Money bucketed by
 * how long it has been owed is what decides whether the next step is
 * a phone call or a bailiff - and the shape of this chart, more than
 * any total, says whether the desk is keeping up.
 *
 * Outstanding only. A fine paid in full is not an arrear, and
 * counting it would make a desk that collected everything look buried
 * in old debt.
 */
const props = defineProps({
    bands: { type: Array, required: true },
});

/* Only for the tooltip's share-of-arrears line. The band totals
   themselves are on the bars; the overdue sum is in the command band
   above, and repeating it under the chart said the same thing twice. */
const total = computed(() => props.bands.reduce((n, b) => n + b.amount, 0));

const data = computed(() => ({
    labels: props.bands.map((b) => b.label),
    datasets: [
        {
            label: 'Outstanding',
            data: props.bands.map((b) => b.amount),
            backgroundColor: props.bands.map((b) => (b.amount ? TOKENS.age[b.tone] : TOKENS.empty)),
            maxBarThickness: 26,
            borderRadius: 4,
        },
    ],
}));

const chartOptions = computed(() =>
    baseOptions({
        indexAxis: 'y',
        layout: { padding: { right: 50, top: 2 } },
        interaction: { mode: 'index', axis: 'y', intersect: false },
        plugins: {
            legend: legend(false),
            tooltip: tooltip({
                label: (ctx) => ` ${rwf(ctx.parsed.x)} outstanding`,
                afterLabel: (ctx) => {
                    const b = props.bands[ctx.dataIndex];

                    return b.count
                        ? `${b.count} ${plural(b.count, 'fine')} · ${share(b.amount, total.value)} of all arrears`
                        : 'No fines in this band';
                },
            }),
        },
        scales: { x: valueAxis(), y: categoryAxis() },
    }),
);
</script>

<template>
    <ChartCard
        title="Arrears by age"
        unit="outstanding only"
        :height="186"
        :full-height="440"
    >
        <template #default>
            <Chart
                type="bar"
                :data="data"
                :options="chartOptions"
                :plugins="[barValueLabels]"
                class="h-full w-full"
            />
        </template>

    </ChartCard>
</template>
