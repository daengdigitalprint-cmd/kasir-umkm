<script setup lang="ts">
import LandingFooter from '@/components/landing/LandingFooter.vue';
import LandingNav from '@/components/landing/LandingNav.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, provide, ref } from 'vue';

type Video = { yt: string; judul: string; ringkas: string; diupload?: string };
type Playlist = { key: string; no: number; judul: string; deskripsi: string; id: string; video: Video[] };
type TutorialData = { channel: string; utama: { id: string; judul: string } | null; playlist: Playlist[] };

const props = defineProps<{
    maskotUrl?: string;
    canonicalUrl?: string;
    ogImageUrl?: string;
    ogImageType?: string;
    ogImageWidth?: number | null;
    ogImageHeight?: number | null;
    tutorial: TutorialData;
}>();

const pageTitle = 'Video Tutorial Aplikasi Kasir — Kasir UMKM by MaccaPOS';
const pageDescription =
    'Kumpulan video tutorial Kasir UMKM by MaccaPOS per modul: pengaturan toko, jualan di kasir, pelanggan, stok & pembelian, multi outlet, dan laporan.';

const maskotUrl = props.maskotUrl ?? '/logo-kasir-umkm.png?v=2';
const canonicalUrl = props.canonicalUrl ?? '';
const shareImageUrl = computed(() => props.ogImageUrl ?? maskotUrl);
const shareImageType = computed(() => props.ogImageType ?? 'image/webp');

provide('landingMaskotUrl', maskotUrl);

const playlists = computed(() => props.tutorial?.playlist ?? []);
const totalVideo = computed(() => playlists.value.reduce((n, p) => n + p.video.length, 0));
const channelUrl = computed(() => props.tutorial?.channel ?? 'https://www.youtube.com/@kasir_UMKM');
const playlistUrl = (id: string) => `https://www.youtube.com/playlist?list=${id}`;
const utamaUrl = computed(() => (props.tutorial?.utama?.id ? playlistUrl(props.tutorial.utama.id) : channelUrl.value));
const subscribeUrl = computed(() => `${channelUrl.value}?sub_confirmation=1`);

/** Video yang sedang diputar: thumbnail diganti iframe hanya saat diklik (halaman tetap ringan). */
const playing = ref<string | null>(null);
const thumb = (yt: string) => `https://i.ytimg.com/vi/${yt}/hqdefault.jpg`;
/** YouTube memberi gambar abu-abu 120px bila thumbnail video baru belum jadi → tampilkan sampul cadangan. */
const tanpaThumb = ref<Record<string, boolean>>({});
const cekThumb = (e: Event, yt: string) => {
    if ((e.target as HTMLImageElement).naturalWidth <= 120) tanpaThumb.value = { ...tanpaThumb.value, [yt]: true };
};
const embed = (yt: string) => `https://www.youtube-nocookie.com/embed/${yt}?autoplay=1&rel=0&modestbranding=1`;

const buyerAssetsBase = '/sastik-assets';

/** Skrip template Sastik (menu & animasi navigasi landing), sama seperti halaman Panduan. */
const templateScripts: string[] = [
    `${buyerAssetsBase}/js/jquery-3.7.1.min.js`,
    `${buyerAssetsBase}/js/bootstrap.bundle.min.js`,
    `${buyerAssetsBase}/js/swiper.min.js`,
    `${buyerAssetsBase}/js/wow.min.js`,
    `${buyerAssetsBase}/js/appear.js`,
    `${buyerAssetsBase}/js/imagesloaded.pkgd.min.js`,
    `${buyerAssetsBase}/js/isotope.pkgd.min.js`,
    `${buyerAssetsBase}/js/jquery.nice-select.min.js`,
    `${buyerAssetsBase}/js/jquery.marquee.min.js`,
    `${buyerAssetsBase}/js/jquery.magnific-popup.min.js`,
    `${buyerAssetsBase}/js/jqueryui.js`,
    `${buyerAssetsBase}/js/odometer.min.js`,
    `${buyerAssetsBase}/js/parallaxie.js`,
    `${buyerAssetsBase}/js/parallax.min.js`,
    `${buyerAssetsBase}/js/easing.min.js`,
    `${buyerAssetsBase}/js/scrollspy.js`,
    `${buyerAssetsBase}/js/plugin.js`,
    `${buyerAssetsBase}/js/lenis.js`,
    `${buyerAssetsBase}/js/main.js`,
];

const loadedScripts: HTMLScriptElement[] = [];

function loadScriptsSequentially(urls: string[]): Promise<void> {
    return urls.reduce<Promise<void>>((acc, url) => {
        return acc.then(
            () =>
                new Promise<void>((resolve) => {
                    if (document.querySelector<HTMLScriptElement>(`script[data-lp-src="${url}"]`)) {
                        resolve();
                        return;
                    }
                    const s = document.createElement('script');
                    s.src = url;
                    s.async = false;
                    s.defer = true;
                    s.dataset.lpSrc = url;
                    s.onload = () => resolve();
                    s.onerror = () => resolve();
                    document.body.appendChild(s);
                    loadedScripts.push(s);
                }),
        );
    }, Promise.resolve());
}

onMounted(() => {
    document.documentElement.classList.add('lp-landing', 'lp-tut-page');
    document.body.classList.add('lp-landing', 'fintech-saas');
    void loadScriptsSequentially(templateScripts).then(() => {
        if (document.readyState === 'complete') {
            window.dispatchEvent(new Event('load'));
        }
    });
});

onUnmounted(() => {
    document.documentElement.classList.remove('lp-landing', 'lp-tut-page');
    document.body.classList.remove('lp-landing', 'fintech-saas');
    loadedScripts.forEach((s) => s.parentNode?.removeChild(s));
    loadedScripts.length = 0;
});
</script>

<template>
    <div>
        <Head :title="pageTitle">
            <link rel="stylesheet" :href="`${buyerAssetsBase}/css/bootstrap.min.css`" />
            <link rel="stylesheet" :href="`${buyerAssetsBase}/css/fontawesome.css`" />
            <link rel="stylesheet" :href="`${buyerAssetsBase}/css/animate.css`" />
            <link rel="stylesheet" :href="`${buyerAssetsBase}/css/swiper.min.css`" />
            <link rel="stylesheet" :href="`${buyerAssetsBase}/css/odometer.css`" />
            <link rel="stylesheet" :href="`${buyerAssetsBase}/css/nice-select.css`" />
            <link rel="stylesheet" :href="`${buyerAssetsBase}/css/main.css`" />
            <!-- Gaya footer & override template bersama (sama seperti beranda/privasi). -->
            <link rel="stylesheet" href="/css/landing-custom.css" />
            <link rel="preconnect" href="https://i.ytimg.com" />

            <link rel="canonical" :href="canonicalUrl" />
            <meta name="description" :content="pageDescription" />
            <meta name="robots" content="index, follow" />
            <meta property="og:type" content="website" />
            <meta property="og:site_name" content="Kasir UMKM by MaccaPOS" />
            <meta property="og:locale" content="id_ID" />
            <meta property="og:title" :content="pageTitle" />
            <meta property="og:description" :content="pageDescription" />
            <meta property="og:url" :content="canonicalUrl" />
            <meta property="og:image" :content="shareImageUrl" />
            <meta property="og:image:type" :content="shareImageType" />
            <meta v-if="ogImageWidth && ogImageHeight" property="og:image:width" :content="String(ogImageWidth)" />
            <meta v-if="ogImageWidth && ogImageHeight" property="og:image:height" :content="String(ogImageHeight)" />
            <meta name="twitter:card" content="summary_large_image" />
            <meta name="twitter:title" :content="pageTitle" />
            <meta name="twitter:description" :content="pageDescription" />
            <meta name="twitter:image" :content="shareImageUrl" />
        </Head>

        <div id="smooth-wrapper">
            <div id="smooth-content" class="lp-tut-root">
                <LandingNav :maskot-url="maskotUrl" />

                <main id="konten">
                    <section class="lp-tut-hero">
                        <div class="lp-tut-wrap">
                            <div class="lp-tut-hero-content text-center">
                                <span class="lp-tut-badge"><i class="fa-brands fa-youtube"></i> Video tutorial</span>
                                <h1 class="lp-tut-hero-title">Belajar pakai Kasir UMKM lewat video</h1>
                                <p class="lp-tut-hero-text">
                                    Tutorial singkat per modul dengan tampilan asli aplikasi, dari mengatur toko sampai membaca laporan.
                                    Tonton langsung di sini, atau buka playlist-nya di YouTube.
                                </p>
                                <div class="lp-tut-hero-cta">
                                    <a :href="utamaUrl" target="_blank" rel="noopener" class="lp-tut-btn lp-tut-btn--orange">
                                        <i class="fa-brands fa-youtube"></i> Tonton semua di YouTube
                                    </a>
                                    <a :href="subscribeUrl" target="_blank" rel="noopener" class="lp-tut-btn lp-tut-btn--outline">
                                        Subscribe kanal
                                    </a>
                                </div>
                                <ul class="lp-tut-hero-list">
                                    <li><i class="fa-regular fa-circle-check"></i> {{ totalVideo }} video</li>
                                    <li><i class="fa-regular fa-circle-check"></i> {{ playlists.length }} playlist per topik</li>
                                    <li><i class="fa-regular fa-circle-check"></i> Gratis, berbahasa Indonesia</li>
                                </ul>
                            </div>
                        </div>
                    </section>

                    <nav class="lp-tut-chips" aria-label="Playlist tutorial">
                        <div class="lp-tut-wrap">
                            <div class="lp-tut-chips-row">
                                <a v-for="p in playlists" :key="p.key" :href="`#${p.key}`" class="lp-tut-chip">
                                    <span class="lp-tut-chip-no">{{ p.no }}</span>
                                    {{ p.judul }}
                                    <span class="lp-tut-chip-count">{{ p.video.length }}</span>
                                </a>
                            </div>
                        </div>
                    </nav>

                    <div class="lp-tut-wrap lp-tut-body">
                        <section v-for="p in playlists" :id="p.key" :key="p.key" class="lp-tut-section">
                            <header class="lp-tut-section-head">
                                <div>
                                    <span class="lp-tut-section-no">Bagian {{ p.no }}</span>
                                    <h2 class="lp-tut-section-title">{{ p.judul }}</h2>
                                    <p class="lp-tut-section-desc">{{ p.deskripsi }}</p>
                                </div>
                                <a :href="playlistUrl(p.id)" target="_blank" rel="noopener" class="lp-tut-playlist-link">
                                    <i class="fa-solid fa-list"></i> Buka playlist di YouTube
                                </a>
                            </header>

                            <div class="lp-tut-grid">
                                <article v-for="(v, i) in p.video" :key="v.yt" class="lp-tut-card">
                                    <div class="lp-tut-frame">
                                        <iframe
                                            v-if="playing === v.yt"
                                            :src="embed(v.yt)"
                                            :title="v.judul"
                                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                                            referrerpolicy="strict-origin-when-cross-origin"
                                            allowfullscreen
                                        ></iframe>
                                        <button
                                            v-else
                                            type="button"
                                            class="lp-tut-thumb"
                                            :aria-label="`Putar video: ${v.judul}`"
                                            @click="playing = v.yt"
                                        >
                                            <img
                                                v-show="!tanpaThumb[v.yt]"
                                                :src="thumb(v.yt)"
                                                :alt="v.judul"
                                                loading="lazy"
                                                width="480"
                                                height="360"
                                                @load="cekThumb($event, v.yt)"
                                            />
                                            <span v-if="tanpaThumb[v.yt]" class="lp-tut-cover">
                                                <span class="lp-tut-cover-tag">Tutorial Kasir UMKM · {{ p.judul }}</span>
                                                <span class="lp-tut-cover-title">{{ v.judul }}</span>
                                            </span>
                                            <span class="lp-tut-play"><i class="fa-solid fa-play"></i></span>
                                        </button>
                                    </div>
                                    <div class="lp-tut-card-body">
                                        <span class="lp-tut-card-no">{{ p.no }}.{{ i + 1 }}</span>
                                        <h3 class="lp-tut-card-title">{{ v.judul }}</h3>
                                        <p class="lp-tut-card-text">{{ v.ringkas }}</p>
                                    </div>
                                </article>
                            </div>
                        </section>

                        <p v-if="!playlists.length" class="lp-tut-empty">Video tutorial segera hadir.</p>

                        <div class="lp-tut-cta text-center">
                            <h2 class="lp-tut-cta-title">Siap mencoba sendiri?</h2>
                            <p class="lp-tut-cta-text">Daftar gratis, buat toko pertama, lalu ikuti tutorialnya langkah demi langkah.</p>
                            <div class="lp-tut-hero-cta">
                                <Link href="/register" class="lp-tut-btn lp-tut-btn--primary">Buat akun gratis</Link>
                                <Link href="/panduan" class="lp-tut-btn lp-tut-btn--ghost">Baca panduan tertulis</Link>
                            </div>
                        </div>
                    </div>
                </main>

                <LandingFooter :assets-base="buyerAssetsBase" />
            </div>
        </div>
    </div>
</template>

<style scoped>
.lp-tut-root {
    background: #f8fafc;
}

.lp-tut-wrap {
    width: 100%;
    max-width: 1200px;
    margin: 0 auto;
    padding-left: 24px;
    padding-right: 24px;
}

@media (max-width: 575px) {
    .lp-tut-wrap {
        padding-left: 16px;
        padding-right: 16px;
    }
}

/* Padding (bukan margin) supaya tidak "bocor" ke atas dan memperlihatkan latar gelap html. */
.lp-tut-hero {
    padding: 150px 0 64px;
    background: #7943e5;
    color: #fff;
}

.lp-tut-hero-content {
    max-width: 860px;
    margin: 0 auto;
}

.lp-tut-badge {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.4rem 0.9rem;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.16);
    font-weight: 700;
    font-size: 0.85rem;
    margin-bottom: 1rem;
}

.lp-tut-hero-title {
    color: #fff !important;
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: clamp(2rem, 4vw, 3.1rem);
    font-weight: 800;
    line-height: 1.15;
    margin-bottom: 1rem;
}

.lp-tut-hero-text {
    color: rgba(255, 255, 255, 0.88) !important;
    font-size: 1.05rem;
    line-height: 1.7;
    font-weight: 500;
    max-width: 700px;
    margin: 0 auto;
}

.lp-tut-hero-cta {
    margin-top: 1.75rem;
    display: flex;
    justify-content: center;
    flex-wrap: wrap;
    gap: 0.75rem;
}

.lp-tut-btn {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.9rem 1.7rem;
    border-radius: 999px;
    font-weight: 700;
    font-size: 0.95rem;
    text-decoration: none;
    transition: transform 0.15s ease, background-color 0.15s ease;
}

.lp-tut-btn:hover {
    transform: translateY(-2px);
}

.lp-tut-btn--orange {
    background: #f97316;
    color: #fff !important;
    box-shadow: 0 12px 30px -10px rgba(249, 115, 22, 0.5);
}

.lp-tut-btn--orange:hover {
    background: #ea580c;
}

.lp-tut-btn--outline {
    border: 1.5px solid rgba(255, 255, 255, 0.75);
    color: #fff !important;
}

.lp-tut-btn--outline:hover {
    background: #fff;
    color: #7943e5 !important;
}

.lp-tut-btn--primary {
    background: #7943e5;
    color: #fff !important;
}

.lp-tut-btn--primary:hover {
    background: #6534cf;
}

.lp-tut-btn--ghost {
    border: 1.5px solid #d6c8f7;
    color: #7943e5 !important;
    background: #fff;
}

.lp-tut-hero-list {
    margin: 1.5rem 0 0;
    padding: 0;
    list-style: none;
    display: flex;
    justify-content: center;
    flex-wrap: wrap;
    gap: 1.5rem;
    font-weight: 600;
}

.lp-tut-hero-list li {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    color: #fff;
}

.lp-tut-chips {
    background: #fff;
    border-bottom: 1px solid #ece6fb;
}

.lp-tut-chips-row {
    display: flex;
    gap: 0.5rem;
    overflow-x: auto;
    padding: 0.85rem 0;
    scrollbar-width: none;
}

.lp-tut-chip {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    flex-shrink: 0;
    padding: 0.5rem 0.9rem;
    border-radius: 999px;
    background: #fff;
    border: 1px solid #e4dcf9;
    color: #1e1b2e;
    font-weight: 700;
    font-size: 0.9rem;
    text-decoration: none;
}

.lp-tut-chip:hover {
    border-color: #7943e5;
    color: #7943e5;
}

.lp-tut-chip-no {
    display: inline-grid;
    place-items: center;
    width: 1.5rem;
    height: 1.5rem;
    border-radius: 999px;
    background: #7943e5;
    color: #fff;
    font-size: 0.75rem;
}

.lp-tut-chip-count {
    color: #94a3b8;
    font-weight: 600;
    font-size: 0.8rem;
}

.lp-tut-body {
    padding-top: 2.5rem;
    padding-bottom: 5rem;
}

.lp-tut-section {
    scroll-margin-top: 110px;
    margin-bottom: 3.5rem;
}

.lp-tut-section-head {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    margin-bottom: 1.25rem;
}

.lp-tut-section-no {
    color: #7943e5;
    font-weight: 800;
    font-size: 0.8rem;
    letter-spacing: 0.08em;
    text-transform: uppercase;
}

.lp-tut-section-title {
    margin: 0.25rem 0 0.35rem;
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 1.6rem;
    font-weight: 800;
    color: #1e1b2e;
}

.lp-tut-section-desc {
    margin: 0;
    color: #64748b;
    font-weight: 500;
}

.lp-tut-playlist-link {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.55rem 1rem;
    border-radius: 999px;
    border: 1px solid #d6c8f7;
    background: #fff;
    color: #7943e5;
    font-weight: 700;
    font-size: 0.88rem;
    text-decoration: none;
}

.lp-tut-playlist-link:hover {
    background: #7943e5;
    color: #fff;
}

.lp-tut-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 1.25rem;
}

.lp-tut-card {
    background: #fff;
    border-radius: 1.1rem;
    border: 1px solid #ece6fb;
    overflow: hidden;
    box-shadow: 0 14px 40px -30px rgba(30, 27, 46, 0.35);
    display: flex;
    flex-direction: column;
}

.lp-tut-frame {
    position: relative;
    aspect-ratio: 16 / 9;
    background: #1e1b2e;
}

.lp-tut-frame iframe,
.lp-tut-thumb {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    border: 0;
}

.lp-tut-thumb {
    padding: 0;
    cursor: pointer;
    background: #1e1b2e;
}

.lp-tut-thumb img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    transition: transform 0.3s ease;
}

.lp-tut-thumb:hover img {
    transform: scale(1.04);
}

.lp-tut-cover {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
    gap: 0.35rem;
    padding: 1rem 1.1rem;
    text-align: left;
    background: radial-gradient(circle at 85% 15%, rgba(255, 255, 255, 0.18), transparent 45%), linear-gradient(135deg, #7943e5, #4c1fb0);
    color: #fff;
}

.lp-tut-cover-tag {
    font-size: 0.72rem;
    font-weight: 700;
    opacity: 0.85;
}

.lp-tut-cover-title {
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 1.05rem;
    font-weight: 800;
    line-height: 1.3;
    max-width: 85%;
}

.lp-tut-play {
    position: absolute;
    left: 50%;
    top: 50%;
    width: 64px;
    height: 64px;
    margin: -32px 0 0 -32px;
    border-radius: 999px;
    display: grid;
    place-items: center;
    background: rgba(121, 67, 229, 0.92);
    color: #fff;
    font-size: 1.3rem;
    box-shadow: 0 10px 30px -8px rgba(0, 0, 0, 0.5);
    transition: transform 0.15s ease;
}

.lp-tut-play i {
    margin-left: 4px;
}

.lp-tut-thumb:hover .lp-tut-play {
    transform: scale(1.08);
}

.lp-tut-card-body {
    padding: 1rem 1.15rem 1.25rem;
}

.lp-tut-card-no {
    color: #7943e5;
    font-weight: 800;
    font-size: 0.78rem;
}

.lp-tut-card-title {
    margin: 0.2rem 0 0.4rem;
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 1.02rem;
    font-weight: 800;
    color: #1e1b2e;
    line-height: 1.35;
}

.lp-tut-card-text {
    margin: 0;
    color: #64748b;
    font-size: 0.9rem;
    line-height: 1.6;
}

.lp-tut-empty {
    text-align: center;
    color: #64748b;
    padding: 3rem 0;
}

.lp-tut-cta {
    margin-top: 1rem;
    padding: 2.5rem 1.75rem;
    border-radius: 1.5rem;
    background: linear-gradient(135deg, rgba(121, 67, 229, 0.12), rgba(121, 67, 229, 0.05));
}

.lp-tut-cta-title {
    margin: 0 0 0.5rem;
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 1.5rem;
    font-weight: 800;
    color: #1e1b2e;
}

.lp-tut-cta-text {
    margin: 0 auto;
    max-width: 32rem;
    color: #64748b;
    font-weight: 500;
}

@media (max-width: 991px) {
    .lp-tut-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 575px) {
    .lp-tut-grid {
        grid-template-columns: minmax(0, 1fr);
    }

    .lp-tut-hero {
        padding: 120px 0 44px;
    }
}
</style>

<style>
/* html memakai kelas `dark` (latar gelap) — di halaman ini latar dipaksa terang. */
html.lp-tut-page,
html.lp-tut-page body {
    background: #f8fafc;
}
</style>
