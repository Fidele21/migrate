<script setup>
import { computed } from 'vue';
import { money, pct } from '../composables/useFormat';

/**
 * One figure from the register, and the way into the rows behind it.
 *
 * A figure nobody can open is a figure nobody can act on, so the card
 * is always a link: it lands on the Fine Register already narrowed to
 * exactly the set it totals, never an approximation of it.
 */
const props = defineProps({
    label: { type: String, required: true },
    value: { type: [Number, String], required: true },
    share: { type: [Number, String], default: null },
    note: { type: String, default: '' },
    icon: { type: String, default: 'pi-chart-bar' },
    href: { type: String, default: null },
    /* One escalation, read left to right: the total nobody disputes,
       what is resolved, a subtotal, what is early, what needs a visit.
       Each tone appears exactly once on the row, so a colour never has
       to be read against a second card wearing it. */
    tone: {
        type: String,
        default: 'base',
        validator: (v) => ['base', 'good', 'neutral', 'warn', 'bad'].includes(v),
    },
});

const TONES = {
    base:    { bar: 'bg-brand-500',  ic: 'bg-brand-50 text-brand-600',    fig: 'text-brand-700' },
    good:    { bar: 'bg-good',       ic: 'bg-good/10 text-good',          fig: 'text-good' },
    neutral: { bar: 'bg-muted/50',   ic: 'bg-muted/10 text-muted',        fig: 'text-muted' },
    warn:    { bar: 'bg-warn',       ic: 'bg-warn/10 text-warn',          fig: 'text-warn' },
    bad:     { bar: 'bg-bad',        ic: 'bg-bad/10 text-bad',            fig: 'text-bad' },
};

const t = computed(() => TONES[props.tone]);
const as = computed(() => (props.href ? 'a' : 'div'));
</script>

<template>
    <component
        :is="as"
        :href="href"
        class="group relative block overflow-hidden rounded-sm bg-white shadow-[0_1px_3px_rgb(0_0_0/7%)]
               transition duration-150"
        :class="href && 'hover:-translate-y-px hover:shadow-[0_3px_10px_rgb(0_0_0/10%)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500'"
    >
        <span class="absolute inset-x-0 top-0 h-[3px]" :class="t.bar" />

        <div class="flex items-center gap-3 px-3.5 py-2.5">
            <span
                class="grid size-6 shrink-0 place-items-center rounded-full text-[11px]"
                :class="t.ic"
                aria-hidden="true"
            >
                <i class="pi text-[10px]" :class="icon" />
            </span>

            <div class="min-w-0 flex-1">
                <div class="eyebrow">{{ label }}</div>

                <div class="mt-0.5 flex flex-wrap items-baseline gap-x-1.5">
                    <b class="tnum text-[18px] font-extrabold leading-tight text-ink">
                        {{ money(value) }}
                    </b>
                    <small class="text-[10px] font-bold uppercase tracking-wide text-muted">
                        RWF
                    </small>

                    <i
                        v-if="share !== null"
                        class="tnum ml-auto text-[13px] font-extrabold not-italic"
                        :class="t.fig"
                    >
                        {{ pct(share) }}
                    </i>
                </div>

                <div v-if="note" class="mt-0.5 truncate text-[11px] text-muted">{{ note }}</div>
            </div>
        </div>
    </component>
</template>
