<script setup>
import { computed, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import Toast from 'primevue/toast';
import { useToast } from 'primevue/usetoast';

defineProps({
    title: { type: String, required: true },
    scope: { type: String, default: '' },
});

const page = usePage();
const user = computed(() => page.props.auth?.user ?? null);

/* The initials the Blade topbar shows, worked out the same way: the
   first letter of the first two words, so "Mukamana Alice" is MA and
   a single-word name is still one letter rather than undefined. */
const initials = computed(() =>
    (user.value?.name ?? '')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0].toUpperCase())
        .join(''),
);

/* A redirect's flash message arrives as a shared prop rather than a
   rendered element, so it is raised here once per navigation instead
   of being baked into a page that would show it again on every
   partial reload. */
const toast = useToast();

watch(
    () => page.props.flash,
    (flash) => {
        if (flash?.status) {
            toast.add({ severity: 'success', summary: flash.status, life: 5000 });
        }
        if (flash?.error) {
            toast.add({ severity: 'error', summary: flash.error, life: 8000 });
        }
    },
    { immediate: true, deep: true },
);
</script>

<template>
    <div class="min-h-full bg-canvas">
        <Toast position="top-right" />

        <header
            class="sticky top-0 z-30 border-b border-line bg-white/95 backdrop-blur
                   supports-[backdrop-filter]:bg-white/80"
        >
            <div class="mx-auto flex max-w-[1700px] items-center gap-4 px-4 py-2">
                <Link
                    href="/"
                    class="grid size-9 shrink-0 place-items-center rounded-lg text-[13px]
                           font-extrabold tracking-tight text-white shadow-sm"
                    style="background: linear-gradient(135deg, #34A8DB 0%, #2980B9 100%)"
                    title="Back to the classic dashboard"
                >
                    CoK
                </Link>

                <div class="min-w-0 flex-1">
                    <h1 class="truncate text-[15px] font-bold leading-tight text-ink">
                        {{ title }}
                    </h1>
                    <p v-if="scope" class="eyebrow truncate">{{ scope }}</p>
                </div>

                <!-- Honest about what this is. A pilot that does not say
                     so gets reported as a broken production page. -->
                <span
                    class="hidden rounded-full border border-brand-200 bg-brand-50 px-2.5 py-1
                           text-[10px] font-bold uppercase tracking-wider text-brand-700 sm:inline"
                >
                    Vue preview
                </span>

                <a
                    href="/"
                    class="hidden text-[11.5px] font-semibold text-brand-700 hover:underline md:inline"
                >
                    Classic view
                </a>

                <div v-if="user" class="flex items-center gap-2.5 border-l border-line pl-4">
                    <div class="hidden text-right leading-tight sm:block">
                        <div class="text-[12.5px] font-semibold text-ink">{{ user.name }}</div>
                        <div class="eyebrow">{{ user.role }}</div>
                    </div>
                    <div
                        class="grid size-8 shrink-0 place-items-center rounded-full bg-brand-50
                               text-[11px] font-bold text-brand-700"
                    >
                        {{ initials }}
                    </div>
                </div>
            </div>
        </header>

        <main class="mx-auto max-w-[1700px] px-4 pb-6 pt-3">
            <slot />
        </main>
    </div>
</template>
