<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** Halaman yang mewakili tiga layout pemuat GTM: blog/SEO (Blade), landing iklan, dan aplikasi Inertia. */
dataset('halaman ber-GTM', ['/aplikasi-kasir-cafe', '/mulai', '/login']);

it('memuat cuplikan GTM dengan urutan resmi: gtm.start lebih dulu, baru gtm.js', function (string $path) {
    config(['services.google.tag_manager_id' => 'GTM-UJI123']);

    $html = $this->get($path)->assertOk()->getContent();

    $start = strpos($html, "window.dataLayer.push({'gtm.start': new Date().getTime(), event: 'gtm.js'});");
    $loader = strpos($html, '<script async src="https://www.googletagmanager.com/gtm.js?id=GTM-UJI123"></script>');

    expect($start)->not->toBeFalse()
        ->and($loader)->not->toBeFalse()
        // Tanpa 'gtm.js' di dataLayer sebelum pustaka berjalan, pemicu Page View tidak menyala.
        ->and($start)->toBeLessThan($loader)
        ->and(substr_count($html, 'googletagmanager.com/gtm.js'))->toBe(1);
})->with('halaman ber-GTM');

it('tidak memuat GTM bila ID-nya kosong', function (string $path) {
    config(['services.google.tag_manager_id' => null]);

    $this->get($path)
        ->assertOk()
        ->assertDontSee('googletagmanager.com', false)
        ->assertDontSee('gtm.start', false);
})->with('halaman ber-GTM');
