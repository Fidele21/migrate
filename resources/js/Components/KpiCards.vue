<script setup>
import { computed } from 'vue';
import Chart from 'primevue/chart';
import CountUp from './CountUp.vue';
import { TOKENS } from '../theme';
import { money, pct, short } from '../composables/useFormat';

/**
 * The money summary - stated here and nowhere else on the page.
 *
 * Five cards in the admin-template grammar: a grey icon chip, a quiet
 * label, one large figure in ink, and a small badge where a share is
 * worth naming. Colour is withheld so the two badges that do carry it
 * - collected's green, overdue's red - actually register.
 *
 * The first card holds the headline as a half-gauge: the one ratio
 * this desk is judged on, drawn as how far around the dial the money
 * has come. The gauge is the page's single flourish.
 */
const props = defineProps({
    stats: { type: Object, required: true },
    links: { type: Object, required: true },
    statusMix: { type: Array, default: () => [] },
});

const recovered = computed(() => {
    const t = Number(props.stats.total) || 0;

    return t > 0 ? (100 * (Number(props.stats.paid) || 0)) / t : 0;
});

const cases = computed(() => {
    const by = Object.fromEntries(props.statusMix.map((r) => [r.key, r.count]));

    return { paid: by.paid ?? 0, part: by.part_paid ?? 0, none: by.confirmed ?? 0 };
});

const gauge = computed(() => ({
    labels: ['Collected', 'Still owed'],
    datasets: [
        {
            data: [recovered.value, Math.max(0, 100 - recovered.value)],
            backgroundColor: [TOKENS.primary, TOKENS.track],
            borderWidth: 0,
            circumference: 180,
            rotation: 270,
            cutout: '72%',
            borderRadius: 6,
        },
    ],
}));

const gaugeOptions = {
    responsive: true,
    maintainAspectRatio: false,
    animation: { duration: 700, easing: 'easeOutQuart' },
    plugins: { legend: { display: false }, tooltip: { enabled: false } },
    events: [],
};

const CARDS = computed(() => [
    {
        key: 'total',
        label: 'Total fine',
        icon: 'pi-wallet',
        value: props.stats.total,
        href: props.links.recoverable,
        note: `${props.stats.count} fines · ${props.stats.entities} premises`,
    },
    {
        key: 'paid',
        label: 'Collected',
        icon: 'pi-check-circle',
        value: props.stats.paid,
        href: props.links.paid,
        badge: { text: pct(props.stats.paidPct), tone: 'good' },
        note: `${cases.value.paid} settled · ${cases.value.part} part paid`,
    },
    {
        key: 'pending',
        label: 'Pending',
        icon: 'pi-clock',
        value: props.stats.pending,
        href: props.links.pending,
        badge: { text: pct(props.stats.pendingPct), tone: 'muted' },
        note: `${props.stats.pendingCount} not yet due`,
    },
    {
        key: 'overdue',
        label: 'Overdue',
        icon: 'pi-exclamation-circle',
        value: props.stats.overdue,
        href: props.links.overdue,
        badge: { text: pct(props.stats.overduePct), tone: 'bad' },
        note: `${props.stats.overdueCount} past the due date`,
    },
]);

const BADGE = {
    good:  'bg-good/10 text-good',
    bad:   'bg-bad/10 text-bad',
    muted: 'bg-hair text-muted',
};
</script>

<template>
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
        <!-- The headline gauge. -->
        <a :href="links.recoverable" class="panel group relative overflow-hidden px-4 py-3.5 transition hover:border-brand-300">
            <span class="eyebrow">Recovered</span>

            <div class="relative mx-auto -mb-5 mt-1 h-[86px] w-[150px]">
                <Chart type="doughnut" :data="gauge" :options="gaugeOptions" class="h-full w-full" />
                <div class="absolute inset-x-0 bottom-0 text-center">
                    <b class="tnum text-[24px] font-bold leading-none text-ink">
                        <CountUp :value="recovered" :format="(n) => n.toFixed(1)" /><span class="text-[13px] font-semibold text-muted">%</span>
                    </b>
                </div>
            </div>

            <p class="tnum mt-auto pt-4 text-center text-[11px] text-muted">
                {{ short(stats.paid) }} of {{ short(stats.total) }} RWF
            </p>
        </a>

        <a
            v-for="c in CARDS"
            :key="c.key"
            :href="c.href"
            class="panel group px-4 py-3.5 transition hover:border-brand-300"
        >
            <span
                class="grid size-9 place-items-center rounded-lg bg-hair text-muted
                       transition group-hover:bg-brand-50 group-hover:text-brand-600"
                aria-hidden="true"
            >
                <i class="pi text-[14px]" :class="c.icon" />
            </span>

            <div class="mt-3 flex items-end justify-between gap-2">
                <div class="min-w-0">
                    <span class="eyebrow">{{ c.label }}</span>
                    <b class="tnum mt-0.5 block truncate text-[19px] font-bold leading-tight text-ink">
                        {{ money(c.value) }}
                        <small class="text-[10px] font-semibold text-muted">RWF</small>
                    </b>
                </div>

                <span v-if="c.badge" class="badge tnum shrink-0" :class="BADGE[c.badge.tone]">
                    {{ c.badge.text }}
                </span>
            </div>

            <p class="mt-1.5 truncate text-[11px] text-muted">{{ c.note }}</p>
        </a>
    </div>
</template>
