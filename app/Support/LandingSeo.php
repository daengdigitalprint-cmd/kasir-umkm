<?php

namespace App\Support;

final class LandingSeo
{
    private const SITE_NAME = 'Kasir UMKM by MaccaPOS';

    /** Judul & deskripsi beranda (juga dipakai Landing/Index.vue lewat props agar selalu sama). */
    public const HOME_TITLE = 'Aplikasi Kasir Online Gratis untuk UMKM | Kasir UMKM by MaccaPOS';

    /** Maks. ±155 karakter agar tidak terpotong di hasil Google. */
    public const HOME_DESCRIPTION = 'Aplikasi kasir online gratis untuk UMKM: catat penjualan, kelola stok, cetak struk, dan lihat laporan keuangan dari HP. Mulai gratis dengan paket Starter.';

    /**
     * URL maskot untuk UI (utama WebP + cache-bust jika ada).
     */
    public static function maskotAssetUrl(): string
    {
        // Logo Kasir UMKM by MaccaPOS: versi 360px WebP untuk tampilan, PNG 1200px sebagai cadangan.
        $small = public_path('logo-kasir-umkm-sm.webp');
        if (is_file($small)) {
            return asset('logo-kasir-umkm-sm.webp').'?v='.filemtime($small);
        }

        $path = public_path('logo-kasir-umkm.png');
        $url = asset('logo-kasir-umkm.png');

        return is_file($path) ? $url.'?v='.filemtime($path) : $url;
    }

    /**
     * File JS/CSS template landing (public/sastik-assets) yang dimuat Index.vue.
     * Dipakai untuk versi cache-busting: begitu salah satu berubah saat deploy,
     * browser mengambil ulang semuanya (mencegah main.js lama tercampur
     * dengan Index.vue baru).
     */
    private const LANDING_ASSET_FILES = [
        'sastik-assets/css/landing.min.css',
        'sastik-assets/js/main.js',
        'sastik-assets/js/plugin.js',
        'sastik-assets/js/gsap-core.min.js',
        'sastik-assets/js/lenis.js',
        'sastik-assets/js/jquery.marquee.min.js',
        'sastik-assets/js/bootstrap.bundle.min.js',
        'sastik-assets/js/jquery-3.7.1.min.js',
    ];

    public static function landingAssetVersion(): string
    {
        $parts = [];
        foreach (self::LANDING_ASSET_FILES as $file) {
            $abs = public_path($file);
            $parts[] = is_file($abs) ? $file.':'.filemtime($abs).':'.filesize($abs) : $file.':missing';
        }

        return substr(md5(implode('|', $parts)), 0, 10);
    }

    /**
     * URL font ikon (woff2 + ?v=) yang dipakai landing.min.css, untuk <link rel="preload">.
     * Diambil dari CSS-nya sendiri supaya versinya selalu sama persis (preload yang URL-nya
     * beda dari CSS justru membuat font diunduh dua kali).
     *
     * @return list<string>
     */
    public static function landingFontPreloads(): array
    {
        if (! self::landingOptimized()) {
            return [];
        }

        return \Illuminate\Support\Facades\Cache::rememberForever(
            'landing-font-preloads:'.self::landingAssetVersion(),
            function (): array {
                $css = (string) file_get_contents(public_path('sastik-assets/css/landing.min.css'));
                preg_match_all('#\.\./fonts/landing/([\w.-]+\.woff2\?v=[0-9a-f]+)#', $css, $m);

                return array_values(array_map(
                    fn (string $file): string => '/sastik-assets/fonts/landing/'.$file,
                    array_unique($m[1]),
                ));
            },
        );
    }

    /**
     * true jika aset landing teroptimasi tersedia di server:
     *  - landing.min.css + font ikon subset (scripts/build-landing-css.mjs, build-landing-icons.py)
     *  - gsap-core.min.js (GSAP core saja, tanpa ScrollTrigger/SplitText dari plugin.js)
     * Jika belum ter-deploy, Index.vue kembali memuat CSS asli & plugin.js
     * sehingga halaman tidak rusak (404 / gsap undefined).
     */
    public static function landingOptimized(): bool
    {
        foreach ([
            'sastik-assets/css/landing.min.css',
            'sastik-assets/fonts/landing/fa-solid-900.woff2',
            'sastik-assets/fonts/landing/fa-regular-400.woff2',
            'sastik-assets/fonts/landing/fa-brands-400.woff2',
            'sastik-assets/js/gsap-core.min.js',
        ] as $file) {
            if (! is_file(public_path($file))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Stylesheet render-blocking yang dimuat SERVER di <head> untuk halaman publik.
     *
     * Halaman-halaman ini memasang CSS lewat <Head> Inertia, yang baru berjalan
     * SETELAH Vue merender — akibatnya header/footer sempat tampil tanpa gaya
     * (±3 dtk di 4G). Dengan link di <head>, CSS sudah siap sebelum render.
     * Urutan HARUS sama dengan urutan di <Head> masing-masing halaman (cascade);
     * link yang sama di <Head> tetap ada (file identik hanya diunduh sekali).
     *
     * @return list<string>
     */
    public static function serverStylesheets(string $component): array
    {
        $sastik = '/sastik-assets/css/';

        return match ($component) {
            'Landing/Index' => self::landingOptimized()
                ? ['/sastik-assets/css/landing.min.css?v='.self::landingAssetVersion()]
                : [],
            // Lihat <Head> di resources/js/pages/Landing/Panduan.vue
            'Landing/Panduan' => [
                'https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,700,0..1,0&display=swap',
                $sastik.'bootstrap.min.css',
                $sastik.'fontawesome.css',
                $sastik.'animate.css',
                $sastik.'swiper.min.css',
                $sastik.'odometer.css',
                $sastik.'nice-select.css',
                $sastik.'main.css',
            ],
            // Lihat <Head> di resources/js/pages/Landing/Tutorial.vue
            'Landing/Tutorial' => [
                $sastik.'bootstrap.min.css',
                $sastik.'fontawesome.css',
                $sastik.'animate.css',
                $sastik.'swiper.min.css',
                $sastik.'odometer.css',
                $sastik.'nice-select.css',
                $sastik.'main.css',
                '/css/landing-custom.css',
            ],
            // Lihat <Head> di Privacy.vue / Terms.vue / RefundPolicy.vue (CSS lain di sana async).
            'Landing/Privacy', 'Landing/Terms', 'Landing/RefundPolicy' => [
                $sastik.'bootstrap.min.css',
                $sastik.'fontawesome.css',
                $sastik.'main.css',
                '/css/landing-custom.css',
            ],
            default => [],
        };
    }

    /** Lokasi HTML prerender landing (dibuat scripts/prerender-landing.mjs). */
    public static function landingPrerenderPath(): string
    {
        return resource_path('prerender/landing.html');
    }

    /**
     * HTML prerender landing untuk disisipkan ke <div id="app"> (crawler tanpa JS).
     * null bila file belum ada/kosong -> blade memakai @inertia biasa.
     */
    public static function landingPrerenderHtml(): ?string
    {
        $path = self::landingPrerenderPath();
        if (! is_file($path)) {
            return null;
        }
        $html = trim((string) file_get_contents($path));

        return $html !== '' ? self::injectLatestArticles(self::injectLivePrices($html)) : null;
    }

    /**
     * Halaman publik selain beranda yang juga di-prerender (scripts/prerender-landing.mjs).
     * Kunci = komponen Inertia; file = nama di resources/prerender/; props = props yang
     * menentukan isi halaman (dicocokkan agar prerender basi tidak pernah disajikan).
     *
     * @var array<string, array{file: string, path: string, props: list<string>}>
     */
    public const PAGE_PRERENDERS = [
        'Landing/Panduan' => ['file' => 'panduan', 'path' => '/panduan', 'props' => []],
        'Landing/Tutorial' => ['file' => 'tutorial', 'path' => '/tutorial', 'props' => ['tutorial']],
        'Landing/Privacy' => ['file' => 'privacy', 'path' => '/privacy', 'props' => []],
        'Landing/RefundPolicy' => ['file' => 'refund', 'path' => '/refund', 'props' => []],
        'Landing/Terms' => ['file' => 'terms', 'path' => '/terms', 'props' => []],
        'Affiliate/Landing' => ['file' => 'afiliasi', 'path' => '/afiliasi', 'props' => ['rules', 'examples', 'viewer', 'adminPreview']],
    ];

    /**
     * HTML prerender untuk <div id="app"> halaman publik (crawler tanpa JavaScript).
     *
     * Hanya untuk tamu, dan hanya bila props konten saat prerender sama dengan sekarang
     * (resources/prerender/<file>.props.json). Bila konten sudah berubah (mis. video
     * tutorial baru, aturan komisi afiliasi diubah) prerender dianggap basi -> null,
     * sehingga blade kembali ke @inertia biasa dan crawler tidak melihat data lama.
     *
     * @param  array<string, mixed>  $props
     */
    public static function pagePrerenderHtml(string $component, array $props): ?string
    {
        if ($component === 'Landing/Index') {
            return self::landingPrerenderHtml();
        }

        $config = self::PAGE_PRERENDERS[$component] ?? null;
        if ($config === null || auth()->check()) {
            return null;
        }

        $htmlPath = resource_path("prerender/{$config['file']}.html");
        $propsPath = resource_path("prerender/{$config['file']}.props.json");
        if (! is_file($htmlPath) || ! is_file($propsPath)) {
            return null;
        }

        $stored = json_decode((string) file_get_contents($propsPath), true);
        if (! is_array($stored) || $stored != self::prerenderContentProps($component, $props)) {
            return null;
        }

        $html = trim((string) file_get_contents($htmlPath));

        return $html !== '' ? str_replace('__SITE_URL__', rtrim(url('/'), '/'), $html) : null;
    }

    /**
     * Props konten halaman, dinormalkan lewat JSON agar sebanding dengan file
     * .props.json yang ditulis skrip prerender.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    public static function prerenderContentProps(string $component, array $props): array
    {
        $keys = self::PAGE_PRERENDERS[$component]['props'] ?? [];
        $picked = [];
        foreach ($keys as $key) {
            $picked[$key] = $props[$key] ?? null;
        }
        $normalized = json_decode((string) json_encode($picked), true);

        return is_array($normalized) ? $normalized : [];
    }

    /**
     * Artikel blog terbaru untuk bagian "Tips" di beranda (prop latestArticles).
     *
     * @return list<array{title: string, url: string, excerpt: ?string, date: ?string, image: ?string, image_alt: ?string, image_width: ?int, image_height: ?int}>
     */
    public static function latestArticles(int $limit = 3): array
    {
        try {
            return \App\Models\Article::query()
                ->published()
                ->orderByDesc('published_at')
                ->limit($limit)
                ->get(['title', 'slug', 'excerpt', 'published_at', 'featured_image', 'featured_image_alt', 'focus_keyword'])
                ->map(function (\App\Models\Article $a): array {
                    // Versi kartu 800 px, bukan unggahan asli (bisa 2.700 px / ±500 KB).
                    $card = $a->featuredImageCard();
                    $image = $card['url'] ?? null;
                    $dim = $card;

                    return [
                        'title' => (string) $a->title,
                        'url' => $a->publicUrl(),
                        'excerpt' => filled($a->excerpt) ? \Illuminate\Support\Str::limit(strip_tags((string) $a->excerpt), 160) : null,
                        'date' => $a->published_at?->locale('id')->translatedFormat('j F Y'),
                        'image' => $image,
                        'image_alt' => $image ? $a->featuredImageAlt() : null,
                        'image_width' => $dim['width'] ?? null,
                        'image_height' => $dim['height'] ?? null,
                    ];
                })
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Ganti daftar artikel di HTML prerender dengan artikel terbaru.
     *
     * Sama alasannya dengan injectLivePrices: prerender adalah potret statis,
     * sedangkan artikel terus bertambah. Daftar artikel di prerender (bila ada)
     * diganti versi terbaru; bila tidak ada artikel terbit, bagian blog dibuang.
     */
    private static function injectLatestArticles(string $html): string
    {
        if (! str_contains($html, 'lp-blog-grid')) {
            return $html;
        }

        $articles = self::latestArticles();

        if ($articles === []) {
            return (string) preg_replace('/<section class="lp-blog[^"]*".*?<\/section>/is', '', $html, 1);
        }

        $items = '';
        foreach ($articles as $a) {
            // Struktur harus sama dengan template LandingBlog.vue.
            $thumb = $a['image']
                ? '<span class="lp-blog-thumb"><img src="'.e($a['image']).'" alt="'.e((string) $a['image_alt']).'"'
                    .($a['image_width'] && $a['image_height'] ? ' width="'.(int) $a['image_width'].'" height="'.(int) $a['image_height'].'"' : '')
                    .' loading="lazy" decoding="async"></span>'
                : '';

            $items .= '<li class="lp-blog-card"><a href="'.e($a['url']).'" class="lp-blog-link">'
                .$thumb
                .'<div class="lp-blog-body">'
                .($a['date'] ? '<span class="lp-blog-date">'.e($a['date']).'</span>' : '')
                .'<h3 class="lp-blog-title">'.e($a['title']).'</h3>'
                .($a['excerpt'] ? '<p class="lp-blog-excerpt">'.e($a['excerpt']).'</p>' : '')
                .'<span class="lp-blog-more">Baca artikel &rarr;</span></div></a></li>';
        }

        return (string) preg_replace_callback(
            '/(<ul class="lp-blog-grid"[^>]*>).*?(<\/ul>)/is',
            fn (array $m): string => $m[1].$items.$m[2],
            $html,
            1,
        );
    }

    /**
     * Ganti harga di HTML prerender dengan harga terbaru dari database.
     *
     * Prerender adalah potret statis yang dibuat sekali lewat
     * scripts/prerender-landing.mjs, jadi angkanya membeku di sana. Tanpa
     * penggantian ini, crawler (dan tampilan sekejap sebelum Vue mengambil
     * alih) akan melihat harga lama meski admin sudah mengubahnya.
     *
     * Pola tidak ketemu -> HTML dikembalikan apa adanya, tidak pernah error.
     */
    private static function injectLivePrices(string $html): string
    {
        try {
            $pricing = \App\Support\LandingPricing::payload();
        } catch (\Throwable) {
            return $html;
        }

        $replacements = [
            'pricing_amount_monthly' => $pricing['paid']['monthly_label'],
            'pricing_amount_yearly' => $pricing['paid']['yearly_label'],
        ];

        foreach ($replacements as $boxClass => $label) {
            $html = (string) preg_replace(
                '/(class="[^"]*'.preg_quote($boxClass, '/').'[^"]*"><div class="xb-item--price[^"]*">)[^<]*(<\/div>)/i',
                '${1}'.str_replace('$', '\$', e($label)).'${2}',
                $html,
                1,
            );
        }

        // Coretan "Hemat N Bulan Tahunan": ikut angka terbaru, atau dibuang
        // sama sekali bila berlangganan tahunan tidak lagi lebih murah.
        $saving = $pricing['yearly_saving_months'];

        if ($saving === null) {
            // Elemen coretan tidak punya <div> bersarang, jadi penutup pertama
            // sudah pasti miliknya sendiri.
            $html = (string) preg_replace('/<div class="xb-pricing-scribble">.*?<\/div>/is', '', $html, 1);
        } else {
            $html = (string) preg_replace(
                '/(<div class="xb-pricing-scribble">.*?<p class="text text-center">)\s*Hemat\s*\d+\s*Bulan/is',
                '${1}Hemat '.$saving.' Bulan',
                $html,
                1,
            );
        }

        return $html;
    }

    /**
     * Gambar untuk og:image (WhatsApp, Facebook, Telegram, dll.).
     *
     * @return array{url: string, mime: string, width: ?int, height: ?int}
     */
    public static function openGraphImage(): array
    {
        $candidates = [
            // Gambar pratinjau sosial 1200x630 (rasio standar og:image / twitter summary_large_image).
            ['path' => public_path('og-share.jpg'), 'asset' => 'og-share.jpg', 'mime' => 'image/jpeg'],
            ['path' => public_path('og-share.png'), 'asset' => 'og-share.png', 'mime' => 'image/png'],
            ['path' => public_path('logo.png'), 'asset' => 'logo.png', 'mime' => 'image/png'],
            ['path' => public_path('maskot.png'), 'asset' => 'maskot.png', 'mime' => 'image/png'],
            ['path' => public_path('maskot.jpg'), 'asset' => 'maskot.jpg', 'mime' => 'image/jpeg'],
            ['path' => public_path('maskot.jpeg'), 'asset' => 'maskot.jpeg', 'mime' => 'image/jpeg'],
            ['path' => public_path('maskot.webp'), 'asset' => 'maskot.webp', 'mime' => 'image/webp'],
        ];

        foreach ($candidates as $c) {
            if (! is_file($c['path'])) {
                continue;
            }

            $url = asset($c['asset']).'?v='.filemtime($c['path']);
            $dims = @getimagesize($c['path']);
            $width = is_array($dims) ? (int) $dims[0] : null;
            $height = is_array($dims) ? (int) $dims[1] : null;

            return [
                'url' => $url,
                'mime' => $c['mime'],
                'width' => $width > 0 ? $width : null,
                'height' => $height > 0 ? $height : null,
            ];
        }

        $maskotFallback = public_path('maskot.webp');

        return [
            'url' => asset('maskot.webp').(is_file($maskotFallback) ? '?v='.filemtime($maskotFallback) : ''),
            'mime' => 'image/webp',
            'width' => null,
            'height' => null,
        ];
    }

    /**
     * Meta + JSON-LD untuk halaman landing publik (HTML awal, tanpa Inertia Head).
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>|null
     */
    public static function serverSeoForPage(string $component, array $props): ?array
    {
        $ogResolved = self::openGraphImage();
        $ogImage = $props['ogImageUrl'] ?? $ogResolved['url'];
        $ogImageType = $props['ogImageType'] ?? $ogResolved['mime'];
        $ogImageWidth = $props['ogImageWidth'] ?? $ogResolved['width'];
        $ogImageHeight = $props['ogImageHeight'] ?? $ogResolved['height'];

        return match ($component) {
            'Landing/Index' => self::homeServerSeo(
                $props['canonicalUrl'] ?? url('/'),
                $ogImage,
                $ogImageType,
                $ogImageWidth,
                $ogImageHeight,
            ),
            'Landing/Panduan' => self::panduanServerSeo(
                $props['canonicalUrl'] ?? url('/panduan'),
                $ogImage,
                $ogImageType,
                $ogImageWidth,
                $ogImageHeight,
            ),
            'Landing/Tutorial' => self::tutorialServerSeo(
                $props['canonicalUrl'] ?? url('/tutorial'),
                $ogImage,
                $ogImageType,
                $ogImageWidth,
                $ogImageHeight,
            ),
            'Landing/Privacy' => self::privacyServerSeo(
                $props['canonicalUrl'] ?? url('/privacy'),
                $ogImage,
                $ogImageType,
                $ogImageWidth,
                $ogImageHeight,
            ),
            'Landing/Terms' => self::policyServerSeo(
                $props['canonicalUrl'] ?? url('/terms'),
                'Syarat & Ketentuan — '.self::SITE_NAME,
                'Syarat dan ketentuan penggunaan Kasir UMKM by MaccaPOS: akun, paket langganan, pembayaran, batasan layanan, dan tanggung jawab pengguna.',
                'Syarat & Ketentuan',
                $ogImage,
                $ogImageType,
                $ogImageWidth,
                $ogImageHeight,
            ),
            'Landing/RefundPolicy' => self::policyServerSeo(
                $props['canonicalUrl'] ?? url('/refund'),
                'Kebijakan Refund — '.self::SITE_NAME,
                'Kebijakan pengembalian dana Kasir UMKM by MaccaPOS: syarat refund paket berbayar, cara mengajukan, dan lama proses pengembalian dana.',
                'Kebijakan Refund',
                $ogImage,
                $ogImageType,
                $ogImageWidth,
                $ogImageHeight,
            ),
            'Affiliate/Landing' => [
                ...self::policyServerSeo(
                    url('/afiliasi'),
                    'Program Afiliasi Aplikasi Kasir — '.self::SITE_NAME,
                    'Program afiliasi Kasir UMKM: daftar gratis, bagikan link Anda, dan dapatkan komisi dari setiap toko yang berlangganan lewat link tersebut.',
                    'Program Afiliasi',
                    $ogImage,
                    $ogImageType,
                    $ogImageWidth,
                    $ogImageHeight,
                ),
                'og_type' => 'website',
            ],
            default => null,
        };
    }

    /**
     * Meta halaman kebijakan (Syarat & Ketentuan, Refund).
     *
     * @return array<string, mixed>
     */
    private static function policyServerSeo(
        string $canonical,
        string $title,
        string $description,
        string $about,
        string $ogImage,
        string $ogImageType,
        ?int $ogImageWidth,
        ?int $ogImageHeight,
    ): array {
        $siteRoot = rtrim(url('/'), '/');

        return [
            'title' => $title,
            'description' => $description,
            'canonical' => $canonical,
            'og_image' => $ogImage,
            'og_image_type' => $ogImageType,
            'og_image_width' => $ogImageWidth,
            'og_image_height' => $ogImageHeight,
            'og_type' => 'article',
            'json_ld' => self::encodeJsonLd([
                '@context' => 'https://schema.org',
                '@type' => 'WebPage',
                'name' => $title,
                'description' => $description,
                'url' => $canonical,
                'inLanguage' => 'id-ID',
                'about' => ['@type' => 'Thing', 'name' => $about],
                'isPartOf' => ['@type' => 'WebSite', 'name' => self::SITE_NAME, 'url' => $siteRoot],
                'publisher' => self::organizationNode($siteRoot.'/#organization', $siteRoot, self::logoUrl()),
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function homeServerSeo(
        string $canonical,
        string $ogImage,
        string $ogImageType,
        ?int $ogImageWidth,
        ?int $ogImageHeight,
    ): array {
        $title = self::HOME_TITLE;
        $description = self::HOME_DESCRIPTION;

        return [
            'title' => $title,
            'description' => $description,
            'canonical' => $canonical,
            'og_image' => $ogImage,
            'og_image_type' => $ogImageType,
            'og_image_width' => $ogImageWidth,
            'og_image_height' => $ogImageHeight,
            'og_type' => 'website',
            'json_ld' => self::encodeJsonLd(self::homeJsonLd($canonical, $ogImage, $description)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function panduanServerSeo(
        string $canonical,
        string $ogImage,
        string $ogImageType,
        ?int $ogImageWidth,
        ?int $ogImageHeight,
    ): array {
        $title = 'Panduan pengguna — '.self::SITE_NAME;
        $description = 'Panduan fitur Kasir UMKM by MaccaPOS: POS, stok, laporan, langganan, peran pengguna, dan multi-outlet.';

        return [
            'title' => $title,
            'description' => $description,
            'canonical' => $canonical,
            'og_image' => $ogImage,
            'og_image_type' => $ogImageType,
            'og_image_width' => $ogImageWidth,
            'og_image_height' => $ogImageHeight,
            'og_type' => 'article',
            'json_ld' => self::encodeJsonLd(self::panduanJsonLd($canonical, $ogImage, $title, $description)),
        ];
    }

    public const TUTORIAL_TITLE = 'Video Tutorial Aplikasi Kasir — Kasir UMKM by MaccaPOS';

    public const TUTORIAL_DESCRIPTION = 'Kumpulan video tutorial Kasir UMKM by MaccaPOS per modul: pengaturan toko, jualan di kasir, pelanggan, stok & pembelian, multi outlet, dan laporan.';

    /**
     * Google menolak uploadDate yang hanya tanggal: wajib ISO 8601 lengkap
     * dengan jam dan zona waktu. Tanggal tanpa jam dianggap 00:00 WIB.
     */
    private static function isoDatetimeWib(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('Asia/Jakarta')))->format(DATE_ATOM);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Meta halaman /tutorial + JSON-LD daftar video (ItemList berisi VideoObject).
     *
     * @return array<string, mixed>
     */
    private static function tutorialServerSeo(
        string $canonical,
        string $ogImage,
        string $ogImageType,
        ?int $ogImageWidth,
        ?int $ogImageHeight,
    ): array {
        $siteRoot = rtrim(url('/'), '/');
        $items = [];
        $pos = 1;
        foreach (TutorialVideos::payload()['playlist'] as $playlist) {
            foreach ($playlist['video'] ?? [] as $video) {
                $items[] = [
                    '@type' => 'ListItem',
                    'position' => $pos++,
                    'item' => array_filter([
                        '@type' => 'VideoObject',
                        'name' => $video['judul'].' | Tutorial Kasir UMKM',
                        'description' => $video['ringkas'],
                        'thumbnailUrl' => 'https://i.ytimg.com/vi/'.$video['yt'].'/hqdefault.jpg',
                        'uploadDate' => self::isoDatetimeWib($video['diupload'] ?? null),
                        'embedUrl' => 'https://www.youtube-nocookie.com/embed/'.$video['yt'],
                        'contentUrl' => 'https://www.youtube.com/watch?v='.$video['yt'],
                        'inLanguage' => 'id-ID',
                    ]),
                ];
            }
        }

        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            'name' => self::TUTORIAL_TITLE,
            'description' => self::TUTORIAL_DESCRIPTION,
            'url' => $canonical,
            'inLanguage' => 'id-ID',
            'isPartOf' => ['@type' => 'WebSite', 'name' => self::SITE_NAME, 'url' => $siteRoot],
            'publisher' => self::organizationNode($siteRoot.'/#organization', $siteRoot, self::logoUrl()),
            'mainEntity' => ['@type' => 'ItemList', 'numberOfItems' => count($items), 'itemListElement' => $items],
        ];

        return [
            'title' => self::TUTORIAL_TITLE,
            'description' => self::TUTORIAL_DESCRIPTION,
            'canonical' => $canonical,
            'og_image' => $ogImage,
            'og_image_type' => $ogImageType,
            'og_image_width' => $ogImageWidth,
            'og_image_height' => $ogImageHeight,
            'og_type' => 'website',
            'json_ld' => self::encodeJsonLd($jsonLd),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function privacyServerSeo(
        string $canonical,
        string $ogImage,
        string $ogImageType,
        ?int $ogImageWidth,
        ?int $ogImageHeight,
    ): array {
        $title = 'Kebijakan Privasi — '.self::SITE_NAME;
        $description = 'Kebijakan privasi Kasir UMKM by MaccaPOS: data yang dikumpulkan, penggunaan, keamanan, dan hak pengguna.';

        return [
            'title' => $title,
            'description' => $description,
            'canonical' => $canonical,
            'og_image' => $ogImage,
            'og_image_type' => $ogImageType,
            'og_image_width' => $ogImageWidth,
            'og_image_height' => $ogImageHeight,
            'og_type' => 'article',
            'json_ld' => self::encodeJsonLd(self::privacyJsonLd($canonical, $title, $description)),
        ];
    }

    /**
     * JSON-LD beranda: WebSite + Organization + WebApplication (bukan Event).
     *
     * @return array<string, mixed>
     */
    private static function homeJsonLd(string $canonical, string $ogImage, string $description): array
    {
        $siteRoot = rtrim(url('/'), '/');
        $orgId = $siteRoot.'/#organization';
        $websiteId = $siteRoot.'/#website';
        $appId = $siteRoot.'/#software';

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                self::organizationNode($orgId, $siteRoot, self::logoUrl()),
                [
                    '@type' => 'WebSite',
                    '@id' => $websiteId,
                    'name' => self::SITE_NAME,
                    'url' => $siteRoot,
                    'description' => $description,
                    'inLanguage' => 'id-ID',
                    'publisher' => ['@id' => $orgId],
                ],
                [
                    '@type' => ['SoftwareApplication', 'WebApplication'],
                    '@id' => $appId,
                    'name' => self::SITE_NAME,
                    'applicationCategory' => 'BusinessApplication',
                    'operatingSystem' => 'Web browser',
                    'browserRequirements' => 'Requires JavaScript. Requires HTML5.',
                    'description' => $description,
                    'url' => $siteRoot,
                    'image' => $ogImage,
                    'inLanguage' => 'id-ID',
                    'provider' => ['@id' => $orgId],
                    'offers' => [
                        [
                            '@type' => 'Offer',
                            'name' => 'Paket Starter',
                            'price' => '0',
                            'priceCurrency' => 'IDR',
                            'url' => url('/register'),
                            'availability' => 'https://schema.org/InStock',
                            'description' => 'Gratis selamanya untuk coba dan toko kecil.',
                        ],
                        [
                            '@type' => 'Offer',
                            'name' => 'Paket GrowUp',
                            'price' => '99000',
                            'priceCurrency' => 'IDR',
                            'url' => url('/register'),
                            'availability' => 'https://schema.org/InStock',
                            'description' => 'Langganan bulanan untuk operasional penuh, laporan mendalam, dan multi-outlet.',
                        ],
                    ],
                ],
                self::faqPageNode($siteRoot),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function panduanJsonLd(
        string $canonical,
        string $ogImage,
        string $title,
        string $description,
    ): array {
        $siteRoot = rtrim(url('/'), '/');

        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            'name' => $title,
            'description' => $description,
            'url' => $canonical,
            'inLanguage' => 'id-ID',
            'isPartOf' => [
                '@type' => 'WebSite',
                'name' => self::SITE_NAME,
                'url' => $siteRoot,
            ],
            'publisher' => self::organizationNode($siteRoot.'/#organization', $siteRoot, self::logoUrl()),
            'primaryImageOfPage' => [
                '@type' => 'ImageObject',
                'url' => $ogImage,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function privacyJsonLd(string $canonical, string $title, string $description): array
    {
        $siteRoot = rtrim(url('/'), '/');
        $ogImage = self::openGraphImage()['url'];

        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            'name' => $title,
            'description' => $description,
            'url' => $canonical,
            'inLanguage' => 'id-ID',
            'lastReviewed' => '2026-03-25',
            'about' => [
                '@type' => 'Thing',
                'name' => 'Kebijakan Privasi',
            ],
            'isPartOf' => [
                '@type' => 'WebSite',
                'name' => self::SITE_NAME,
                'url' => $siteRoot,
            ],
            'publisher' => self::organizationNode($siteRoot.'/#organization', $siteRoot, self::logoUrl()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    /** Logo persegi untuk data terstruktur Organization (Google: min. 112x112). */
    private static function logoUrl(): string
    {
        $path = public_path('logo.png');

        return asset('logo.png').(is_file($path) ? '?v='.filemtime($path) : '');
    }

    private static function organizationNode(string $id, string $siteRoot, string $logoUrl): array
    {
        return [
            '@type' => 'Organization',
            '@id' => $id,
            'name' => self::SITE_NAME,
            'url' => $siteRoot,
            'logo' => [
                '@type' => 'ImageObject',
                'url' => $logoUrl,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function faqPageNode(string $siteRoot): array
    {
        $mainEntity = [];

        foreach (self::faqItems() as $item) {
            $mainEntity[] = [
                '@type' => 'Question',
                'name' => $item['question'],
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text' => $item['answer'],
                ],
            ];
        }

        return [
            '@type' => 'FAQPage',
            '@id' => $siteRoot.'/#faq',
            'mainEntity' => $mainEntity,
        ];
    }

    /**
     * Sinkron dengan resources/js/components/landing/LandingFaq.vue
     *
     * @return list<array{question: string, answer: string}>
     */
    private static function faqItems(): array
    {
        return [
            [
                'question' => 'Apakah Kasir UMKM by MaccaPOS benar-benar gratis?',
                'answer' => 'Ya. Paket Starter gratis selamanya dengan transaksi tanpa batas, untuk 1 outlet dengan hingga 30 produk dan 50 pelanggan. Fitur lanjutan seperti shift kasir, pembelian, diskon, dan multi-outlet tersedia di paket GrowUp seharga Rp99 ribu per bulan.',
            ],
            [
                'question' => 'Bisa dipakai di HP Android, tablet, atau laptop?',
                'answer' => 'Bisa. Kasir UMKM by MaccaPOS berjalan di browser HP, tablet, maupun laptop, dan tersedia juga aplikasi Android di Google Play. Data tersinkron otomatis di semua perangkat.',
            ],
            [
                'question' => 'Metode pembayaran apa saja yang bisa dicatat?',
                'answer' => 'Transaksi bisa dibayar tunai, QRIS, transfer bank, atau kombinasi beberapa metode sekaligus. Struk bisa dicetak ke printer thermal atau printer Bluetooth.',
            ],
            [
                'question' => 'Bisa dipakai beberapa kasir sekaligus?',
                'answer' => 'Ya. Beberapa pengguna dapat login pada waktu bersamaan di perangkat berbeda. Setiap transaksi tercatat dengan waktu dan identitas kasir, dan hak akses kasir, manajer, serta owner bisa dibedakan.',
            ],
            [
                'question' => 'Apakah mendukung varian produk dan stok?',
                'answer' => 'Ya. Varian produk (ukuran, warna, rasa) dan stok per SKU tersedia. Stok berkurang otomatis setiap ada penjualan, dan stok minus dapat diizinkan atau diblokir.',
            ],
            [
                'question' => 'Apakah data saya aman?',
                'answer' => 'Data Anda tersimpan di server dengan komunikasi terenkripsi (HTTPS), pembatasan akses per akun, dan backup rutin setiap hari.',
            ],
            [
                'question' => 'Bagaimana pindah dari pencatatan manual atau aplikasi lama?',
                'answer' => 'Produk dan stok bisa diimpor sekaligus dari file Excel. Tim kami juga siap membantu memindahkan data awal dari spreadsheet atau aplikasi lama.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function encodeJsonLd(array $data): string
    {
        return json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS,
        );
    }
}
