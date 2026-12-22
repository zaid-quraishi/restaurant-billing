import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/pos/main.jsx',
                'resources/js/kds/main.jsx',
                'resources/js/captain/main.jsx',
                'resources/js/floor/main.jsx',
                'resources/js/shop/main.jsx',
                'resources/js/menu-import/main.jsx',
                'resources/js/onboarding/main.jsx',
                'resources/css/filament/admin/theme.css',
            ],
            refresh: true,
            fonts: [
                bunny('Karla', {
                    weights: [300, 400, 500, 600, 700],
                }),
                bunny('Playfair Display', {
                    weights: [600, 700, 800],
                }),
            ],
        }),
        tailwindcss(),
        react(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
