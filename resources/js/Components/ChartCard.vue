<script setup>
import { ref } from 'vue';
import Dialog from 'primevue/dialog';
import Button from 'primevue/button';

/**
 * The frame every chart on this desk sits in.
 *
 * Title and controls in the head, the plot below, and one full view
 * that takes the controls with it - a chart you can only switch while
 * it is small is a chart you cannot present. The expanded copy is the
 * same component tree re-rendered at size rather than the canvas
 * being moved, which is what the Blade version had to do; Vue can
 * simply draw it twice from one source of truth, so the two can never
 * disagree.
 */
defineProps({
    title: { type: String, required: true },
    /* A short unit or qualifier only - "outstanding balances",
       "by letter issue date". Never a sentence: a chart that needs
       explaining in prose is a chart that has not been drawn
       properly. */
    unit: { type: String, default: '' },
    /* Height of the plot area in the card. The full view gets its own,
       larger, fixed height - both constant, so switching between
       breakdowns never moves the page. */
    height: { type: Number, default: 260 },
    fullHeight: { type: Number, default: 460 },
});

const open = ref(false);
</script>

<template>
    <section
        class="flex h-full flex-col rounded-xl bg-white px-4 py-3 shadow-[0_1px_3px_rgb(0_0_0/7%)]
               ring-1 ring-line transition-shadow duration-200 hover:shadow-[0_4px_20px_rgb(0_0_0/7%)]"
    >
        <header class="mb-2.5 flex flex-wrap items-center justify-between gap-2">
            <div class="flex min-w-0 items-baseline gap-2">
                <h2 class="truncate text-[14.5px] font-extrabold tracking-tight text-ink">{{ title }}</h2>
                <span v-if="unit" class="eyebrow shrink-0">{{ unit }}</span>
            </div>

            <div class="flex shrink-0 items-center gap-2">
                <slot name="controls" />

                <Button
                    icon="pi pi-window-maximize"
                    text
                    rounded
                    size="small"
                    severity="secondary"
                    aria-label="Full view"
                    v-tooltip.bottom="'Full view'"
                    @click="open = true"
                />
            </div>
        </header>

        <!-- A minimum rather than a height: every card in a row is
             stretched to the tallest, and a fixed plot would leave
             the difference as a white band under the short ones. -->
        <div :style="{ minHeight: `${height}px` }" class="relative min-w-0 flex-1">
            <slot />
        </div>

        <footer v-if="$slots.footer" class="mt-2.5 border-t border-line pt-2.5">
            <slot name="footer" />
        </footer>

        <Dialog
            v-model:visible="open"
            modal
            dismissable-mask
            :header="title"
            :style="{ width: '92vw', maxWidth: '1200px' }"
            :breakpoints="{ '960px': '96vw' }"
        >
            <!-- The controls are rendered a second time rather than
                 relocated, so both copies read the same state and
                 changing one changes both. -->
            <div v-if="$slots.controls" class="mb-4 flex flex-wrap items-center gap-2">
                <slot name="controls" />
            </div>

            <div :style="{ height: `${fullHeight}px` }" class="relative min-w-0">
                <slot />
            </div>
        </Dialog>
    </section>
</template>
