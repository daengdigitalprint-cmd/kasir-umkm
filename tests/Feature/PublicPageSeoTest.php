<?php

use App\Models\User;
use App\Support\LandingSeo;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function prerenderTersedia(string $file): bool
{
    return is_file(resource_path("prerender/{$file}.html")) && is_file(resource_path("prerender/{$file}.props.json"));
}

it('menyajikan HTML prerender di halaman kebijakan untuk tamu', function () {
    if (! prerenderTersedia('privacy')) {
        $this->markTestSkipped('Prerender privacy belum dibuat.');
    }

    $html = $this->get('/privacy')->assertOk()->getContent();

    expect($html)->toMatch('/<div id="app" data-page="[^"]*"><!-- prerender/')
        ->and($html)->toContain('<h1')
        ->and($html)->not->toContain('__SITE_URL__');
});

it('tidak menyajikan prerender yang propsnya sudah berubah', function () {
    if (! prerenderTersedia('tutorial')) {
        $this->markTestSkipped('Prerender tutorial belum dibuat.');
    }

    $stored = json_decode((string) file_get_contents(resource_path('prerender/tutorial.props.json')), true);

    expect(LandingSeo::pagePrerenderHtml('Landing/Tutorial', $stored))->not->toBeNull()
        ->and(LandingSeo::pagePrerenderHtml('Landing/Tutorial', ['tutorial' => ['playlist' => []]]))->toBeNull();
});

it('tidak menyajikan prerender kepada pengguna yang sudah masuk', function () {
    if (! prerenderTersedia('privacy')) {
        $this->markTestSkipped('Prerender privacy belum dibuat.');
    }

    $this->actingAs(User::factory()->create());

    expect(LandingSeo::pagePrerenderHtml('Landing/Privacy', []))->toBeNull();
});

it('memberi noindex pada halaman aplikasi seperti login dan daftar', function (string $url) {
    $this->get($url)->assertOk()->assertSee('<meta name="robots" content="noindex, follow">', false);
})->with(['/login', '/register']);

it('membuat halaman afiliasi bisa diindeks dengan canonical', function () {
    $this->get('/afiliasi')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="'.url('/afiliasi').'">', false)
        ->assertSee('<meta name="robots" content="index, follow">', false);
});

it('mengirim header keamanan dasar', function () {
    $this->get('/privacy')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
});

it('memasukkan halaman afiliasi ke sitemap', function () {
    $this->get('/sitemap.xml')->assertOk()->assertSee('<loc>'.url('/afiliasi').'</loc>', false);
});

it('memasang preload font ikon beranda dengan versi yang sama seperti di CSS-nya', function () {
    if (! LandingSeo::landingOptimized()) {
        $this->markTestSkipped('Aset landing teroptimasi tidak ada.');
    }

    $fonts = LandingSeo::landingFontPreloads();
    expect($fonts)->toHaveCount(3);

    $css = file_get_contents(public_path('sastik-assets/css/landing.min.css'));
    expect($css)->not->toContain('font-display:block');
    foreach ($fonts as $font) {
        expect($css)->toContain('../fonts/landing/'.basename($font));
    }

    $html = $this->get('/')->assertOk()->getContent();
    foreach ($fonts as $font) {
        expect($html)->toContain('<link rel="preload" href="'.$font.'" as="font" type="font/woff2" crossorigin>');
    }
});
