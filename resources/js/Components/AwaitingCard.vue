<script setup>
import { computed, ref } from 'vue';
import Chart from 'primevue/chart';
import SelectButton from 'primevue/selectbutton';
import ChartCard from './ChartCard.vue';
import { TOKENS } from '../theme';
import { barValueLabels, baseOptions, categoryAxis, legend, rwf, tooltip, valueAxis } from '../charts';
import { plural } from '../composables/useFormat';

/**
 * Money recorded but not yet made to count.
 *
 * An Assistant Recovery Officer's entries wait on somebody with
 * fine.payment.confirm before they settle anything, and until then
 * every figure above this card reads the fine as unpaid. This is the
 * size of that gap, and whose desk it came from.
 *
 * Drawn only for an account that may confirm, and over only what it
 * may confirm - city-wide for a Recovery Officer, one district for a
 * District Revenue Officer. See FinePayment::mayBeConfirmedBy().
 */
const props = defineProps({
    total: { type: Number, required: true },
    count: { type: Number, required: true },
    fines: { type: Number, required: true },
    oldest: { type: Number, required: true },
    byDistrict: { type: Array, default: () => [] },
    byOfficer: { type: Array, default: () => [] },
    byAge: { type: Array, default: () => [] },
    districtUrls: { type: Array, default: () => [] },
    reviewUrl: { type: String, required: true },
});

/* District leads where it is offered at all - a city-wide officer's
   first question is which districts are sitting on unconfirmed money.
   A district-bound account is not offered it: the breakdown could
   only ever draw the one district they are already looking at. */
const views = computed(() =>
    [
        props.byDistrict.length ? { value: 'district', label: 'District' } : null,
        { value: 'officer', label: 'Officer' },
        { value: 'age', label: 'Waiting' },
    ].filter(Boolean),
);

const view = ref(views.value[0].value);

const sets = computed(() => ({
    district: props.byDistrict,
    officer: props.byOfficer,
    age: props.byAge,
}));

const rows = computed(() => sets.value[view.value] ?? []);

/* One height, fixed from whichever breakdown runs longest and never
   touched again. Sizing per toggle made the card jump - and the page
   under it with it - every time somebody looked at a different cut of
   the same money. */
const height = computed(() => {
    const longest = Math.max(
        3,
        props.byDistrict.length,
        props.byOfficer.length,
        props.byAge.length,
    );

    return Math.max(150, Math.min(260, longest * 36 + 38));
});

const clickable = computed(() => view.value === 'district');

const data = computed(() => ({
    labels: rows.value.map((r) => r.label),
    datasets: [
        {
            label: 'Awaiting confirmation',
            data: rows.value.map((r) => r.amount),
            /* Amber is "waiting on somebody", the same thing the
               Pending stat card means by it. The oldest band alone
               goes red: a fortnight unconfirmed has stopped being a
               queue and become a problem. A bar reading nought is flat
               grey - there is no money there to call urgent, and a
               zero in the same amber as a real figure reads as one.
               Never colour alone: every bar carries its own name and
               its own figure. */
            backgroundColor: rows.value.map((r) => {
                if (!r.amount) return TOKENS.empty;

                return r.label === 'Over 14 days' ? TOKENS.stale : TOKENS.waiting;
            }),
            maxBarThickness: 22,
            borderRadius: 4,
        },
    ],
}));

const chartOptions = computed(() =>
    baseOptions({
        indexAxis: 'y',
        /* Room at the right for the tip labels, or the longest bar's
           own figure is drawn off the edge of the canvas. */
        layout: { padding: { right: 48, top: 2 } },
        /* The whole row answers the pointer, so a district with
           nothing waiting - which draws no bar at all - is still the
           one row you can hover and still the one you can click. */
        interaction: { mode: 'index', axis: 'y', intersect: false },
        onHover: (e, hit) => {
            e.native.target.style.cursor = clickable.value && hit.length ? 'pointer' : 'default';
        },
        onClick: (e, hit) => {
            if (!clickable.value || !hit.length) return;

            const url = props.districtUrls[hit[0].index];
            if (url) window.location = url;
        },
        plugins: {
            legend: legend(false),
            tooltip: tooltip({
                label: (ctx) => ` ${rwf(ctx.parsed.x)}`,
                afterLabel: (ctx) => {
                    const row = rows.value[ctx.dataIndex];

                    return row.count
                        ? `${row.count} ${plural(row.count, 'payment')} awaiting confirmation`
                        : 'Nothing awaiting confirmation';
                },
                footer: (items) =>
                    clickable.value
                        ? 'Click to scope this dashboard to the district'
                        : rows.value[items[0].dataIndex].count
                          ? 'Confirm these in the Fine Register'
                          : '',
            }),
        },
        scales: {
            x: valueAxis(),
            y: categoryAxis(),
        },
    }),
);
</script>

<template>
    <ChartCard
        title="Awaiting your confirmation"
        :height="height"
        :full-height="440"
    >
        <template v-if="count" #controls>
            <SelectButton
                v-model="view"
                :options="views"
                option-label="label"
                option-value="value"
                :allow-empty="false"
                size="small"
                aria-label="Break down by"
            />
            <a
                :href="reviewUrl"
                class="rounded-lg bg-good px-3 py-[7px] text-[11.5px] font-bold text-white
                       shadow-sm transition hover:brightness-95"
            >
                Review &amp; confirm
            </a>
        </template>

        <template #default>
            <div v-if="!count" class="grid h-full place-items-center text-center">
                <div>
                    <i class="pi pi-check-circle mb-2 text-[26px] text-good" />
                    <p class="text-[14px] font-bold text-ink">Nothing waiting</p>
                    <p class="mt-1 text-[12px] text-muted">
                        Every payment recorded in your area has been confirmed.
                    </p>
                </div>
            </div>

            <Chart
                v-else
                type="bar"
                :data="data"
                :options="chartOptions"
                :plugins="[barValueLabels]"
                class="h-full w-full"
            />
        </template>

        <!-- Only what the bars cannot say. The amount is their
             sum and the breakdown is their shape; how long the oldest
             entry has sat is neither. -->
        <template v-if="count" #footer>
            <div class="flex flex-wrap items-baseline gap-x-6 gap-y-2 text-[11.5px]">
                <span class="text-muted">
                    <b class="tnum text-[13px] font-extrabold text-ink">{{ count }}</b>
                    {{ plural(count, 'payment') }} on {{ fines }} {{ plural(fines, 'fine') }}
                </span>
                <span class="text-muted">
                    oldest waiting
                    <b class="tnum text-[13px] font-extrabold" :class="oldest > 14 ? 'text-bad' : 'text-ink'">
                        {{ oldest }}
                    </b>
                    {{ plural(oldest, 'day') }}
                </span>
            </div>
        </template>

    </ChartCard>
</template>
