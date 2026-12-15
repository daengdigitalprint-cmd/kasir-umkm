import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

export default defineConfig({
    server: {
        watch: {
            // Vite mengawasi seluruh folder proyek (selain node_modules/.git). Di sini ada ±50 ribu berkas yang
            // bukan kode tampilan aplikasi (vendor, aplikasi/proyek lain, video). Mengawasinya membuat Vite dev
            // sangat lambat di Windows, jadi dilewati. Perubahan kode PHP tetap memuat ulang halaman (refresh).
            ignored: [
                '**/vendor/**',
                '**/storage/**',
                '**/public/**',
                '**/video-konten/**',
                '**/video-explainer/**',
                '**/video-ads/**',
                '**/remotion-video/**',
                '**/motion/**',
                '**/absensi-app/**',
                '**/android-app/**',
                '**/nativephp/**',
                '**/Sastik/**',
                '**/buyer-file/**',
                '**/docs/**',
                '**/.deploy-build/**',
            ],
        },
    },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts', 'resources/css/landing-custom.css'],
            ssr: 'resources/js/ssr.ts',
            refresh: true,
        }),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
});
