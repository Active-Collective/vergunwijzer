import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/js/quill-editor.js', 'resources/css/filament/admin/theme.css', 'resources/css/quill-editor.css'],
            refresh: true,
        }),
        tailwindcss(),
    ],
});
