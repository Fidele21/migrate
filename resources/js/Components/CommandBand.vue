<script setup>
import { computed } from 'vue';
import CountUp from './CountUp.vue';
import { money, short } from '../composables/useFormat';

/**
 * The only place the money summary is stated.
 *
 * There used to be a strip of five tiles under this band repeating
 * collected, pending and overdue in larger type. Two statements of one
 * figure is one statement too many: the reader has to check they
 * agree, and the screen pays twice for the same sentence. The band
 * keeps it, because it also shows the three to scale against each
 * other, which a row of tiles cannot.
 *
 * Everything here is the whole: the ratio, the bar it comes from, and
 * the three parts the bar is cut into. Nothing below this line repeats
 * any of it.
 */
const props = defineProps({
    stats: { type: Object, required: true },
    links: { type: Object, required: true },
    statusMix: { type: Array, default: () => [] },
});

const total = computed(() => Number(props.stats.total) || 0);

/* Cases, not francs - the one thing the money bar cannot say, folded
   in beside the figure it belongs to rather than given a card of its
   own. */
const cases = computed(() => {
    const by = Object.fromEntries(props.statusMix.map((r) => [r.key, r.count]));

    return {
        paid: by.paid ?? 0,
        part: by.part_paid ?? 0,
        none: by.confirmed ?? 0,
    };
});

const segments = computed(() => {
    const t = total.value;

    return [
        {
            key: 'paid',
            label: 'Collected',
            value: Number(props.stats.paid) || 0,
            note: `${cases.value.paid} settled · ${cases.value.part} part paid`,
            color: '#1E9E57',
            href: props.links.paid,
        },
        {
            key: 'pending',
            label: 'Pending',
            value: Number(props.stats.pending) || 0,
            note: `${props.stats.pendingCount ?? 0} not yet due`,
            color: '#E0A200',
            href: props.links.pending,
        },
        {
            key: 'overdue',
            label: 'Overdue',
            value: Number(props.stats.overdue) || 0,
            note: `${props.stats.overdueCount ?? 0} past the date`,
            color: '#D93A2B',
            href: props.links.overdue,
        },
    ].map((s) => ({ ...s, width: t > 0 ? (100 * s.value) / t : 0 }));
});

const recovered = computed(() =>
    total.value > 0 ? (100 * (Number(props.stats.paid) || 0)) / total.value : 0,
);
</script>

<template>
    <section
        class="relative overflow-hidden rounded-xl px-5 py-4 text-white shadow-lg sm:px-6"
        style="background: linear-gradient(118deg, #04182A 0%, #072940 32%, #0E527C 70%, #116B52 100%)"
    >
        <div
            class="pointer-events-none absolute -right-20 -top-28 size-[380px] rounded-full opacity-25 blur-3xl"
            style="background: radial-gradient(circle, #F7B500 0%, transparent 68%)"
            aria-hidden="true"
        />

        <div class="relative flex flex-wrap items-center gap-x-8 gap-y-5">
            <!-- The sun, used once on the page. -->
            <div class="shrink-0">
                <p class="text-[9.5px] font-bold uppercase tracking-[1.6px] text-brand-200">Recovered</p>
                <b
                    class="block text-[44px] font-black leading-none tracking-[-0.03em]"
                    style="color: #FFD75E; text-shadow: 0 2px 16px rgb(247 181 0 / 26%)"
                >
                    <CountUp :value="recovered" :format="(n) => n.toFixed(1)" /><span
                        class="text-[22px] font-extrabold"
                        style="color: #F7B500"
                    >%</span>
                </b>
                <p class="tnum mt-1.5 text-[11.5px] text-brand-100/80">
                    {{ short(stats.paid) }} of {{ short(stats.total) }} RWF
                    <span class="text-brand-200/60">· {{ stats.entities }} premises</span>
                </p>
            </div>

            <!-- The whole of the money, to scale, with its parts named
                 underneath. One object: the bar and the legend are the
                 same three figures, not two lists of them. -->
            <div class="min-w-[320px] flex-1">
                <div class="flex h-7 overflow-hidden rounded-md bg-white/10 ring-1 ring-inset ring-white/15">
                    <a
                        v-for="s in segments"
                        :key="s.key"
                        :href="s.href"
                        :style="{ width: `${s.width}%`, background: s.color }"
                        :title="`${s.label}: ${money(s.value)} RWF`"
                        class="grid place-items-center transition first:rounded-l-md last:rounded-r-md
                               hover:brightness-110 focus-visible:outline-2 focus-visible:outline-offset-2
                               focus-visible:outline-white"
                    >
                        <span
                            v-if="s.width >= 12"
                            class="tnum px-2 text-[10.5px] font-extrabold text-white"
                            style="text-shadow: 0 1px 2px rgb(0 0 0 / 55%)"
                        >{{ s.width.toFixed(1) }}%</span>
                    </a>
                </div>

                <dl class="mt-3 flex flex-wrap gap-x-8 gap-y-3">
                    <a
                        v-for="s in segments"
                        :key="s.key"
                        :href="s.href"
                        class="group min-w-0 transition hover:opacity-80"
                    >
                        <dt class="flex items-center gap-1.5 text-[9.5px] font-semibold uppercase tracking-[1px] text-brand-200">
                            <span class="size-2 rounded-[2px]" :style="{ background: s.color }" aria-hidden="true" />
                            {{ s.label }}
                        </dt>
                        <dd class="tnum mt-0.5 text-[19px] font-extrabold leading-none">
                            {{ money(s.value) }}
                            <span class="text-[9.5px] font-bold uppercase tracking-wide text-brand-200">rwf</span>
                        </dd>
                        <dd class="mt-1 text-[10.5px] text-brand-100/55">{{ s.note }}</dd>
                    </a>
                </dl>
            </div>
        </div>
    </section>
</template>
