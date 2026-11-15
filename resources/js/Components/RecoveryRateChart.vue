<script setup>
import { computed, ref } from 'vue';
import Chart from 'primevue/chart';
import SelectButton from 'primevue/selectbutton';
import ChartCard from './ChartCard.vue';
import { TOKENS } from '../theme';
import { baseOptions, categoryAxis, legend, rwf, tooltip, valueAxis } from '../charts';
import { plural, share } from '../composables/useFormat';

/**
 * How much of what each place was fined has actually come in.
 *
 * Both series together, never collected alone: a district that has
 * collected a lot can still be owed more than one that has collected
 * little, and a bar showing half of that invites the wrong read. The
 * stack sums to what the location is confirmed for, so part-to-whole
 * reads straight off the bar.
 */
const props = defineProps({
    primaryLabel: { type: String, required: true },
    secondaryLabel: { type: String, required: true },
    primary: { type: Array, required: true },
    secondary: { type: Array, required: true },
    primaryUrls: { type: Array, default: () => [] },
    secondaryUrls: { type: Array, default: () => [] },
});

const view = ref('primary');

const options = computed(() => [
    { value: 'primary', label: props.primaryLabel },
    { value: 'secondary', label: props.secondaryLabel },
]);

const rows = computed(() => (view.value === 'primary' ? props.primary : props.secondary));
const urls = computed(() => (view.value === 'primary' ? props.primaryUrls : props.secondaryUrls));

/* A sector list can run to thirty rows and a district list to three.
   One fixed height would crush the first or strand the second, so the
   box grows with the row count - but only when the view changes, not
   while anyone is reading it. */
const height = computed(() => Math.max(186, Math.min(300, rows.value.length * 34 + 56)));

/* Three districts and thirty sectors need different bars. A fixed
   thickness leaves the short list looking like pin-stripes and
   crushes the long one; this keeps both substantial. */
const thickness = computed(() => (rows.value.length <= 6 ? 30 : 16));

const data = computed(() => ({
    labels: rows.value.map((r) => r.label),
    datasets: [
        {
            label: 'Collected',
            data: rows.value.map((r) => r.collected),
            backgroundColor: TOKENS.collected,
            stack: 'total',
            maxBarThickness: thickness.value,
            borderRadius: { topRight: 0, bottomRight: 0 },
        },
        {
            label: 'Unpaid',
            data: rows.value.map((r) => r.unpaid),
            backgroundColor: TOKENS.unpaid,
            stack: 'total',
            maxBarThickness: thickness.value,
            borderRadius: 3,
        },
    ],
}));

const chartOptions = computed(() =>
    baseOptions({
        indexAxis: 'y',
        /* The whole row answers the pointer, so both halves of one
           location's stack are read together - which is the only way
           the recovered share makes sense. */
        interaction: { mode: 'index', axis: 'y', intersect: false },
        onHover: (e, hit) => {
            e.native.target.style.cursor = hit.length && urls.value[hit[0].index] ? 'pointer' : 'default';
        },
        onClick: (e, hit) => {
            const url = hit.length ? urls.value[hit[0].index] : null;
            if (url) window.location = url;
        },
        plugins: {
            legend: legend(true),
            tooltip: tooltip({
                label: (ctx) => ` ${ctx.dataset.label}: ${rwf(ctx.parsed.x)}`,
                footer: (items) => {
                    const row = rows.value[items[0].dataIndex];
                    const total = row.collected + row.unpaid;

                    return [
                        `${row.count} ${plural(row.count, 'fine')} · ${share(row.collected, total)} recovered`,
                        urls.value[items[0].dataIndex] ? 'Click to open in the Fine Register' : '',
                    ]
                        .filter(Boolean)
                        .join('\n');
                },
            }),
        },
        scales: {
            x: valueAxis({ stacked: true }),
            y: categoryAxis({ stacked: true }),
        },
    }),
);
</script>

<template>
    <ChartCard
        title="Recovery rate"
        unit="collected vs unpaid"
        :height="height"
        :full-height="Math.max(420, height)"
    >
        <template #controls>
            <SelectButton
                v-model="view"
                :options="options"
                option-label="label"
                option-value="value"
                :allow-empty="false"
                size="small"
                aria-label="Break down by"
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
