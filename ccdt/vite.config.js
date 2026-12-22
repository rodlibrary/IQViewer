import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

// Builds resources/assets into public/build (read by Laravel's Vite helper
// through public/build/manifest.json).
//
// The JS bundle is an IIFE loaded with a plain <script> tag rather than a
// deferred ES module, so window.$ / window.jQuery exist before
// public/js/equalheight.js and any inline scripts run, as they did with
// Laravel Mix. For that reason there is no Vite dev server: use
// `npm run build` (or `npm run watch` while editing).
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/assets/sass/app.scss', 'resources/assets/js/app.js'],
        }),
    ],
    build: {
        modulePreload: false,
        rolldownOptions: {
            output: {
                // IIFE output is not allowed with two inputs (CSS + JS), so
                // keep ES format and wrap the self-contained JS chunk in an
                // IIFE; it has no imports or exports once bundled.
                banner: (chunk) => (chunk.isEntry ? '(function(){' : ''),
                footer: (chunk) => (chunk.isEntry ? '})();' : ''),
            },
        },
    },
    css: {
        preprocessorOptions: {
            scss: {
                // Bootstrap 3 (bootstrap-sass) predates the Sass module system;
                // silence its deprecation warnings rather than fork it.
                quietDeps: true,
                silenceDeprecations: ['import', 'global-builtin', 'slash-div', 'color-functions', 'if-function'],
            },
        },
    },
});
