// Configura la compilación de recursos del frontend.
import { readFile } from 'node:fs/promises';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

const fontAwesomeLicense = {
    name: 'copy-fontawesome-license',
    apply: 'build',
    async generateBundle() {
        this.emitFile({
            type: 'asset',
            fileName: 'fontawesome-free-LICENSE.txt',
            source: await readFile(
                new URL('./node_modules/@fortawesome/fontawesome-free/LICENSE.txt', import.meta.url),
                'utf8',
            ),
        });
    },
};

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        tailwindcss(),
        fontAwesomeLicense,
    ],
});
