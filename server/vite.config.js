import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
            fonts: [
                bunny('Inter', {
                    weights: [400, 500, 600, 700],
                    // Bunny returns every unicode-range subset; preloading would fetch all 28 files.
                    preload: false,
                }),
            ],
        }),
        tailwindcss(),
    ],
    build: {
        rolldownOptions: {
            output: {
                // nginx and most servers don't know .mjs and send it as application/octet-stream, which browsers
                // refuse for module scripts. The pdf.js worker is the only .mjs asset; ship it as .js.
                assetFileNames: (asset) =>
                    asset.names.some((name) => name.endsWith('.mjs')) ? 'assets/[name]-[hash].js' : 'assets/[name]-[hash][extname]',
            },
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
