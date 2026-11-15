import './bootstrap';

import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import PrimeVue from 'primevue/config';
import ToastService from 'primevue/toastservice';
import Tooltip from 'primevue/tooltip';
import { CityOfKigali } from './theme';

/**
 * The Vue application, mounted only on routes that return an Inertia
 * response. Every Blade screen in this project renders without any of
 * this ever loading.
 */
createInertiaApp({
    title: (title) => (title ? `${title} — CoK IDMS` : 'CoK IDMS'),

    /* Pages are resolved eagerly rather than by dynamic import: there
       is one of them so far, and code-splitting a single page costs a
       round trip to save nothing. Switch the glob to lazy (drop
       `eager`) once this directory has real weight. */
    resolve: (name) => {
        const pages = import.meta.glob('./Pages/**/*.vue', { eager: true });
        const page = pages[`./Pages/${name}.vue`];

        if (!page) {
            throw new Error(`Inertia page not found: ./Pages/${name}.vue`);
        }

        return page;
    },

    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(PrimeVue, {
                theme: {
                    preset: CityOfKigali,
                    options: {
                        /* No dark mode for now: the Blade application
                           has one look, and a half-dark pilot beside it
                           would read as a bug. The selector is still
                           named so turning it on later is one class on
                           <html> rather than a theme rewrite. */
                        darkModeSelector: '.cok-dark',

                        /* PrimeVue's component CSS is put in its own
                           layer, ordered BEFORE Tailwind's utilities -
                           so a utility class on a PrimeVue component
                           wins, which is the whole reason for pairing
                           the two. The matching @layer declaration is
                           at the top of resources/css/app.css; both
                           must agree or the order silently reverts to
                           source order. */
                        cssLayer: {
                            name: 'primevue',
                            order: 'theme, base, primevue',
                        },
                    },
                },
                ripple: true,
            })
            .use(ToastService)
            .directive('tooltip', Tooltip)
            .mount(el);
    },

    /* The City's own blue, so the loading bar is not a stock pink
       stripe across the top of a government page. */
    progress: {
        color: '#34A8DB',
        showSpinner: false,
    },
});
