<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import Select from 'primevue/select';
import Button from 'primevue/button';
import Popover from 'primevue/popover';
import DatePicker from 'primevue/datepicker';

/**
 * One row of scope, above everything it scopes.
 *
 * Every control writes straight into the query string and reloads the
 * page through Inertia - no local "pending" state, no Apply button.
 * The URL is therefore always the whole truth about what is on screen,
 * which is what makes a filtered dashboard shareable and what makes
 * the back button work.
 *
 * Two of the controls may be locked: a district-bound account cannot
 * choose a district, and a sector-bound one cannot choose a sector.
 * That lock is the account's, not the page's - the server narrows the
 * figures either way; disabling the control only stops an officer
 * asking a question they will not be given an answer to.
 */
const props = defineProps({
    filters: { type: Object, required: true },
    locations: { type: Object, required: true },
    periodOptions: { type: Object, required: true },
    periodLabel: { type: String, required: true },
    cityWide: { type: Boolean, default: false },
    sectorLocked: { type: Boolean, default: false },
    district: { type: String, default: null },
    sector: { type: String, default: null },
});

const STATUSES = [
    { value: 'confirmed', label: 'Unpaid' },
    { value: 'part_paid', label: 'Part paid' },
    { value: 'paid', label: 'Paid' },
];

/* A sector list belongs to a district and a cell list to a sector, so
   each narrows as the one above it is chosen. With no district picked
   there is nothing honest to offer: a flat list of every sector in
   Kigali would let an officer filter to a sector in a district they
   are not looking at. */
const sectors = computed(() =>
    props.district ? Object.keys(props.locations[props.district] ?? {}) : [],
);

const cells = computed(() =>
    props.district && props.filters.sector
        ? props.locations[props.district]?.[props.filters.sector] ?? []
        : [],
);

/**
 * Narrow by one thing, and drop whatever hung off it.
 *
 * Changing district with a sector still set would ask for a sector of
 * the old district inside the new one - no rows, and no clue why. The
 * children are cleared in the same navigation rather than in a second
 * one, so the officer never sees the impossible in-between state.
 */
function apply(changes) {
    const next = { ...props.filters, ...changes };

    if ('district' in changes) {
        next.sector = null;
        next.cell = null;
    }

    if ('sector' in changes) {
        next.cell = null;
    }

    router.get(route_url(), clean(next), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

/* Empty strings would survive array_filter() on the server as "0" or
   as a present-but-blank filter; nulls and blanks are dropped here so
   the URL only ever carries what is actually set. */
const clean = (params) =>
    Object.fromEntries(Object.entries(params).filter(([, v]) => v !== null && v !== '' && v !== undefined));

const route_url = () => window.location.pathname;

/* Counted off the URL rather than off the resolved filters: a
   district-bound account always HAS a district, but it did not choose
   it and resetting will not clear it, so counting it would offer a
   "Reset (1)" that does nothing. What the officer can undo is exactly
   what they put in the query string. */
const activeCount = computed(() => {
    void props.filters;   // recomputed on every navigation
    return [...new URLSearchParams(window.location.search).keys()].length;
});

const reset = () => router.get(route_url(), {}, { preserveScroll: true, replace: true });

/* ---- The period picker: presets in one column, a custom range below ---- */
const periodPop = ref(null);
const customFrom = ref(props.filters.from ? new Date(props.filters.from) : null);
const customTo = ref(props.filters.to ? new Date(props.filters.to) : null);

const choosePeriod = (key, event) => {
    periodPop.value?.hide(event);
    apply({ period: key, from: null, to: null });
};

const ymd = (d) =>
    d ? `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` : null;

const applyCustom = (event) => {
    if (!customFrom.value && !customTo.value) return;
    periodPop.value?.hide(event);
    apply({ period: 'custom', from: ymd(customFrom.value), to: ymd(customTo.value) });
};
</script>

<template>
    <div
        class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl bg-white px-3.5 py-2.5
               shadow-[0_1px_3px_rgb(0_0_0/7%)] ring-1 ring-line"
    >
        <label class="min-w-[130px] flex-1">
            <Select
                :model-value="filters.district"
                :options="Object.keys(locations)"
                :disabled="!cityWide"
                placeholder="All districts"
                show-clear
                size="small"
                fluid
                @update:model-value="apply({ district: $event })"
            />
        </label>

        <label class="min-w-[130px] flex-1">
            <Select
                :model-value="filters.sector"
                :options="sectors"
                :disabled="sectorLocked || !district"
                :placeholder="district ? 'All sectors' : 'Pick a district first'"
                show-clear
                size="small"
                fluid
                @update:model-value="apply({ sector: $event })"
            />
        </label>

        <label class="min-w-[130px] flex-1">
            <Select
                :model-value="filters.cell"
                :options="cells"
                :disabled="!filters.sector"
                :placeholder="filters.sector ? 'All cells' : 'Pick a sector first'"
                show-clear
                size="small"
                fluid
                @update:model-value="apply({ cell: $event })"
            />
        </label>

        <label class="min-w-[130px] flex-1">
            <Select
                :model-value="filters.status"
                :options="STATUSES"
                option-label="label"
                option-value="value"
                placeholder="All statuses"
                show-clear
                size="small"
                fluid
                @update:model-value="apply({ status: $event })"
            />
        </label>

        <div class="min-w-[140px] flex-1">
            <Button
                :label="periodLabel"
                icon="pi pi-calendar"
                icon-pos="left"
                severity="secondary"
                outlined
                size="small"
                fluid
                class="!justify-start !gap-2 !font-normal"
                @click="periodPop.toggle($event)"
            />

            <Popover ref="periodPop">
                <div class="flex max-h-[380px] w-[300px] flex-col">
                    <div class="-mx-1 flex-1 overflow-y-auto px-1">
                        <button
                            type="button"
                            class="w-full rounded px-2.5 py-1.5 text-left text-[12.5px] hover:bg-brand-50"
                            :class="!filters.period && 'bg-brand-50 font-bold text-brand-700'"
                            @click="choosePeriod(null, $event)"
                        >
                            All time
                        </button>

                        <template v-for="(opts, group) in periodOptions" :key="group">
                            <div class="eyebrow mt-2.5 px-2.5 py-1">{{ group }}</div>
                            <button
                                v-for="(label, key) in opts"
                                :key="key"
                                type="button"
                                class="w-full rounded px-2.5 py-1.5 text-left text-[12.5px] hover:bg-brand-50"
                                :class="filters.period === key && 'bg-brand-50 font-bold text-brand-700'"
                                @click="choosePeriod(key, $event)"
                            >
                                {{ label }}
                            </button>
                        </template>
                    </div>

                    <div class="mt-2 border-t border-line pt-3">
                        <div class="eyebrow mb-2">Custom range</div>
                        <div class="flex items-center gap-2">
                            <DatePicker
                                v-model="customFrom"
                                date-format="dd M yy"
                                placeholder="From"
                                size="small"
                                show-icon
                                icon-display="input"
                                fluid
                            />
                            <DatePicker
                                v-model="customTo"
                                date-format="dd M yy"
                                placeholder="To"
                                size="small"
                                show-icon
                                icon-display="input"
                                fluid
                            />
                        </div>
                        <Button
                            label="Apply range"
                            size="small"
                            class="mt-2"
                            fluid
                            :disabled="!customFrom && !customTo"
                            @click="applyCustom"
                        />
                    </div>
                </div>
            </Popover>
        </div>

        <div class="flex items-center gap-2">
            <Button
                v-if="activeCount"
                :label="`Reset (${activeCount})`"
                icon="pi pi-times"
                severity="secondary"
                text
                size="small"
                @click="reset"
            />
            <a
                href="/fines"
                class="rounded-lg bg-good px-3 py-[7px] text-[11.5px] font-bold text-white
                       shadow-sm transition hover:brightness-95"
            >
                Fine Register
            </a>
        </div>
    </div>
</template>
