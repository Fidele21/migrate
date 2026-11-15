<script setup>
import { onMounted, ref, watch } from 'vue';

/**
 * A figure that counts up to itself once, on arrival.
 *
 * Not decoration: a number that moves is a number the eye lands on,
 * and on a screen of a dozen figures the one that animates is the one
 * being presented. Used sparingly - the hero's headline and nothing
 * else, or the effect is noise.
 *
 * Respects prefers-reduced-motion by landing on the final value
 * immediately. Motion is an accent here, never the only way a figure
 * is delivered.
 */
const props = defineProps({
    value: { type: Number, required: true },
    duration: { type: Number, default: 900 },
    format: { type: Function, default: (n) => Math.round(n).toLocaleString('en-US') },
});

const shown = ref(0);

const still = () =>
    typeof window !== 'undefined' &&
    window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

function run(to) {
    if (still() || !props.duration) {
        shown.value = to;
        return;
    }

    const from = shown.value;
    const start = performance.now();

    /* Ease-out: the figure arrives quickly and settles, rather than
       crawling the last tenth the way a linear tween does. */
    const ease = (t) => 1 - Math.pow(1 - t, 3);

    const step = (now) => {
        const t = Math.min(1, (now - start) / props.duration);
        shown.value = from + (to - from) * ease(t);

        if (t < 1) requestAnimationFrame(step);
        else shown.value = to;
    };

    requestAnimationFrame(step);
}

onMounted(() => run(props.value));
watch(() => props.value, run);
</script>

<template>
    <span class="tnum">{{ format(shown) }}</span>
</template>
