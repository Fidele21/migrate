<script setup>
import { computed, ref } from 'vue';
import DataTable from 'primevue/datatable';
import Column from 'primevue/column';
import IconField from 'primevue/iconfield';
import InputIcon from 'primevue/inputicon';
import InputText from 'primevue/inputtext';
import { money, plural } from '../composables/useFormat';

/**
 * Who to ring on Monday.
 *
 * Every other panel here tells an officer how the district is doing.
 * None of them say what to actually do, and a dashboard that only
 * aggregates is a dashboard people look at once a month. This is the
 * worklist the rest of the screen is the argument for.
 *
 * Ranked by what is still OUTSTANDING, never by the fine's face
 * value: a six-million fine already paid down to fifty thousand is
 * not this week's problem, however large it looks in the register.
 */
const props = defineProps({
    rows: { type: Array, required: true },
});

const q = ref('');

const filtered = computed(() => {
    const term = q.value.trim().toLowerCase();
    if (!term) return props.rows;

    return props.rows.filter((r) =>
        [r.premises, r.owner, r.reference, r.district, r.sector]
            .filter(Boolean)
            .some((v) => String(v).toLowerCase().includes(term)),
    );
});

/* Days late is one signed number so the column can sort on it: below
   zero is days still in hand, above is days past the date. Null is a
   fine with no due date on record at all - which is not "on time",
   it is unknown, and is said so rather than shown as a dash that
   reads like zero. */
function lateness(days) {
    if (days === null) return { text: 'No due date', tone: 'text-muted' };
    if (days > 90) return { text: `${days} days late`, tone: 'font-bold text-bad' };
    if (days > 0) return { text: `${days} ${plural(days, 'day')} late`, tone: 'text-warn font-semibold' };

    return { text: `${Math.abs(days)} ${plural(Math.abs(days), 'day')} left`, tone: 'text-muted' };
}

const open = (event) => {
    if (event.data?.url) window.location = event.data.url;
};
</script>

<template>
    <section class="flex h-full flex-col rounded-xl bg-white px-4 py-3 shadow-[0_1px_3px_rgb(0_0_0/7%)] ring-1 ring-line">
        <header class="mb-2.5 flex flex-wrap items-center justify-between gap-2">
            <div class="flex min-w-0 items-baseline gap-2">
                <h2 class="text-[14.5px] font-extrabold tracking-tight text-ink">Who to chase</h2>
                <span class="eyebrow shrink-0">{{ filtered.length }} {{ plural(filtered.length, 'case') }}</span>
            </div>

            <IconField>
                <InputIcon class="pi pi-search" />
                <InputText v-model="q" placeholder="Search" size="small" class="w-[170px]" />
            </IconField>
        </header>

        <DataTable
            :value="filtered"
            data-key="id"
            removable-sort
            sort-field="outstanding"
            :sort-order="-1"
            size="small"
            scrollable
            scroll-height="212px"
            row-hover
            class="text-[12.5px]"
            @row-click="open"
        >
            <template #empty>
                <div class="py-10 text-center">
                    <i class="pi pi-check-circle mb-2 text-[24px] text-good" />
                    <p class="text-[13px] font-bold text-ink">Nothing outstanding</p>
                    <p class="mt-1 text-[12px] text-muted">
                        {{ q ? 'No case matches that search.' : 'Every confirmed fine in scope has been settled.' }}
                    </p>
                </div>
            </template>

            <Column field="premises" header="Premises" sortable style="min-width: 200px">
                <template #body="{ data }">
                    <div class="min-w-0">
                        <div class="truncate font-semibold text-ink">{{ data.premises }}</div>
                        <div class="truncate text-[11px] text-muted">
                            {{ data.owner || data.reference }}
                        </div>
                    </div>
                </template>
            </Column>

            <Column field="district" header="Where" sortable style="min-width: 130px">
                <template #body="{ data }">
                    <div class="text-[12px] text-ink">{{ data.district }}</div>
                    <div v-if="data.sector" class="text-[11px] text-muted">{{ data.sector }}</div>
                </template>
            </Column>

            <!-- Owed over fined, and the bar is the same two numbers
                 drawn - so the row needs no second "recovered" column
                 saying it a third way. -->
            <Column field="outstanding" header="Owed" sortable style="min-width: 170px">
                <template #body="{ data }">
                    <div class="flex items-baseline gap-1.5">
                        <span class="tnum text-[13px] font-extrabold text-ink">{{ money(data.outstanding) }}</span>
                        <span class="tnum text-[10.5px] text-muted">of {{ money(data.amount) }}</span>
                    </div>
                    <div class="mt-1 h-1.5 w-full max-w-[130px] overflow-hidden rounded-full bg-bad/15">
                        <div
                            class="h-full rounded-full bg-good transition-[width] duration-700"
                            :style="{ width: `${data.recovered}%` }"
                        />
                    </div>
                </template>
            </Column>

            <Column field="daysLate" header="Due" sortable style="min-width: 130px">
                <template #body="{ data }">
                    <span class="text-[12px]" :class="lateness(data.daysLate).tone">
                        {{ lateness(data.daysLate).text }}
                    </span>
                </template>
            </Column>

            <Column style="width: 60px">
                <template #body="{ data }">
                    <a
                        :href="data.url"
                        class="inline-grid size-7 place-items-center rounded-md text-muted transition
                               hover:bg-brand-50 hover:text-brand-600"
                        :aria-label="`Open ${data.premises}`"
                        @click.stop
                    >
                        <i class="pi pi-arrow-up-right text-[11px]" />
                    </a>
                </template>
            </Column>
        </DataTable>
    </section>
</template>
