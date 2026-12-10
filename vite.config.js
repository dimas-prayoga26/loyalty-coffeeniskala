import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/admin.js'],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
                // Classical display serif, close to the NISKALA wordmark.
                bunny('Marcellus', {
                    weights: [400],
                }),
                // The card's print (Kartu Loyalti Niskala): bold headings, light text.
                bunny('Fraunces', {
                    weights: [300, 700],
                }),
                // Handwriting: the barista's pen on the stamp card.
                bunny('Kalam', {
                    weights: [400],
                }),
            ],
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
