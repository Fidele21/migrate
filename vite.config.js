import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        vue({
            /* Inertia resolves pages by path, and Vue's SFC compiler
               needs asset URLs left alone so Vite can fingerprint
               them rather than the browser resolving them against the
               page's own route. */
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        tailwindcss(),
    ],

    build: {
        /* No manualChunks. Splitting vendor code by package looked
           tidy and produced a page that would not boot: PrimeVue's
           modules reference each other circularly, and hand-cut chunks
           evaluate in an order that trips the temporal dead zone -
           "Cannot access 'Dt' before initialization", nothing mounts,
           blank screen. Rollup's own chunking is correct by
           construction because it is derived from the import graph.
           If the bundle ever needs splitting, split by ROUTE (a lazy
           import.meta.glob in app.js), never by package. */
        chunkSizeWarningLimit: 900,
    },

    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
