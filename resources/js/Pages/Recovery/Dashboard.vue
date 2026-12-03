<script setup>
import { computed } from 'vue';
import { Head } from '@inertiajs/vue3';
import AppShell from '../../Layouts/AppShell.vue';
import FilterBar from '../../Components/FilterBar.vue';
import CommandBand from '../../Components/CommandBand.vue';
import AgeingChart from '../../Components/AgeingChart.vue';
import AwaitingCard from '../../Components/AwaitingCard.vue';
import TrendChart from '../../Components/TrendChart.vue';
import RecoveryRateChart from '../../Components/RecoveryRateChart.vue';
import DebtorsTable from '../../Components/DebtorsTable.vue';

/**
 * The recovery desk, on one screen.
 *
 * Two rules decide the layout.
 *
 * ONE FIGURE, ONE PLACE. The command band holds the money summary -
 * the ratio, the three parts, the case counts - and nothing below it
 * restates any of them. A strip of tiles repeating collected, pending
 * and overdue in larger type was the worst of it; the arrears chart's
 * footer repeating its own bars, and the debtor table's header
 * repeating the outstanding total, were the rest. A reader who sees a
 * number twice has to check the two agree, which is work the screen
 * created for itself.
 *
 * NO SCROLLING FOR THE ESSENTIALS. Six panels in two rows of four
 * columns under a band, sized so a 1080p window holds all of it. The
 * only thing that scrolls is the inside of the worklist, which is a
 * list and is meant to.
 *
 * What each panel is for, and why nothing else could answer it:
 *
 *   Arrears by age    how bad - late and hopeless are not the same debt
 *   Fine over time    direction, by the day each letter went out
 *   Awaiting          the only panel that is work rather than information
 *   Who to chase      the worklist the rest of the screen argues for
 *   Recovery rate     where - the one geographic cut
 */
const props = defineProps({
    role: { type: String, required: true },
    empty: { type: Boolean, default: false },

    cityWide: { type: Boolean, default: false },
    sectorLocked: { type: Boolean, default: false },
    district: { type: String, default: null },
    sector: { type: String, default: null },

    filters: { type: Object, default: () => ({}) },
    periodLabel: { type: String, default: 'All time' },
    periodOptions: { type: Object, default: () => ({}) },
    locations: { type: Object, default: () => ({}) },

    stats: { type: Object, default: () => ({}) },
    links: { type: Object, default: () => ({}) },

    ageing: { type: Array, default: () => [] },
    statusMix: { type: Array, default: () => [] },
    topDebtors: { type: Array, default: () => [] },

    primaryLabel: { type: String, default: 'District' },
    secondaryLabel: { type: String, default: 'Sector' },
    locationPrimary: { type: Array, default: () => [] },
    locationSecondary: { type: Array, default: () => [] },
    locationPrimaryUrls: { type: Array, default: () => [] },
    locationSecondaryUrls: { type: Array, default: () => [] },

    monthly: { type: Array, default: () => [] },
    yearly: { type: Array, default: () => [] },
    monthlyByYear: { type: Object, default: () => ({}) },
    yearOptions: { type: Array, default: () => [] },

    canConfirmPayment: { type: Boolean, default: false },
    awaitingTotal: { type: Number, default: 0 },
    awaitingCount: { type: Number, default: 0 },
    awaitingFines: { type: Number, default: 0 },
    awaitingOldest: { type: Number, default: 0 },
    awaitingByDistrict: { type: Array, default: () => [] },
    awaitingByOfficer: { type: Array, default: () => [] },
    awaitingByAge: { type: Array, default: () => [] },
    awaitingDistrictUrls: { type: Array, default: () => [] },
    awaitingUrl: { type: String, default: '/fines' },
});

const where = computed(() =>
    [props.district || 'All districts', props.sector, props.filters?.cell].filter(Boolean).join(' · '),
);

const scope = computed(() => `${props.role} — ${where.value} — ${props.periodLabel}`);
</script>

<template>
    <Head title="Fine recovery" />

    <AppShell title="Fine recovery" :scope="scope">
        <section
            v-if="empty"
            class="grid place-items-center rounded-xl bg-white px-6 py-24 text-center
                   shadow-[0_1px_3px_rgb(0_0_0/7%)] ring-1 ring-line"
        >
            <div>
                <i class="pi pi-inbox mb-3 text-[34px] text-muted" />
                <h2 class="text-[17px] font-bold text-ink">No fines recorded yet</h2>
                <p class="mx-auto mt-2 max-w-md text-[12.5px] leading-relaxed text-muted">
                    They will appear here once inspectors propose them and a Senior or Chief
                    Inspector confirms.
                </p>
            </div>
        </section>

        <div v-else class="flex flex-col gap-3">
            <CommandBand :stats="stats" :links="links" :status-mix="statusMix" />

            <FilterBar
                :filters="filters"
                :locations="locations"
                :period-options="periodOptions"
                :period-label="periodLabel"
                :city-wide="cityWide"
                :sector-locked="sectorLocked"
                :district="district"
                :sector="sector"
            />

            <!-- Row one: how bad, which direction, and what can be
                 cleared this morning. The trend takes two columns
                 because twelve months of stacked bars need the width;
                 the other two are category charts and do not. -->
            <div class="grid gap-3 xl:grid-cols-4">
                <AgeingChart :bands="ageing" />

                <div class="xl:col-span-2">
                    <TrendChart
                        :monthly="monthly"
                        :yearly="yearly"
                        :monthly-by-year="monthlyByYear"
                        :year-options="yearOptions"
                    />
                </div>

                <AwaitingCard
                    v-if="canConfirmPayment"
                    :total="awaitingTotal"
                    :count="awaitingCount"
                    :fines="awaitingFines"
                    :oldest="awaitingOldest"
                    :by-district="awaitingByDistrict"
                    :by-officer="awaitingByOfficer"
                    :by-age="awaitingByAge"
                    :district-urls="awaitingDistrictUrls"
                    :review-url="awaitingUrl"
                />

                <RecoveryRateChart
                    v-else
                    :primary-label="primaryLabel"
                    :secondary-label="secondaryLabel"
                    :primary="locationPrimary"
                    :secondary="locationSecondary"
                    :primary-urls="locationPrimaryUrls"
                    :secondary-urls="locationSecondaryUrls"
                />
            </div>

            <!-- Row two: the worklist, and where the money sits.
                 Recovery rate already moved up to row one's third slot
                 for a viewer without canConfirmPayment (see above), so
                 it does not repeat here - the worklist just takes the
                 whole row instead of leaving the fourth column empty. -->
            <div class="grid gap-3 xl:grid-cols-4">
                <div :class="canConfirmPayment ? 'xl:col-span-3' : 'xl:col-span-4'">
                    <DebtorsTable :rows="topDebtors" />
                </div>

                <RecoveryRateChart
                    v-if="canConfirmPayment"
                    :primary-label="primaryLabel"
                    :secondary-label="secondaryLabel"
                    :primary="locationPrimary"
                    :secondary="locationSecondary"
                    :primary-urls="locationPrimaryUrls"
                    :secondary-urls="locationSecondaryUrls"
                />
            </div>
        </div>
    </AppShell>
</template>
