<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\StoreController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SuperAdminController;
use App\Support\LandingSeo;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/robots.txt', function () {
    return response()
        ->view('seo.robots', ['sitemapUrl' => url('/sitemap.xml')])
        ->header('Content-Type', 'text/plain; charset=UTF-8');
})->name('robots');

Route::get('/sitemap.xml', function () {
    // lastmod beranda = waktu konten landing terakhir di-prerender (berubah saat konten berubah).
    $homeSource = is_file(LandingSeo::landingPrerenderPath()) ? LandingSeo::landingPrerenderPath() : public_path('maskot.webp');
    $lastmodHome = is_file($homeSource) ? date('Y-m-d', filemtime($homeSource)) : null;

    $urls = [
        array_filter([
            'loc' => url('/'),
            'changefreq' => 'weekly',
            'priority' => '1.0',
            'lastmod' => $lastmodHome,
        ]),
        [
            'loc' => url('/panduan'),
            'changefreq' => 'monthly',
            'priority' => '0.7',
        ],
        array_filter([
            'loc' => url('/tutorial'),
            'changefreq' => 'weekly',
            'priority' => '0.8',
            'lastmod' => \App\Support\TutorialVideos::lastUpdated(),
        ]),
        [
            'loc' => url('/afiliasi'),
            'changefreq' => 'monthly',
            'priority' => '0.6',
        ],
        [
            'loc' => url('/privacy'),
            'changefreq' => 'monthly',
            'priority' => '0.5',
        ],
        [
            'loc' => url('/refund'),
            'changefreq' => 'monthly',
            'priority' => '0.5',
        ],
        [
            'loc' => url('/terms'),
            'changefreq' => 'monthly',
            'priority' => '0.5',
        ],
    ];

    // Halaman hub perbandingan (lastmod = tanggal data kompetitor terbaru).
    $urls[] = [
        'loc' => url('/aplikasi-kasir-terbaik'),
        'changefreq' => 'monthly',
        'priority' => '0.9',
        'lastmod' => max(array_map(fn (array $k) => $k['checked_at'], \App\Support\Kompetitor::all())),
    ];

    // Halaman alternatif kompetitor (lastmod = tanggal data kompetitor terakhir dicek).
    foreach (\App\Support\Kompetitor::all() as $kompetitor) {
        $urls[] = [
            'loc' => url('/'.$kompetitor['slug']),
            'changefreq' => 'monthly',
            'priority' => '0.8',
            'lastmod' => $kompetitor['checked_at'],
        ];
    }

    // Halaman per jenis usaha (lastmod = file konten terakhir diubah).
    $jenisUsahaLastmod = date('Y-m-d', filemtime(app_path('Support/JenisUsaha.php')));
    foreach (\App\Support\JenisUsaha::slugs() as $slug) {
        $urls[] = [
            'loc' => url('/'.$slug),
            'changefreq' => 'monthly',
            'priority' => '0.9',
            'lastmod' => $jenisUsahaLastmod,
        ];
    }

    // Halaman per fitur (lastmod = file konten terakhir diubah).
    $halamanFiturLastmod = date('Y-m-d', filemtime(app_path('Support/HalamanFitur.php')));
    foreach (\App\Support\HalamanFitur::slugs() as $slug) {
        $urls[] = [
            'loc' => url('/'.$slug),
            'changefreq' => 'monthly',
            'priority' => '0.9',
            'lastmod' => $halamanFiturLastmod,
        ];
    }

    // Halaman per kota + indeksnya (lastmod = file konten terakhir diubah).
    $kotaLastmod = date('Y-m-d', filemtime(app_path('Support/KotaLayanan.php')));
    $urls[] = [
        'loc' => url('/'.\App\Support\KotaLayanan::INDEX_PATH),
        'changefreq' => 'monthly',
        'priority' => '0.8',
        'lastmod' => $kotaLastmod,
    ];
    foreach (\App\Support\KotaLayanan::slugs() as $slug) {
        $urls[] = [
            'loc' => url('/'.$slug),
            'changefreq' => 'monthly',
            'priority' => '0.8',
            'lastmod' => $kotaLastmod,
        ];
    }

    // Blog: indeks + semua artikel terbit (lastmod dari updated_at).
    $articles = \App\Models\Article::query()
        ->published()
        ->orderByDesc('published_at')
        ->get(['slug', 'updated_at', 'is_pillar']);

    if ($articles->isNotEmpty()) {
        $urls[] = [
            'loc' => url('/blog'),
            'changefreq' => 'daily',
            'priority' => '0.8',
            'lastmod' => $articles->max('updated_at')?->format('Y-m-d'),
        ];

        foreach ($articles as $article) {
            $urls[] = array_filter([
                'loc' => url('/blog/'.$article->slug),
                'changefreq' => 'monthly',
                'priority' => $article->is_pillar ? '0.8' : '0.6',
                'lastmod' => $article->updated_at?->format('Y-m-d'),
            ]);
        }
    }

    return response()
        ->view('seo.sitemap', ['urls' => $urls])
        ->header('Content-Type', 'application/xml; charset=UTF-8');
})->name('sitemap');

// ── Blog publik (SEO) — Blade murni agar crawler dapat HTML lengkap ──
Route::get('/blog', [App\Http\Controllers\BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/{slug}', [App\Http\Controllers\BlogController::class, 'show'])->name('blog.show');

// ── Landing page iklan Meta — Blade murni, tidak diindeks, satu tujuan: form penyaring ──
Route::get('/mulai', [App\Http\Controllers\AdLandingController::class, 'show'])->name('ads.landing');
Route::post('/mulai', [App\Http\Controllers\AdLandingController::class, 'store'])->middleware('throttle:8,1')->name('ads.lead.store');
Route::get('/mulai/terima-kasih', [App\Http\Controllers\AdLandingController::class, 'thanks'])->name('ads.thanks');

// ── Halaman per jenis usaha (SEO): /aplikasi-kasir-cafe, /aplikasi-kasir-laundry, dst. ──
foreach (\App\Support\JenisUsaha::slugs() as $jenisUsahaSlug) {
    Route::get('/'.$jenisUsahaSlug, [App\Http\Controllers\JenisUsahaController::class, 'show'])
        ->name('jenis-usaha.'.$jenisUsahaSlug);
}

// ── Halaman per fitur (SEO): /aplikasi-stok-barang, dst. Bentuk data & view sama dengan jenis usaha. ──
foreach (\App\Support\HalamanFitur::slugs() as $halamanFiturSlug) {
    Route::get('/'.$halamanFiturSlug, [App\Http\Controllers\JenisUsahaController::class, 'show'])
        ->name('fitur.'.$halamanFiturSlug);
}

// ── Halaman per kota (SEO lokal): /aplikasi-kasir/kota (indeks), /aplikasi-kasir-makassar, dst. ──
Route::get('/'.\App\Support\KotaLayanan::INDEX_PATH, [App\Http\Controllers\KotaController::class, 'index'])
    ->name('kota.index');
foreach (\App\Support\KotaLayanan::all() as $kotaPage) {
    Route::get('/'.$kotaPage['slug'], [App\Http\Controllers\KotaController::class, 'show'])
        ->name('kota.'.$kotaPage['key']);
}

// ── Halaman hub perbandingan semua aplikasi kasir (SEO) ──
Route::get('/aplikasi-kasir-terbaik', [App\Http\Controllers\AlternatifController::class, 'terbaik'])
    ->name('aplikasi-kasir-terbaik');

// ── Halaman alternatif kompetitor (SEO): /alternatif-loyverse, /alternatif-moka-pos, /alternatif-pawoon ──
foreach (\App\Support\Kompetitor::all() as $kompetitorPage) {
    Route::get('/'.$kompetitorPage['slug'], [App\Http\Controllers\AlternatifController::class, 'show'])
        ->defaults('kompetitor', $kompetitorPage['key'])
        ->name('alternatif.'.$kompetitorPage['key']);
}

// ── Program afiliasi ──
// Link pendek afiliator: catat klik, ingat afiliator (cookie), lalu ke beranda.
Route::get('/r/{code}', App\Http\Controllers\Affiliate\AffiliateLinkController::class)
    ->where('code', '[A-Za-z0-9]{3,20}')
    ->middleware('throttle:60,1')
    ->name('affiliate.link');

Route::prefix('afiliasi')->name('affiliate.')->group(function () {
    Route::get('/', [App\Http\Controllers\Affiliate\AffiliateProgramController::class, 'landing'])->name('landing');

    Route::middleware('guest')->group(function () {
        Route::get('/daftar', [App\Http\Controllers\Affiliate\AffiliateProgramController::class, 'showRegister'])->name('register');
        Route::post('/daftar', [App\Http\Controllers\Affiliate\AffiliateProgramController::class, 'register'])
            ->middleware('throttle:6,1')
            ->name('register.store');
    });

    Route::middleware('auth')->group(function () {
        Route::post('/gabung', [App\Http\Controllers\Affiliate\AffiliateProgramController::class, 'join'])->name('join');

        Route::middleware('affiliate')->group(function () {
            Route::get('/dashboard', [App\Http\Controllers\Affiliate\AffiliateDashboardController::class, 'index'])->name('dashboard');
            Route::put('/rekening', [App\Http\Controllers\Affiliate\AffiliateDashboardController::class, 'updatePayout'])->name('payout.update');
            Route::post('/pencairan', [App\Http\Controllers\Affiliate\AffiliateDashboardController::class, 'requestPayout'])
                ->middleware('throttle:6,1')
                ->name('payout.request');
            Route::post('/tukar-langganan', [App\Http\Controllers\Affiliate\AffiliateDashboardController::class, 'redeem'])
                ->middleware('throttle:6,1')
                ->name('redeem');
            Route::post('/notifikasi/baca', [App\Http\Controllers\Affiliate\AffiliateDashboardController::class, 'readNotifications'])->name('notifications.read');
        });
    });
});

// Server yang meneruskan path apa adanya (mis. Herd lokal) melihat "/index.php" sebagai path.
Route::get('/index.php', fn () => redirect('/', 301));

Route::get('/', function (\Illuminate\Http\Request $request) {
    // /index.php menampilkan beranda yang sama: alihkan permanen agar hanya satu URL yang diindeks.
    if (str_starts_with($request->getRequestUri(), '/index.php')) {
        return redirect('/', 301);
    }

    if (auth()->check()) {
        if (auth()->user()?->isSuperAdmin()) {
            return redirect()->route('superadmin.dashboard');
        }

        return redirect()->route('dashboard');
    }

    app()->setLocale('id');

    $og = LandingSeo::openGraphImage();

    return Inertia::render('Landing/Index', [
        'maskotUrl' => LandingSeo::maskotAssetUrl(),
        'landingAssetVersion' => LandingSeo::landingAssetVersion(),
        'landingOptimized' => LandingSeo::landingOptimized(),
        'canonicalUrl' => url('/'),
        'ogImageUrl' => $og['url'],
        'ogImageType' => $og['mime'],
        'ogImageWidth' => $og['width'],
        'ogImageHeight' => $og['height'],
        // Harga paket diambil langsung dari pengaturan Super Admin.
        'pricing' => \App\Support\LandingPricing::payload(),
        // Tautan beranda -> artikel blog (SEO: artikel ditemukan lewat tautan, bukan hanya sitemap).
        'latestArticles' => LandingSeo::latestArticles(),
    ]);
})->name('home');

Route::get('/panduan', function () {
    app()->setLocale('id');

    $og = LandingSeo::openGraphImage();

    return Inertia::render('Landing/Panduan', [
        'maskotUrl' => LandingSeo::maskotAssetUrl(),
        'canonicalUrl' => url('/panduan'),
        'ogImageUrl' => $og['url'],
        'ogImageType' => $og['mime'],
        'ogImageWidth' => $og['width'],
        'ogImageHeight' => $og['height'],
    ]);
})->name('panduan');

Route::get('/tutorial', function () {
    app()->setLocale('id');

    $og = LandingSeo::openGraphImage();

    return Inertia::render('Landing/Tutorial', [
        'maskotUrl' => LandingSeo::maskotAssetUrl(),
        'canonicalUrl' => url('/tutorial'),
        'ogImageUrl' => $og['url'],
        'ogImageType' => $og['mime'],
        'ogImageWidth' => $og['width'],
        'ogImageHeight' => $og['height'],
        'tutorial' => \App\Support\TutorialVideos::payload(),
    ]);
})->name('tutorial');

Route::get('/privacy', function () {
    app()->setLocale('id');

    $og = LandingSeo::openGraphImage();

    return Inertia::render('Landing/Privacy', [
        'maskotUrl' => LandingSeo::maskotAssetUrl(),
        'canonicalUrl' => url('/privacy'),
        'ogImageUrl' => $og['url'],
        'ogImageType' => $og['mime'],
        'ogImageWidth' => $og['width'],
        'ogImageHeight' => $og['height'],
    ]);
})->name('privacy');

Route::get('/refund', function () {
    app()->setLocale('id');

    $og = LandingSeo::openGraphImage();

    return Inertia::render('Landing/RefundPolicy', [
        'maskotUrl' => LandingSeo::maskotAssetUrl(),
        'canonicalUrl' => url('/refund'),
        'ogImageUrl' => $og['url'],
        'ogImageType' => $og['mime'],
        'ogImageWidth' => $og['width'],
        'ogImageHeight' => $og['height'],
    ]);
})->name('refund');

Route::get('/terms', function () {
    app()->setLocale('id');

    $og = LandingSeo::openGraphImage();

    return Inertia::render('Landing/Terms', [
        'maskotUrl' => LandingSeo::maskotAssetUrl(),
        'canonicalUrl' => url('/terms'),
        'ogImageUrl' => $og['url'],
        'ogImageType' => $og['mime'],
        'ogImageWidth' => $og['width'],
        'ogImageHeight' => $og['height'],
    ]);
})->name('terms');

Route::get('dashboard', DashboardController::class)
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::get('payment', function () {
    $user = auth()->user();
    $store = $user->store;

    if (! $store) {
        return redirect()->route('dashboard');
    }

    return Inertia::render('Payment', [
        'storeName' => $store->name,
    ]);
})->middleware(['auth', 'verified', 'role.billing'])->name('payment');

Route::post('payment/process', [App\Http\Controllers\PaymentController::class, 'processPayment'])->middleware(['auth', 'verified', 'role.billing'])->name('payment.process');
Route::get('payment/plans', [App\Http\Controllers\PaymentController::class, 'getPlans'])->middleware(['auth', 'verified', 'role.billing'])->name('payment.plans');

// Pesan trial Pro di dashboard: tandai sudah dibaca (hanya pemilik/admin toko yang aktif).
Route::post('trial-notifications/{notification}/read', function (App\Models\TrialNotification $notification) {
    abort_unless($notification->store_id === request()->user()->store_id, 403);
    $notification->update(['read_at' => now()]);

    return back();
})->middleware(['auth', 'verified', 'role.billing'])->name('trial-notifications.read');

// Subscription Routes (User-facing) — hanya pemilik/admin toko (lihat EnsureBillingAccess).
Route::middleware(['auth', 'verified', 'role.billing'])->prefix('subscription')->name('subscription.')->group(function () {
    Route::get('/', [SubscriptionController::class, 'index'])->name('index');
    Route::get('/checkout/{plan}', [SubscriptionController::class, 'checkout'])->name('checkout');
    Route::get('/checkout-outlet', [SubscriptionController::class, 'checkoutOutlet'])->name('checkout-outlet');
    Route::get('/checkout-attendance-payroll', [SubscriptionController::class, 'checkoutAttendancePayroll'])->name('checkout-attendance-payroll');
    Route::post('/apply-voucher', [SubscriptionController::class, 'applyVoucher'])->name('apply-voucher');
    Route::post('/pay', [SubscriptionController::class, 'submitPayment'])->name('pay');
    Route::post('/pay-outlet', [SubscriptionController::class, 'submitPaymentOutlet'])->name('pay-outlet');
    Route::post('/buy-outlet-addon', [SubscriptionController::class, 'submitOutletAddOn'])->name('buy-outlet-addon');
    Route::post('/buy-attendance-payroll', [SubscriptionController::class, 'submitAttendancePayroll'])->name('buy-attendance-payroll');
    Route::get('/checkout-central-kitchen', [SubscriptionController::class, 'checkoutCentralKitchen'])->name('checkout-central-kitchen');
    Route::post('/buy-central-kitchen', [SubscriptionController::class, 'submitCentralKitchen'])->name('buy-central-kitchen');
    Route::post('/upload-proof/{payment}', [SubscriptionController::class, 'uploadProof'])->name('upload-proof');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('stores/switch', [App\Http\Controllers\StoreAccessController::class, 'switch'])->name('stores.switch');
    Route::post('stores/{store}/members', [App\Http\Controllers\StoreAccessController::class, 'attachMember'])
        ->middleware(['store.active', 'role.store_admin'])
        ->name('stores.members.attach');
    Route::post('stores/{store}/members/create', [App\Http\Controllers\StoreAccessController::class, 'createMember'])
        ->middleware(['store.active', 'role.store_admin'])
        ->name('stores.members.create');
    Route::patch('stores/{store}/members/{user}', [App\Http\Controllers\StoreAccessController::class, 'updateMember'])
        ->middleware(['store.active', 'role.store_admin'])
        ->name('stores.members.update');
    Route::delete('stores/{store}/members/{user}', [App\Http\Controllers\StoreAccessController::class, 'removeMember'])
        ->middleware(['store.active', 'role.store_admin'])
        ->name('stores.members.destroy');
    Route::resource('stores', StoreController::class);

    // Tim & Akses
    Route::get('manage-staff', [StoreController::class, 'manageStaff'])
        ->middleware(['store.active', 'role.store_admin'])
        ->name('manage-staff');

    // Hak Akses Menu (per role)
    Route::get('menu-permissions', [App\Http\Controllers\StoreAccessController::class, 'menuPermissions'])
        ->middleware(['store.active', 'role.store_admin'])
        ->name('menu-permissions.index');
    Route::post('menu-permissions', [App\Http\Controllers\StoreAccessController::class, 'updateMenuPermissions'])
        ->middleware(['store.active', 'role.store_admin'])
        ->name('menu-permissions.update');

    // Kelola Produk — salin produk dari Gudang Pusat ke outlet
    Route::get('manage-products', [StoreController::class, 'manageProducts'])
        ->middleware(['store.active', 'role.store_admin'])
        ->name('manage-products');
    Route::post('manage-products/copy', [StoreController::class, 'copyProductsToOutlets'])
        ->middleware(['store.active', 'role.store_admin'])
        ->name('manage-products.copy');
    Route::post('manage-products/preview', [StoreController::class, 'previewCopyToOutlets'])
        ->middleware(['store.active', 'role.store_admin'])
        ->name('manage-products.preview');
    Route::get('products/catalog', [App\Http\Controllers\ProductCatalogController::class, 'index'])
        ->middleware(['store.active'])
        ->name('products.catalog');

    // Ekspor & impor produk — didaftarkan sebelum resource agar tidak tertangkap products/{product}
    Route::middleware(['store.active', 'role.inventory'])->group(function () {
        Route::get('products/export', [App\Http\Controllers\ProductController::class, 'exportExcel'])
            ->name('products.export');
        Route::get('products/export/with-components', [App\Http\Controllers\ProductController::class, 'exportWithComponents'])
            ->name('products.export.with-components');
        Route::get('products/import/template', [App\Http\Controllers\ProductController::class, 'importTemplate'])
            ->name('products.import.template');
        Route::post('products/import', [App\Http\Controllers\ProductController::class, 'importStore'])
            ->name('products.import');
        Route::post('products/bulk-delete', [App\Http\Controllers\ProductController::class, 'bulkDestroy'])
            ->name('products.bulk-delete');
        Route::post('products/bulk-update', [App\Http\Controllers\ProductController::class, 'bulkUpdate'])
            ->name('products.bulk-update');
        Route::patch('products/{product}/active', [App\Http\Controllers\ProductController::class, 'toggleActive'])
            ->name('products.toggle-active');
        Route::post('products/sample-services', [App\Http\Controllers\ProductController::class, 'sampleServices'])
            ->name('products.sample-services');
        Route::post('products/sample-fish', [App\Http\Controllers\ProductController::class, 'sampleFish'])
            ->name('products.sample-fish');
    });

    Route::put('products/{product}/purchase-units', [App\Http\Controllers\ProductUnitController::class, 'update'])
        ->name('products.purchase-units.update')
        ->middleware(['store.active', 'role.inventory']);
    // Produk pertama untuk toko baru: produk cepat (nama + harga) dan produk contoh per jenis usaha.
    Route::post('products/quick', [App\Http\Controllers\FirstProductController::class, 'quick'])
        ->name('products.quick')
        ->middleware(['store.active', 'role.inventory']);
    Route::post('products/sample-starter', [App\Http\Controllers\FirstProductController::class, 'samples'])
        ->name('products.sample-starter')
        ->middleware(['store.active', 'role.inventory']);
    Route::resource('products', App\Http\Controllers\ProductController::class)->middleware(['store.active', 'role.inventory']);

    Route::post('product-batches/{product_batch}/destroy', [App\Http\Controllers\ProductBatchController::class, 'destroy'])
        ->name('product-batches.destroy')->middleware(['store.active', 'role.inventory']);
    Route::post('product-batches/{product_batch}/quarantine', [App\Http\Controllers\ProductBatchController::class, 'quarantine'])
        ->name('product-batches.quarantine')->middleware(['store.active', 'role.inventory']);
    Route::post('product-batches/{product_batch}/release', [App\Http\Controllers\ProductBatchController::class, 'release'])
        ->name('product-batches.release')->middleware(['store.active', 'role.inventory']);

    // Barcode lookup & scan-log
    Route::prefix('barcode')->name('barcode.')->middleware(['store.active'])->group(function () {
        Route::get('lookup', [App\Http\Controllers\BarcodeController::class, 'lookup'])->name('lookup');
        Route::post('scan-log', [App\Http\Controllers\BarcodeController::class, 'scanLog'])->name('scan-log');
    });

    Route::middleware(['store.active', 'role.inventory'])->group(function () {
        Route::get('product-categories', [\App\Http\Controllers\ProductCategoryController::class, 'productCategoriesIndex'])
            ->name('product-categories.index');
        Route::post('product-categories', [\App\Http\Controllers\ProductCategoryController::class, 'productCategoriesStore'])
            ->name('product-categories.store');
        Route::post('product-categories/reorder', [\App\Http\Controllers\ProductCategoryController::class, 'productCategoriesReorder'])
            ->name('product-categories.reorder');
        Route::post('product-categories/quick', [\App\Http\Controllers\ProductCategoryController::class, 'productCategoriesQuickStore'])
            ->name('product-categories.quick-store');
        Route::match(['put', 'patch'], 'product-categories/{product_category}', [\App\Http\Controllers\ProductCategoryController::class, 'productCategoriesUpdate'])
            ->name('product-categories.update');
        Route::delete('product-categories/{product_category}', [\App\Http\Controllers\ProductCategoryController::class, 'productCategoriesDestroy'])
            ->name('product-categories.destroy');

        // Grup pilihan tambahan (gula, topping, …). Nama route berawalan "products."
        // agar kasir dengan hak menu Produk ikut bisa mengaksesnya.
        Route::get('product-option-groups', [App\Http\Controllers\ModifierGroupController::class, 'index'])
            ->name('products.option-groups.index');
        Route::post('product-option-groups', [App\Http\Controllers\ModifierGroupController::class, 'store'])
            ->name('products.option-groups.store');
        Route::put('product-option-groups/{modifier_group}', [App\Http\Controllers\ModifierGroupController::class, 'update'])
            ->name('products.option-groups.update');
        Route::delete('product-option-groups/{modifier_group}', [App\Http\Controllers\ModifierGroupController::class, 'destroy'])
            ->name('products.option-groups.destroy');
    });
    // Cari/tambah cepat pelanggan dari layar kasir (POS): hanya peran yang boleh memakai POS.
    // Nama berawalan "pos." supaya peran yang diberi menu Kasir di Tim & Akses tetap lolos role.pos.
    Route::get('customers/search', [App\Http\Controllers\CustomerController::class, 'search'])
        ->name('pos.customers.search')
        ->middleware(['store.active', 'role.pos']);
    Route::post('customers/quick-store', [App\Http\Controllers\CustomerController::class, 'quickStore'])
        ->name('pos.customers.quick-store')
        ->middleware(['store.active', 'role.pos']);
    // Kartu Stempel Digital — kasir: cari kartu (QR/no. WA), lihat kartu, tukar hadiah.
    Route::middleware(['store.active', 'role.pos'])->prefix('pos/stamp-card')->name('pos.stamp-card.')->group(function () {
        Route::get('lookup', [App\Http\Controllers\StampCardController::class, 'lookup'])->name('lookup');
        Route::get('customers/{customer}', [App\Http\Controllers\StampCardController::class, 'card'])->name('card');
        Route::post('customers/{customer}/redeem', [App\Http\Controllers\StampCardController::class, 'redeem'])->name('redeem');
    });
    // Kartu Stempel Digital — pengelola (hak akses mengikuti menu Pelanggan).
    Route::middleware(['store.active', 'role.backoffice'])->prefix('stamp-card')->name('stamp-card.')->group(function () {
        Route::get('/', [App\Http\Controllers\StampCardController::class, 'index'])->name('index');
        Route::put('settings', [App\Http\Controllers\StampCardController::class, 'updateSettings'])->name('settings');
        Route::post('customers/{customer}/adjust', [App\Http\Controllers\StampCardController::class, 'adjust'])->name('adjust');
        Route::get('customers/{customer}/history', [App\Http\Controllers\StampCardController::class, 'history'])->name('history');
        Route::delete('customers/{customer}', [App\Http\Controllers\StampCardController::class, 'destroy'])->name('destroy');
    });
    // F9 Segmen pelanggan (sebelum resource agar tidak tertangkap customers/{customer})
    Route::get('customers/segments', [App\Http\Controllers\CustomerSegmentController::class, 'index'])
        ->name('customers.segments')->middleware(['store.active', 'role.backoffice']);
    Route::put('customers/segments/settings', [App\Http\Controllers\CustomerSegmentController::class, 'updateSettings'])
        ->name('customers.segments.settings')->middleware(['store.active', 'role.backoffice']);
    Route::resource('customers', App\Http\Controllers\CustomerController::class)->middleware(['store.active', 'role.backoffice']);

    // F8 Saran tambahan menu (upsell)
    Route::middleware(['store.active', 'role.backoffice'])->group(function () {
        Route::get('upsell-rules', [App\Http\Controllers\UpsellRuleController::class, 'index'])->name('upsell-rules.index');
        Route::post('upsell-rules', [App\Http\Controllers\UpsellRuleController::class, 'store'])->name('upsell-rules.store');
        Route::post('upsell-rules/settings', [App\Http\Controllers\UpsellRuleController::class, 'settings'])->name('upsell-rules.settings');
        Route::patch('upsell-rules/{upsellRule}', [App\Http\Controllers\UpsellRuleController::class, 'update'])->name('upsell-rules.update');
        Route::delete('upsell-rules/{upsellRule}', [App\Http\Controllers\UpsellRuleController::class, 'destroy'])->name('upsell-rules.destroy');
    });

    Route::resource('discounts', App\Http\Controllers\DiscountController::class)
        ->only(['index', 'store', 'update', 'destroy'])
        ->middleware(['store.active', 'role.backoffice']);

    // Beban Operasional
    Route::get('expenses', [App\Http\Controllers\OperationalExpenseController::class, 'index'])->name('expenses.index')->middleware(['store.active', 'role.backoffice']);
    Route::post('expenses', [App\Http\Controllers\OperationalExpenseController::class, 'store'])->name('expenses.store')->middleware(['store.active', 'role.backoffice']);
    Route::patch('expenses/{expense}', [App\Http\Controllers\OperationalExpenseController::class, 'update'])->name('expenses.update')->middleware(['store.active', 'role.backoffice']);
    Route::delete('expenses/{expense}', [App\Http\Controllers\OperationalExpenseController::class, 'destroy'])->name('expenses.destroy')->middleware(['store.active', 'role.backoffice']);

    // Log Aktivitas
    Route::get('activity-logs', [App\Http\Controllers\ActivityLogController::class, 'index'])->name('activity-logs.index')->middleware(['store.active']);

    // KPI Dashboard
    Route::get('kpi', [App\Http\Controllers\KPIController::class, 'index'])->name('kpi.index')->middleware(['store.active']);
    Route::post('kpi/settings', [App\Http\Controllers\KPIController::class, 'settings'])->name('kpi.settings')->middleware(['store.active', 'role.store_admin']);

    // Program Loyalitas & Poin (fitur paket GrowUp ke atas — dijaga middleware plan.advanced)
    Route::prefix('loyalty')->name('loyalty.')->middleware(['store.active', 'role.backoffice', 'plan.advanced'])->group(function () {
        Route::get('/', [App\Http\Controllers\LoyaltyController::class, 'index'])->name('index');
        Route::put('/settings', [App\Http\Controllers\LoyaltyController::class, 'updateSettings'])->name('settings.update');
        Route::post('/rewards', [App\Http\Controllers\LoyaltyController::class, 'storeReward'])->name('rewards.store');
        Route::match(['put', 'patch'], '/rewards/{reward}', [App\Http\Controllers\LoyaltyController::class, 'updateReward'])->name('rewards.update');
        Route::delete('/rewards/{reward}', [App\Http\Controllers\LoyaltyController::class, 'destroyReward'])->name('rewards.destroy');
        Route::patch('/rewards/{reward}/toggle', [App\Http\Controllers\LoyaltyController::class, 'toggleReward'])->name('rewards.toggle');
        Route::post('/redeem', [App\Http\Controllers\LoyaltyController::class, 'redeem'])->name('redeem');
        Route::post('/adjust', [App\Http\Controllers\LoyaltyController::class, 'adjust'])->name('adjust');
        Route::post('/promo', [App\Http\Controllers\LoyaltyController::class, 'broadcastPromo'])->name('promo');
        Route::get('/notifications', [App\Http\Controllers\LoyaltyController::class, 'notifications'])->name('notifications');
        Route::post('/notifications/read-all', [App\Http\Controllers\LoyaltyController::class, 'markAllNotificationsRead'])->name('notifications.read-all');
        Route::post('/notifications/{notification}/read', [App\Http\Controllers\LoyaltyController::class, 'markNotificationRead'])->name('notifications.read');
    });

    Route::get('stock-movements', [App\Http\Controllers\StockMovementController::class, 'index'])
        ->name('stock-movements.index')
        ->middleware(['store.active', 'role.inventory']);

    Route::post('stock-adjustments/{stock_adjustment}/approve', [App\Http\Controllers\StockAdjustmentController::class, 'approve'])
        ->name('stock-adjustments.approve')
        ->middleware(['store.active', 'role.stock_adjustment', 'plan.advanced']);
    Route::post('stock-adjustments/{stock_adjustment}/cancel', [App\Http\Controllers\StockAdjustmentController::class, 'cancel'])
        ->name('stock-adjustments.cancel')
        ->middleware(['store.active', 'role.stock_adjustment', 'plan.advanced']);
    Route::get('stock-repacks/create', [App\Http\Controllers\StockRepackController::class, 'create'])
        ->name('stock-repacks.create')
        ->middleware(['store.active', 'role.stock_adjustment', 'plan.advanced']);
    Route::post('stock-repacks', [App\Http\Controllers\StockRepackController::class, 'store'])
        ->name('stock-repacks.store')
        ->middleware(['store.active', 'role.stock_adjustment', 'plan.advanced']);
    Route::resource('stock-adjustments', App\Http\Controllers\StockAdjustmentController::class)
        ->only(['index', 'create', 'store', 'show'])
        ->middleware(['store.active', 'role.stock_adjustment', 'plan.advanced']);

    Route::post('stock-opnames/{stock_opname}/draft', [App\Http\Controllers\StockOpnameController::class, 'saveDraft'])
        ->name('stock-opnames.draft')
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);
    Route::post('stock-opnames/{stock_opname}/post', [App\Http\Controllers\StockOpnameController::class, 'post'])
        ->name('stock-opnames.post')
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);
    Route::post('stock-opnames/{stock_opname}/approve', [App\Http\Controllers\StockOpnameController::class, 'approve'])
        ->name('stock-opnames.approve')
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);
    Route::post('stock-opnames/{stock_opname}/cancel', [App\Http\Controllers\StockOpnameController::class, 'cancel'])
        ->name('stock-opnames.cancel')
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);
    Route::delete('stock-opnames/{stock_opname}', [App\Http\Controllers\StockOpnameController::class, 'destroy'])
        ->name('stock-opnames.destroy')
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);
    Route::get('stock-opnames/{stock_opname}/template', [App\Http\Controllers\StockOpnameController::class, 'template'])
        ->name('stock-opnames.template')
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);
    Route::post('stock-opnames/{stock_opname}/imports', [App\Http\Controllers\StockOpnameController::class, 'importStore'])
        ->name('stock-opnames.imports.store')
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);
    Route::get('stock-opnames/{stock_opname}/imports/{import}', [App\Http\Controllers\StockOpnameController::class, 'importShow'])
        ->name('stock-opnames.imports.show')
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);
    Route::post('stock-opnames/{stock_opname}/imports/{import}/apply', [App\Http\Controllers\StockOpnameController::class, 'importApply'])
        ->name('stock-opnames.imports.apply')
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);
    Route::resource('stock-opnames', App\Http\Controllers\StockOpnameController::class)
        ->only(['index', 'create', 'store', 'show'])
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);

    // F6 Permintaan Stok (Gudang Pusat Pro)
    Route::middleware(['store.active', 'role.inventory', 'central_kitchen.enabled'])->group(function () {
        Route::get('stock-requests', [App\Http\Controllers\StockRequestController::class, 'index'])->name('stock-requests.index');
        Route::get('stock-requests/create', [App\Http\Controllers\StockRequestController::class, 'create'])->name('stock-requests.create');
        Route::post('stock-requests', [App\Http\Controllers\StockRequestController::class, 'store'])->name('stock-requests.store');
        Route::put('stock-requests/auto-settings', [App\Http\Controllers\StockRequestController::class, 'updateAutoSettings'])->name('stock-requests.auto-settings');
        Route::post('stock-requests/auto-run', [App\Http\Controllers\StockRequestController::class, 'runAuto'])->name('stock-requests.auto-run');
        // Jual-beli internal: laporan pemasukan/pengeluaran, markup harga, pelunasan.
        Route::get('stock-requests/report', [App\Http\Controllers\StockRequestController::class, 'report'])->name('stock-requests.report');
        Route::put('stock-requests/pricing', [App\Http\Controllers\StockRequestController::class, 'updatePricing'])->name('stock-requests.pricing');
        Route::get('stock-requests/{stockRequest}', [App\Http\Controllers\StockRequestController::class, 'show'])->name('stock-requests.show');
        Route::post('stock-requests/{stockRequest}/approve', [App\Http\Controllers\StockRequestController::class, 'approve'])->name('stock-requests.approve');
        Route::post('stock-requests/{stockRequest}/reject', [App\Http\Controllers\StockRequestController::class, 'reject'])->name('stock-requests.reject');
        Route::post('stock-requests/{stockRequest}/cancel', [App\Http\Controllers\StockRequestController::class, 'cancel'])->name('stock-requests.cancel');
        Route::post('stock-requests/{stockRequest}/pay', [App\Http\Controllers\StockRequestController::class, 'pay'])->name('stock-requests.pay');
    });

    Route::get('stock-transfers/match', [App\Http\Controllers\StockTransferController::class, 'match'])
        ->name('stock-transfers.match')
        ->middleware(['store.active', 'role.inventory']);
    Route::get('stock-transfers/{stock_transfer}/delivery-note', [App\Http\Controllers\StockTransferController::class, 'deliveryNote'])
        ->name('stock-transfers.delivery-note')
        ->middleware(['store.active', 'role.inventory', 'plan.advanced']);
    Route::post('stock-transfers/{stock_transfer}/send', [App\Http\Controllers\StockTransferController::class, 'send'])
        ->name('stock-transfers.send')
        ->middleware(['store.active', 'role.inventory']);
    Route::post('stock-transfers/{stock_transfer}/corrections', [App\Http\Controllers\StockTransferController::class, 'requestCorrection'])
        ->name('stock-transfers.corrections.store')
        ->middleware(['store.active', 'role.inventory']);
    Route::post('stock-transfers/{stock_transfer}/corrections/{correction}/{decision}', [App\Http\Controllers\StockTransferController::class, 'decideCorrection'])
        ->name('stock-transfers.corrections.decide')
        ->whereIn('decision', ['approve', 'reject', 'cancel'])
        ->middleware(['store.active', 'role.inventory']);
    Route::post('stock-transfers/{stock_transfer}/resolve-discrepancies', [App\Http\Controllers\StockTransferController::class, 'resolveDiscrepancies'])
        ->name('stock-transfers.resolve-discrepancies')
        ->middleware(['store.active', 'role.inventory']);
    Route::post('stock-transfers/{stock_transfer}/receive', [App\Http\Controllers\StockTransferController::class, 'receive'])
        ->name('stock-transfers.receive')
        ->middleware(['store.active', 'role.inventory']);
    Route::post('stock-transfers/{stock_transfer}/cancel', [App\Http\Controllers\StockTransferController::class, 'cancel'])
        ->name('stock-transfers.cancel')
        ->middleware(['store.active', 'role.inventory']);
    Route::resource('stock-transfers', App\Http\Controllers\StockTransferController::class)
        ->only(['index', 'create', 'store', 'show'])
        ->middleware(['store.active', 'role.inventory']);

    Route::post('recipes/output-product', [App\Http\Controllers\RecipeController::class, 'storeOutputProduct'])
        ->name('recipes.output-product')
        ->middleware(['store.active', 'role.inventory']);
    Route::resource('recipes', App\Http\Controllers\RecipeController::class)
        ->only(['index', 'create', 'store', 'show', 'edit', 'update', 'destroy'])
        ->middleware(['store.active', 'role.inventory']);

    Route::post('productions/{production_batch}/complete', [App\Http\Controllers\ProductionController::class, 'complete'])
        ->name('productions.complete')
        ->middleware(['store.active', 'role.inventory']);
    Route::post('productions/{production_batch}/cancel', [App\Http\Controllers\ProductionController::class, 'cancel'])
        ->name('productions.cancel')
        ->middleware(['store.active', 'role.inventory']);
    Route::resource('productions', App\Http\Controllers\ProductionController::class)
        ->parameters(['productions' => 'production_batch'])
        ->only(['index', 'create', 'store', 'show'])
        ->middleware(['store.active', 'role.inventory']);

    Route::resource('suppliers', App\Http\Controllers\SupplierController::class)
        ->only(['index', 'store', 'update', 'destroy'])
        ->middleware(['store.active', 'role.inventory']);

    Route::post('purchases/suppliers', [App\Http\Controllers\PurchaseController::class, 'storeSupplier'])
        ->name('purchases.suppliers.store')
        ->middleware(['store.active', 'role.inventory']);

    Route::get('shopping-list', [App\Http\Controllers\ShoppingListController::class, 'index'])
        ->name('shopping-list.index')
        ->middleware(['store.active', 'role.inventory']);

    Route::resource('purchases', App\Http\Controllers\PurchaseController::class)
        ->only(['index', 'create', 'store', 'show', 'destroy'])
        ->middleware(['store.active', 'role.inventory']);

    Route::post('purchase-payments', [App\Http\Controllers\PurchasePaymentController::class, 'store'])
        ->name('purchase-payments.store')
        ->middleware(['store.active', 'role.inventory']);

    Route::post('receivable-payments', [App\Http\Controllers\ReceivablePaymentController::class, 'store'])
        ->name('receivable-payments.store')
        ->middleware(['store.active', 'role.backoffice']);

    Route::get('receivables', [App\Http\Controllers\ReceivablesController::class, 'index'])
        ->name('receivables.index')
        ->middleware(['store.active', 'role.backoffice']);
    Route::get('receivables/customers/{customer}', [App\Http\Controllers\ReceivablesController::class, 'showCustomer'])
        ->name('receivables.customers.show')
        ->middleware(['store.active', 'role.backoffice']);
    Route::post('receivables/customers/{customer}/payments', [App\Http\Controllers\ReceivablesController::class, 'collectForCustomer'])
        ->name('receivables.customers.payments.store')
        ->middleware(['store.active', 'role.backoffice']);
    Route::get('receivables/{transaction}', [App\Http\Controllers\ReceivablesController::class, 'show'])
        ->name('receivables.show')
        ->middleware(['store.active', 'role.backoffice']);

    Route::resource('purchase-returns', App\Http\Controllers\PurchaseReturnController::class)
        ->only(['index', 'create', 'store', 'show'])
        ->middleware(['store.active', 'role.inventory']);

    Route::resource('sales-returns', App\Http\Controllers\SalesReturnController::class)
        ->only(['index', 'create', 'store', 'show'])
        ->middleware(['store.active', 'role.backoffice']);

    Route::resource('pre-orders', App\Http\Controllers\PreOrderController::class)
        ->only(['index', 'create', 'store', 'show', 'update'])
        ->middleware(['store.active', 'role.inventory']);
    Route::post('pre-orders/{pre_order}/cancel', [App\Http\Controllers\PreOrderController::class, 'cancel'])
        ->name('pre-orders.cancel')
        ->middleware(['store.active', 'role.inventory']);

    Route::resource('laundry-orders', App\Http\Controllers\LaundryOrderController::class)
        ->only(['index', 'create', 'store', 'show'])
        ->middleware(['store.active', 'role.pos']);
    Route::post('laundry-orders/{laundry_order}/status', [App\Http\Controllers\LaundryOrderController::class, 'updateStatus'])
        ->name('laundry-orders.status')
        ->middleware(['store.active', 'role.pos']);
    Route::post('laundry-orders/{laundry_order}/payment', [App\Http\Controllers\LaundryOrderController::class, 'recordPayment'])
        ->name('laundry-orders.payment')
        ->middleware(['store.active', 'role.pos']);
    Route::post('laundry-orders/{laundry_order}/cancel', [App\Http\Controllers\LaundryOrderController::class, 'cancel'])
        ->name('laundry-orders.cancel')
        ->middleware(['store.active', 'role.pos']);

    // Kurir: Tugas Antar (lihat tujuan, mulai antar, sampai + foto bukti terima)
    Route::middleware(['store.active', 'menu:courier'])->group(function () {
        Route::get('kurir', [App\Http\Controllers\CourierController::class, 'index'])->name('courier.index');
        Route::post('kurir/{deliveryOrder}/ambil', [App\Http\Controllers\CourierController::class, 'claim'])->name('courier.claim');
        Route::post('kurir/{deliveryOrder}/berangkat', [App\Http\Controllers\CourierController::class, 'depart'])->name('courier.depart');
        Route::post('kurir/{deliveryOrder}/sampai', [App\Http\Controllers\CourierController::class, 'arrive'])->name('courier.arrive');
    });

    // F10 Pengantaran (Pesanan Antar mandiri)
    Route::middleware(['store.active', 'role.pos'])->group(function () {
        Route::get('deliveries', [App\Http\Controllers\DeliveryOrderController::class, 'index'])->name('deliveries.index');
        Route::post('deliveries/settings', [App\Http\Controllers\DeliveryOrderController::class, 'settings'])->name('deliveries.settings');
        Route::post('deliveries/appearance', [App\Http\Controllers\DeliveryOrderController::class, 'appearance'])->name('deliveries.appearance');
        Route::patch('deliveries/link', [App\Http\Controllers\DeliveryOrderController::class, 'updateLink'])->name('deliveries.link');
        Route::post('deliveries/courier-settlements', [App\Http\Controllers\DeliveryOrderController::class, 'settleCourier'])->name('deliveries.courier-settlements');
        Route::patch('deliveries/{deliveryOrder}/status', [App\Http\Controllers\DeliveryOrderController::class, 'updateStatus'])->name('deliveries.status');
        Route::patch('deliveries/{deliveryOrder}/courier', [App\Http\Controllers\DeliveryOrderController::class, 'assignCourier'])->name('deliveries.courier');
        // Pesanan dari tautan pesan antar: terima / tolak / catat pembayaran.
        Route::post('deliveries/{deliveryOrder}/accept', [App\Http\Controllers\DeliveryOrderController::class, 'accept'])->name('deliveries.accept');
        Route::post('deliveries/{deliveryOrder}/reject', [App\Http\Controllers\DeliveryOrderController::class, 'reject'])->name('deliveries.reject');
        Route::post('deliveries/{deliveryOrder}/pay', [App\Http\Controllers\DeliveryOrderController::class, 'pay'])->name('deliveries.pay');
    });

    Route::prefix('cash-shifts')->name('cash-shifts.')->middleware(['store.active', 'role.pos'])->group(function () {
        Route::get('/', [App\Http\Controllers\CashShiftController::class, 'index'])->name('index');
        Route::post('/open', [App\Http\Controllers\CashShiftController::class, 'open'])->name('open');
        Route::get('/{cash_shift}/print', [App\Http\Controllers\CashShiftController::class, 'print'])->name('print');
        Route::post('/{cash_shift}/signature', [App\Http\Controllers\CashShiftController::class, 'sign'])->name('sign');
        Route::post('/{cash_shift}/close', [App\Http\Controllers\CashShiftController::class, 'close'])->name('close');

        // Transaksi Kasir (Uang Masuk / Keluar)
        Route::get('/transactions', [App\Http\Controllers\CashTransactionController::class, 'index'])->name('transactions.index');
        Route::post('/transactions', [App\Http\Controllers\CashTransactionController::class, 'store'])->name('transactions.store');
        Route::put('/transactions/settings', [App\Http\Controllers\CashTransactionController::class, 'updateSettings'])->name('transactions.settings');
        Route::post('/transactions/{cashTransaction}/void', [App\Http\Controllers\CashTransactionController::class, 'void'])
            ->whereNumber('cashTransaction')
            ->name('transactions.void');
    });

    Route::prefix('pos')->name('pos.')->middleware(['store.active', 'role.pos'])->group(function () {
        Route::get('/', [App\Http\Controllers\POSController::class, 'index'])->name('index');
        Route::get('/cash-shift-current', [App\Http\Controllers\POSController::class, 'cashShiftCurrent'])->name('cash-shift-current');
        // Layar Pelanggan (customer display): pengaturan + kiriman keadaan keranjang dari POS.
        Route::get('/customer-display', [App\Http\Controllers\CustomerDisplayController::class, 'index'])->name('customer-display.index');
        Route::post('/customer-display', [App\Http\Controllers\CustomerDisplayController::class, 'update'])->name('customer-display.update');
        Route::post('/customer-display/regenerate', [App\Http\Controllers\CustomerDisplayController::class, 'regenerate'])->name('customer-display.regenerate');
        Route::post('/customer-display/state', [App\Http\Controllers\CustomerDisplayController::class, 'push'])
            ->middleware('throttle:600,1')
            ->name('customer-display.push');
        Route::get('/transactions', [App\Http\Controllers\POSController::class, 'transactionHistory'])->name('transactions');
        Route::post('/transactions/{transaction}/void', [App\Http\Controllers\TransactionController::class, 'void'])->name('transactions.void');
        Route::post('/add-item', [App\Http\Controllers\POSController::class, 'addItem'])->name('add-item');
        Route::post('/remove-item', [App\Http\Controllers\POSController::class, 'removeItem'])->name('remove-item');
        Route::post('/process-payment', [App\Http\Controllers\POSController::class, 'processPayment'])->name('process-payment');
        // Validasi kode voucher loyalitas sebelum pembayaran (tanpa mengubah status).
        Route::post('/loyalty-voucher-preview', [App\Http\Controllers\LoyaltyController::class, 'previewVoucher'])->name('loyalty-voucher.preview');

        // Open Bills (Order Hold)
        Route::get('/order-holds', [App\Http\Controllers\POSController::class, 'orderHolds'])->name('order-holds');
        Route::post('/order-hold', [App\Http\Controllers\POSController::class, 'storeOrderHold'])->name('order-hold.store');
        Route::get('/order-holds/{transaction}', [App\Http\Controllers\POSController::class, 'showOrderHold'])->name('order-holds.show');
        Route::post('/order-holds/{transaction}/pay', [App\Http\Controllers\POSController::class, 'payOrderHold'])->name('order-holds.pay');
        Route::post('/order-holds/{transaction}/cancel', [App\Http\Controllers\POSController::class, 'cancelOrderHold'])->name('order-holds.cancel');
    });

    // Overview stok untuk kasir, admin, & gudang (read-only) — bisa pilih outlet
    Route::get('/stock-overview', [App\Http\Controllers\ReportController::class, 'stockOverview'])
        ->name('stock-overview')
        ->middleware(['store.active', 'role.stock_view']);

    Route::get('/transactions/{transaction}/receipt-data', [App\Http\Controllers\POSController::class, 'receiptJson'])
        ->name('transactions.receipt-data')
        ->middleware(['store.active', 'role.invoice']);

    Route::put('/transactions/{transaction}', [App\Http\Controllers\TransactionController::class, 'update'])
        ->name('transactions.update')
        ->middleware(['store.active', 'role.backoffice']);

    Route::post('/transactions/{transaction}/void', [App\Http\Controllers\TransactionController::class, 'void'])
        ->name('transactions.void')
        ->middleware(['store.active', 'role.backoffice']);

    Route::delete('/transactions/{transaction}', [App\Http\Controllers\TransactionController::class, 'destroy'])
        ->name('transactions.destroy')
        ->middleware(['store.active', 'role.backoffice']);

    Route::get('/invoice/{transaction}/pdf', [App\Http\Controllers\POSController::class, 'exportPdf'])->name('invoice.pdf')->middleware(['store.active', 'role.invoice']);

    Route::get('/invoice/{transaction}', [App\Http\Controllers\POSController::class, 'showInvoice'])->name('invoice.show')->middleware(['store.active', 'role.invoice']);

    Route::get('/invoice/{transaction}/json', [App\Http\Controllers\POSController::class, 'invoiceJson'])->name('invoice.json')->middleware(['store.active', 'role.invoice']);

    Route::get('/kitchen', [App\Http\Controllers\KitchenQueueController::class, 'index'])
        ->name('kitchen.index')
        ->middleware(['store.active', 'menu:kitchen_queue']);
    Route::patch('/kitchen/entries/{queue_entry}/items/{index}', [App\Http\Controllers\KitchenQueueController::class, 'toggleItem'])
        ->whereNumber('index')
        ->name('kitchen.items.toggle')
        ->middleware(['store.active', 'queue.access']);
    Route::get('/kitchen/ready', [App\Http\Controllers\KitchenQueueController::class, 'ready'])
        ->name('kitchen.ready')
        ->middleware(['store.active', 'queue.access']);

    // Modul Antrian
    Route::get('/queues', [App\Http\Controllers\QueueController::class, 'index'])
        ->name('queues.index')
        ->middleware(['store.active', 'queue.access']);
    Route::post('/queues', [App\Http\Controllers\QueueController::class, 'store'])
        ->name('queues.store')
        ->middleware(['store.active', 'queue.access']);
    Route::post('/queues/{queue}/entries', [App\Http\Controllers\QueueController::class, 'storeEntry'])
        ->name('queue-entries.store')
        ->middleware(['store.active', 'queue.access']);
    Route::get('/queues/{queue}', [App\Http\Controllers\QueueController::class, 'show'])
        ->name('queues.show')
        ->middleware(['store.active', 'queue.access']);
    Route::patch('/queues/{queue}', [App\Http\Controllers\QueueController::class, 'update'])
        ->name('queues.update')
        ->middleware(['store.active', 'queue.access']);
    Route::delete('/queues/{queue}', [App\Http\Controllers\QueueController::class, 'destroy'])
        ->name('queues.destroy')
        ->middleware(['store.active', 'queue.access']);

    Route::patch('/queue-entries/{queue_entry}', [App\Http\Controllers\QueueController::class, 'updateEntry'])
        ->name('queue-entries.update')
        ->middleware(['store.active', 'queue.access']);
    Route::delete('/queue-entries/{queue_entry}', [App\Http\Controllers\QueueController::class, 'destroyEntry'])
        ->name('queue-entries.destroy')
        ->middleware(['store.active', 'queue.access']);

    // Modul Scan Meja (Manajemen Meja)
    Route::get('/tables', [App\Http\Controllers\TableController::class, 'index'])
        ->name('tables.index')
        ->middleware(['store.active', 'role.pos']);
    Route::post('/tables', [App\Http\Controllers\TableController::class, 'store'])
        ->name('tables.store')
        ->middleware(['store.active', 'role.pos']);
    Route::post('/tables/appearance', [App\Http\Controllers\TableController::class, 'updateAppearance'])
        ->name('tables.appearance')
        ->middleware(['store.active', 'role.pos']);
    Route::patch('/tables/{table}', [App\Http\Controllers\TableController::class, 'update'])
        ->name('tables.update')
        ->middleware(['store.active', 'role.pos']);
    Route::delete('/tables/{table}', [App\Http\Controllers\TableController::class, 'destroy'])
        ->name('tables.destroy')
        ->middleware(['store.active', 'role.pos']);
    Route::patch('/tables/{table}/toggle', [App\Http\Controllers\TableController::class, 'toggleActive'])
        ->name('tables.toggle')
        ->middleware(['store.active', 'role.pos']);
    Route::post('/tables/{table}/qr', [App\Http\Controllers\TableController::class, 'regenerateQr'])
        ->name('tables.qr')
        ->middleware(['store.active', 'role.pos']);

    // Pesanan Masuk dari Scan Meja (Pesanan Meja)
    Route::get('/table-orders', [App\Http\Controllers\TableOrderController::class, 'index'])
        ->name('table-orders.index')
        ->middleware(['store.active', 'role.pos']);
    Route::get('/table-orders/unpaid', [App\Http\Controllers\TableOrderController::class, 'unpaid'])
        ->name('table-orders.unpaid')
        ->middleware(['store.active', 'role.pos']);
    Route::post('/table-orders/{transaction}/accept', [App\Http\Controllers\TableOrderController::class, 'accept'])
        ->name('table-orders.accept')
        ->middleware(['store.active', 'role.pos']);
    Route::post('/table-orders/{transaction}/pay', [App\Http\Controllers\TableOrderController::class, 'pay'])
        ->name('table-orders.pay')
        ->middleware(['store.active', 'role.pos']);
    Route::post('/table-orders/{transaction}/complete', [App\Http\Controllers\TableOrderController::class, 'complete'])
        ->name('table-orders.complete')
        ->middleware(['store.active', 'role.pos']);
    Route::post('/table-orders/{transaction}/reject', [App\Http\Controllers\TableOrderController::class, 'reject'])
        ->name('table-orders.reject')
        ->middleware(['store.active', 'role.pos']);

    Route::prefix('reports')->name('reports.')->middleware(['store.active', 'role.backoffice'])->group(function () {
        Route::get('/', [App\Http\Controllers\ReportController::class, 'index'])->name('index');
        Route::get('/sales', [App\Http\Controllers\ReportController::class, 'sales'])->name('sales');
        Route::get('/commissions', [App\Http\Controllers\ReportController::class, 'barberCommissions'])
            ->name('commissions')
            ->middleware('plan.advanced');
        Route::get('/purchases', [App\Http\Controllers\ReportController::class, 'purchases'])->name('purchases');
        Route::get('/production', [App\Http\Controllers\ReportController::class, 'production'])->name('production');
        Route::get('/inventory', [App\Http\Controllers\ReportController::class, 'inventory'])->name('inventory');
        Route::get('/cash-shifts', [App\Http\Controllers\ReportController::class, 'cashShifts'])->name('cash-shifts');
        Route::get('/export/cash-shifts-excel', [App\Http\Controllers\ReportController::class, 'exportCashShiftsExcel'])->name('export.cash-shifts-excel');
        Route::get('/export/pdf', [App\Http\Controllers\ReportController::class, 'exportPDF'])->name('export.pdf');
        Route::get('/export/pdf-stream', [App\Http\Controllers\ReportController::class, 'exportPDFStream'])->name('export.pdf-stream');
        Route::get('/export/excel', [App\Http\Controllers\ReportController::class, 'exportExcel'])->name('export.excel');
        Route::get('/export/test', [App\Http\Controllers\ReportController::class, 'testExport'])->name('export.test');

        Route::get('/cash-flow', [App\Http\Controllers\CashFlowController::class, 'index'])->name('cash-flow');
        Route::get('/cash-transactions', [App\Http\Controllers\CashTransactionController::class, 'report'])->name('cash-transactions');
        Route::get('/aging-payables', [App\Http\Controllers\AgingPayablesController::class, 'index'])->name('aging-payables');
        Route::get('/tax/ppn-summary', [\App\Http\Controllers\FinancialReportController::class, 'taxPpnSummary'])->name('tax.ppn-summary');
        Route::get('/destructions', [App\Http\Controllers\StockReportController::class, 'destructions'])->name('destructions');
        Route::get('/stock-variance', [App\Http\Controllers\StockReportController::class, 'variance'])
            ->name('stock-variance')
            ->middleware('plan.advanced');
        Route::get('/stock-card', [App\Http\Controllers\StockReportController::class, 'stockCard'])
            ->name('stock-card')
            ->middleware('plan.advanced');

        // Ekspor generik semua laporan ke PDF / Excel.
        Route::get('/export/{report}/{format}', [App\Http\Controllers\ReportExportController::class, 'export'])
            ->whereIn('format', ['pdf', 'excel'])
            ->name('export.generic');
    });
});

// ── Modul Akuntansi — URL /financial/... ──
Route::middleware(['auth', 'verified', 'store.active', 'role.backoffice'])->prefix('financial')->name('financial.')->group(function () {
    Route::get('/accounting-periods', [App\Http\Controllers\AccountingPeriodController::class, 'index'])->name('accounting-periods');
    Route::post('/accounting-periods', [App\Http\Controllers\AccountingPeriodController::class, 'store'])->name('accounting-periods.store');
    Route::get('/accounting-periods/{period}/checklist', [App\Http\Controllers\AccountingPeriodController::class, 'checklist'])->name('accounting-periods.checklist');
    Route::post('/accounting-periods/{period}/close', [App\Http\Controllers\AccountingPeriodController::class, 'close'])->name('accounting-periods.close');
    Route::post('/accounting-periods/{period}/reopen', [App\Http\Controllers\AccountingPeriodController::class, 'reopen'])->name('accounting-periods.reopen');
    Route::get('/journal', [App\Http\Controllers\JournalEntryController::class, 'index'])->name('journal');
    Route::post('/journal/{entry}/reverse', [App\Http\Controllers\JournalEntryController::class, 'reverse'])->name('journal.reverse');
    Route::get('/trial-balance', [\App\Http\Controllers\FinancialReportController::class, 'financialTrialBalance'])->name('trial-balance');
    Route::get('/balance-sheet', [\App\Http\Controllers\FinancialReportController::class, 'financialBalanceSheet'])->name('balance-sheet');
    Route::post('/capital-injection', [\App\Http\Controllers\FinancialReportController::class, 'storeCapitalInjection'])->name('capital-injection');
    Route::get('/income-statement', [\App\Http\Controllers\FinancialReportController::class, 'financialIncomeStatement'])->name('income-statement');
    Route::get('/calk', [\App\Http\Controllers\FinancialReportController::class, 'financialCaLK'])->name('calk');
    Route::get('/reconciliation', [\App\Http\Controllers\FinancialReportController::class, 'financialReconciliation'])->name('reconciliation');
    Route::get('/statement-of-equity-changes', [\App\Http\Controllers\FinancialReportController::class, 'statementOfEquityChanges'])->name('statement-of-equity-changes');
    Route::get('/cash-flow', [\App\Http\Controllers\FinancialReportController::class, 'financialCashFlow'])->name('cash-flow');
    Route::post('/report-status', [\App\Http\Controllers\FinancialReportController::class, 'updateFinancialReportStatus'])->name('report-status');
    Route::post('/report-reviewer', [\App\Http\Controllers\FinancialReportController::class, 'updateReportReviewer'])->name('report-reviewer');
});

// Owner Dashboard Routes
// ── Fitur rahasia: copy stok dari outlet utama ke outlet lain ──
Route::get('dev/copy-stock', App\Http\Controllers\CopyStockController::class)
    ->middleware(['auth', 'verified', 'store.active'])
    ->name('dev.copy-stock');
Route::get('dev/disable-sellable-tracking', [App\Http\Controllers\CopyStockController::class, 'disableSellableStockTracking'])
    ->middleware(['auth', 'verified', 'store.active'])
    ->name('dev.disable-sellable-tracking');
Route::get('dev/copy-sale-consumptions', [App\Http\Controllers\CopyStockController::class, 'copySaleConsumptions'])
    ->middleware(['auth', 'verified', 'store.active'])
    ->name('dev.copy-sale-consumptions');
Route::get('dev/reset-raw-stock', [App\Http\Controllers\CopyStockController::class, 'resetRawMaterialStock'])
    ->middleware(['auth', 'verified', 'store.active'])
    ->name('dev.reset-raw-stock');
Route::get('dev/reset-sellable-stock', [App\Http\Controllers\CopyStockController::class, 'resetSellableStock'])
    ->middleware(['auth', 'verified', 'store.active'])
    ->name('dev.reset-sellable-stock');
Route::get('dev/debug-consumptions', [App\Http\Controllers\CopyStockController::class, 'debugConsumptions'])
    ->middleware(['auth', 'verified', 'store.active'])
    ->name('dev.debug-consumptions');

Route::prefix('owner')->name('owner.')->middleware(['auth', 'owner'])->group(function () {
    Route::get('/dashboard', [App\Http\Controllers\OwnerDashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/revenue', [App\Http\Controllers\OwnerDashboardController::class, 'revenue'])->name('dashboard.revenue');
    Route::get('/dashboard/export', [App\Http\Controllers\OwnerDashboardController::class, 'exportExcel'])->name('dashboard.export');

    // F7 Pantau Stok Semua Lokasi (Gudang Pusat Pro)
    Route::middleware('central_kitchen.enabled')->group(function () {
        Route::get('/stock-monitor', [App\Http\Controllers\StockMonitorController::class, 'index'])->name('stock-monitor.index');
        Route::get('/stock-monitor/export', [App\Http\Controllers\StockMonitorController::class, 'export'])->name('stock-monitor.export');
    });
});

// Super Admin Routes
Route::prefix('superadmin')->name('superadmin.')->middleware(['auth', 'superadmin'])->group(function () {
    Route::get('/', [SuperAdminController::class, 'dashboard'])->name('dashboard');

    // Store management
    Route::post('/stores/{store}/extend', [SuperAdminController::class, 'extendSubscription'])->name('stores.extend');
    Route::post('/stores/{store}/reduce', [SuperAdminController::class, 'reduceSubscription'])->name('stores.reduce');
    Route::post('/stores/{store}/toggle', [SuperAdminController::class, 'toggleStoreStatus'])->name('stores.toggle');
    Route::post('/stores/{store}/activate-trial', [SuperAdminController::class, 'activateProTrial'])->name('stores.activate-trial');
    Route::post('/stores/{store}/stop-trial', [SuperAdminController::class, 'stopProTrial'])->name('stores.stop-trial');
    Route::get('/trial-logs', [SuperAdminController::class, 'trialLogs'])->name('trial-logs');
    Route::delete('/stores/{store}', [SuperAdminController::class, 'deleteStore'])->name('stores.delete');

    // Subscription plan management
    Route::post('/plans', [SuperAdminController::class, 'createPlan'])->name('plans.create');
    Route::put('/plans/{plan}', [SuperAdminController::class, 'updatePlan'])->name('plans.update');
    Route::delete('/plans/{plan}', [SuperAdminController::class, 'deletePlan'])->name('plans.delete');

    // Payment confirmation
    Route::post('/payments/{payment}/confirm', [SuperAdminController::class, 'confirmPayment'])->name('payments.confirm');
    Route::post('/payments/{payment}/reject', [SuperAdminController::class, 'rejectPayment'])->name('payments.reject');
    Route::get('/payments', [SuperAdminController::class, 'allPayments'])->name('payments.index');
    Route::post('/transfer-settings', [SuperAdminController::class, 'updateTransferSettings'])->name('transfer-settings.update');
    Route::post('/attendance-payroll-pricing', [SuperAdminController::class, 'updateAttendancePayrollPricing'])->name('attendance-payroll-pricing.update');
    Route::post('/central-kitchen-pricing', [SuperAdminController::class, 'updateCentralKitchenPricing'])->name('central-kitchen-pricing.update');

    // Voucher management
    Route::post('/vouchers', [SuperAdminController::class, 'createVoucher'])->name('vouchers.create');
    Route::put('/vouchers/{voucher}', [SuperAdminController::class, 'updateVoucher'])->name('vouchers.update');
    Route::delete('/vouchers/{voucher}', [SuperAdminController::class, 'deleteVoucher'])->name('vouchers.delete');
    Route::post('/stores/{store}/use-voucher', [SuperAdminController::class, 'useVoucher'])->name('stores.use-voucher');
    Route::get('/voucher-usages', [SuperAdminController::class, 'voucherUsages'])->name('voucher-usages');

    // AI Auditor (read-only analysis, khusus Super Admin)
    Route::get('/ai-auditor', [App\Http\Controllers\AiAuditorController::class, 'index'])->name('ai-auditor.index');
    Route::post('/ai-auditor/analyze', [App\Http\Controllers\AiAuditorController::class, 'analyze'])->name('ai-auditor.analyze');

    // Artikel SEO (blog) + generate AI
    // Lead dari landing page iklan (/mulai)
    Route::get('/leads', [App\Http\Controllers\SuperAdmin\AdLeadController::class, 'index'])->name('leads.index');
    Route::get('/leads/export', [App\Http\Controllers\SuperAdmin\AdLeadController::class, 'export'])->name('leads.export');
    Route::put('/leads/settings', [App\Http\Controllers\SuperAdmin\AdLeadController::class, 'updateSettings'])->name('leads.settings');
    Route::patch('/leads/{lead}', [App\Http\Controllers\SuperAdmin\AdLeadController::class, 'update'])->name('leads.update');

    // Bot CS/Sales WhatsApp: inbox, ambil alih, memori, pengaturan, uji coba
    Route::get('/sales-bot', [App\Http\Controllers\SuperAdmin\SalesBotController::class, 'index'])->name('sales-bot.index');
    Route::put('/sales-bot/settings', [App\Http\Controllers\SuperAdmin\SalesBotController::class, 'updateSettings'])->name('sales-bot.settings');
    Route::get('/sales-bot/whatsapp', [App\Http\Controllers\SuperAdmin\SalesBotController::class, 'whatsapp'])->name('sales-bot.whatsapp');
    Route::post('/sales-bot/whatsapp/connect', [App\Http\Controllers\SuperAdmin\SalesBotController::class, 'whatsappConnect'])->middleware('throttle:10,1')->name('sales-bot.whatsapp.connect');
    Route::post('/sales-bot/whatsapp/logout', [App\Http\Controllers\SuperAdmin\SalesBotController::class, 'whatsappLogout'])->name('sales-bot.whatsapp.logout');
    Route::post('/sales-bot/simulate', [App\Http\Controllers\SuperAdmin\SalesBotController::class, 'simulate'])->middleware('throttle:30,1')->name('sales-bot.simulate');
    Route::post('/sales-bot/contacts/{contact}/send', [App\Http\Controllers\SuperAdmin\SalesBotController::class, 'send'])->name('sales-bot.send');
    Route::post('/sales-bot/contacts/{contact}/suggest', [App\Http\Controllers\SuperAdmin\SalesBotController::class, 'suggest'])->middleware('throttle:30,1')->name('sales-bot.suggest');
    Route::post('/sales-bot/contacts/{contact}/memory', [App\Http\Controllers\SuperAdmin\SalesBotController::class, 'refreshMemory'])->name('sales-bot.memory');
    Route::patch('/sales-bot/contacts/{contact}', [App\Http\Controllers\SuperAdmin\SalesBotController::class, 'updateContact'])->name('sales-bot.contacts.update');

    // Prospek penjualan dari sumber data terbuka (alat internal pemasaran)
    Route::get('/prospects', [App\Http\Controllers\SuperAdmin\ProspectController::class, 'index'])->name('prospects.index');
    Route::get('/prospects/export', [App\Http\Controllers\SuperAdmin\ProspectController::class, 'export'])->name('prospects.export');
    Route::post('/prospects/search', [App\Http\Controllers\SuperAdmin\ProspectController::class, 'search'])->middleware('throttle:10,1')->name('prospects.search');
    Route::patch('/prospects/{prospect}', [App\Http\Controllers\SuperAdmin\ProspectController::class, 'update'])->name('prospects.update');
    Route::delete('/prospects/{prospect}', [App\Http\Controllers\SuperAdmin\ProspectController::class, 'destroy'])->name('prospects.destroy');

    // Program afiliasi: afiliator, komisi, pencatatan transfer komisi
    Route::get('/affiliates', [App\Http\Controllers\SuperAdmin\AffiliateController::class, 'index'])->name('affiliates.index');
    Route::put('/affiliates/settings', [App\Http\Controllers\SuperAdmin\AffiliateController::class, 'updateSettings'])->name('affiliates.settings');
    Route::post('/affiliates/{affiliate}/rate', [App\Http\Controllers\SuperAdmin\AffiliateController::class, 'updateRate'])->name('affiliates.rate');
    Route::post('/affiliates/{affiliate}/pay', [App\Http\Controllers\SuperAdmin\AffiliateController::class, 'pay'])->name('affiliates.pay');
    Route::post('/affiliates/{affiliate}/toggle', [App\Http\Controllers\SuperAdmin\AffiliateController::class, 'toggle'])->name('affiliates.toggle');
    Route::post('/affiliate-commissions/{commission}/cancel', [App\Http\Controllers\SuperAdmin\AffiliateController::class, 'cancelCommission'])->name('affiliate-commissions.cancel');
    Route::post('/affiliate-payouts/{payout}/paid', [App\Http\Controllers\SuperAdmin\AffiliateController::class, 'payoutPaid'])->name('affiliate-payouts.paid');
    Route::post('/affiliate-payouts/{payout}/reject', [App\Http\Controllers\SuperAdmin\AffiliateController::class, 'payoutReject'])->name('affiliate-payouts.reject');

    Route::get('/articles', [App\Http\Controllers\SuperAdmin\ArticleController::class, 'index'])->name('articles.index');
    Route::get('/articles/create', [App\Http\Controllers\SuperAdmin\ArticleController::class, 'create'])->name('articles.create');
    Route::post('/articles', [App\Http\Controllers\SuperAdmin\ArticleController::class, 'store'])->name('articles.store');
    Route::get('/articles/{article}/edit', [App\Http\Controllers\SuperAdmin\ArticleController::class, 'edit'])->name('articles.edit');
    Route::put('/articles/{article}', [App\Http\Controllers\SuperAdmin\ArticleController::class, 'update'])->name('articles.update');
    Route::delete('/articles/{article}', [App\Http\Controllers\SuperAdmin\ArticleController::class, 'destroy'])->name('articles.destroy');
    Route::post('/articles/{article}/status', [App\Http\Controllers\SuperAdmin\ArticleController::class, 'updateStatus'])->name('articles.status');
    Route::post('/articles/generate', [App\Http\Controllers\SuperAdmin\ArticleController::class, 'generate'])->name('articles.generate');
    Route::post('/articles/suggest-topics', [App\Http\Controllers\SuperAdmin\ArticleController::class, 'suggestTopics'])->name('articles.suggest-topics');
    Route::get('/articles/generations/{generation}', [App\Http\Controllers\SuperAdmin\ArticleController::class, 'generationStatus'])->name('articles.generation-status');

    // Pengaturan AI (provider & API key) dari halaman Super Admin
    Route::get('/ai-settings', [App\Http\Controllers\AiSettingController::class, 'index'])->name('ai-settings.index');
    Route::put('/ai-settings', [App\Http\Controllers\AiSettingController::class, 'update'])->name('ai-settings.update');
    Route::post('/ai-settings/test-connection', [App\Http\Controllers\AiSettingController::class, 'testConnection'])->name('ai-settings.test-connection');
    Route::delete('/ai-settings', [App\Http\Controllers\AiSettingController::class, 'destroy'])->name('ai-settings.destroy');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';

// ── Public Guest Routes: Scan Meja (Menu Digital) ──
Route::get('/m/{slug}', [App\Http\Controllers\GuestMenuController::class, 'show'])
    ->name('guest.menu');

Route::get('/m/{slug}/status/{statusToken}', [App\Http\Controllers\GuestMenuController::class, 'status'])
    ->name('guest.menu.status');

// ── Layar Pelanggan (publik lewat token): monitor kedua / tablet yang menghadap pembeli ──
Route::get('/layar/{token}', [App\Http\Controllers\CustomerDisplayController::class, 'screen'])
    ->middleware('throttle:60,1')
    ->name('customer-display.screen');
Route::get('/layar/{token}/state', [App\Http\Controllers\CustomerDisplayController::class, 'state'])
    ->middleware('throttle:600,1')
    ->name('customer-display.state');

// ── Public Guest Routes: Pesan Antar (kurir toko) ──
Route::get('/antar/{slug}', [App\Http\Controllers\GuestDeliveryController::class, 'show'])
    ->name('guest.delivery');

Route::get('/antar/{slug}/status/{statusToken}', [App\Http\Controllers\GuestDeliveryController::class, 'status'])
    ->name('guest.delivery.status');

// Kartu stempel digital pelanggan (tanpa login), dilindungi kode acak per pelanggan.
Route::get('/k/{token}', [App\Http\Controllers\StampCardController::class, 'publicShow'])
    ->where('token', '[A-Za-z0-9]{12,40}')
    ->middleware('throttle:60,1')
    ->name('stamp-card-public');

// Unduh PDF struk publik tanpa login, dilindungi token acak (status_token) per transaksi.
Route::get('/i/pdf/{statusToken}', [App\Http\Controllers\POSController::class, 'exportPublicPdf'])
    ->name('invoice.public-pdf');

Route::prefix('api/guest')->name('guest.')->group(function () {
    Route::post('/order', [App\Http\Controllers\GuestOrderController::class, 'store'])
        ->name('order.store');
    Route::get('/order/{statusToken}/status', [App\Http\Controllers\GuestOrderController::class, 'status'])
        ->name('order.status');
    // Pesan antar tanpa login: dibatasi agar tautan publik tidak dibanjiri pesanan.
    Route::post('/delivery-order', [App\Http\Controllers\GuestDeliveryController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('delivery-order.store');
    Route::get('/delivery-order/{statusToken}/status', [App\Http\Controllers\GuestDeliveryController::class, 'statusJson'])
        ->name('delivery-order.status');
    // Titik peta → alamat untuk form pesan antar (memanggil layanan luar, jadi dibatasi).
    Route::post('/geocode/reverse', [App\Http\Controllers\GuestDeliveryController::class, 'reverseGeocode'])
        ->middleware('throttle:20,1')
        ->name('geocode.reverse');
});

// AI Assistant Routes
Route::middleware(['auth', 'throttle:30,1', 'ai.enabled'])->prefix('ai')->name('ai.')->group(function () {
    // Chat
    Route::get('/chat', fn () => Inertia::render('Ai/Chat'))->name('chat.page');
    Route::post('/chat', [App\Http\Controllers\Ai\AiChatController::class, 'chat'])->name('chat');
    Route::post('/chat/stream', [App\Http\Controllers\Ai\AiChatController::class, 'chatStream'])->name('chat.stream');
    Route::post('/chat/confirm', [App\Http\Controllers\Ai\AiChatController::class, 'confirm'])->name('chat.confirm');
    Route::post('/chat/reject', [App\Http\Controllers\Ai\AiChatController::class, 'reject'])->name('chat.reject');
    Route::get('/conversations', [App\Http\Controllers\Ai\AiChatController::class, 'conversations'])->name('conversations');
    Route::get('/conversations/new', [App\Http\Controllers\Ai\AiChatController::class, 'newConversation'])->name('conversations.new');
    Route::get('/conversations/{conversation}', [App\Http\Controllers\Ai\AiChatController::class, 'messages'])->name('conversations.messages');
    Route::delete('/conversations/{conversation}', [App\Http\Controllers\Ai\AiChatController::class, 'deleteConversation'])->name('conversations.delete');
    Route::post('/messages/{message}/feedback', [App\Http\Controllers\Ai\AiChatController::class, 'feedback'])->name('messages.feedback');

    // Peringatan proaktif in-app (push real-time via WebSocket)
    Route::get('/alerts', [App\Http\Controllers\Ai\AiAlertController::class, 'index'])->name('alerts.index');
    Route::post('/alerts/{alert}/read', [App\Http\Controllers\Ai\AiAlertController::class, 'markRead'])->name('alerts.read');
    Route::post('/alerts/{alert}/open', [App\Http\Controllers\Ai\AiAlertController::class, 'open'])->name('alerts.open');

    // Admin Settings (butuh permission khusus)
    Route::middleware(['role:superadmin,store_admin'])->prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [App\Http\Controllers\Ai\AiConfigController::class, 'index'])->name('index');
        Route::post('/', [App\Http\Controllers\Ai\AiConfigController::class, 'store'])->name('store');
        Route::put('/{config}', [App\Http\Controllers\Ai\AiConfigController::class, 'update'])->name('update');
        Route::delete('/{config}', [App\Http\Controllers\Ai\AiConfigController::class, 'destroy'])->name('destroy');
        Route::post('/test-connection', [App\Http\Controllers\Ai\AiConfigController::class, 'testConnection'])->name('test-connection');
        Route::post('/get-models', [App\Http\Controllers\Ai\AiConfigController::class, 'getModels'])->name('get-models');
    });

    // History & Audit
    Route::get('/history', [App\Http\Controllers\Ai\AiHistoryController::class, 'conversations'])->name('history');
    Route::get('/history/{conversation}', [App\Http\Controllers\Ai\AiHistoryController::class, 'conversationDetail'])->name('history.detail');
    Route::get('/audit-logs', [App\Http\Controllers\Ai\AiHistoryController::class, 'auditLogs'])->name('audit-logs');
    Route::get('/stats', [App\Http\Controllers\Ai\AiHistoryController::class, 'getStats'])->name('stats');
});

require __DIR__.'/attendance.php';
require __DIR__.'/payroll.php';
require __DIR__.'/cashier_pin.php';
