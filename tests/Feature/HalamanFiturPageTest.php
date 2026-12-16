<?php

use App\Models\Article;
use App\Support\HalamanFitur;
use App\Support\JenisUsaha;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('menampilkan setiap halaman fitur dengan meta SEO lengkap', function () {
    foreach (HalamanFitur::all() as $page) {
        $url = url('/'.$page['slug']);

        $this->get('/'.$page['slug'])
            ->assertOk()
            ->assertSee('<title>'.e($page['title']).'</title>', false)
            ->assertSee('<link rel="canonical" href="'.$url.'">', false)
            ->assertSee('<meta name="description" content="'.e($page['description']).'">', false)
            ->assertSee('<h1>'.e($page['h1']).'</h1>', false)
            ->assertSee('application/ld+json', false)
            // Judul bagian memakai teks halaman fitur, bukan "aplikasi kasir [jenis usaha]".
            ->assertSee('<h2>'.e($page['features_title']).'</h2>', false)
            ->assertSee('<h2>'.e($page['pricing_title']).'</h2>', false)
            ->assertSee('<h2>'.e($page['faq_title']).'</h2>', false)
            ->assertSee('<span>'.e($page['crumb']).'</span>', false)
            // Tetap menaut ke halaman jenis usaha (hub & spoke).
            ->assertSee('href="'.url('/'.JenisUsaha::slugs()[0]).'"', false);
    }
});

it('memberi title dan deskripsi halaman fitur yang unik dan tidak terpotong', function () {
    $semua = collect(HalamanFitur::all())->concat(JenisUsaha::all());

    expect($semua->pluck('slug')->unique())->toHaveCount($semua->count())
        ->and($semua->pluck('title')->unique())->toHaveCount($semua->count())
        ->and($semua->pluck('description')->unique())->toHaveCount($semua->count())
        ->and($semua->pluck('h1')->unique())->toHaveCount($semua->count());

    foreach (HalamanFitur::all() as $page) {
        expect(mb_strlen($page['title']))->toBeLessThanOrEqual(65, $page['slug'].' title')
            ->and(mb_strlen($page['description']))->toBeLessThanOrEqual(160, $page['slug'].' description')
            ->and(count($page['faq']))->toBeGreaterThanOrEqual(4)
            ->and(count($page['features']))->toBeGreaterThanOrEqual(6)
            ->and(count($page['problems']))->toBe(3);
    }
});

it('memasukkan semua halaman fitur ke sitemap', function () {
    $response = $this->get('/sitemap.xml')->assertOk();

    foreach (HalamanFitur::slugs() as $slug) {
        $response->assertSee('<loc>'.url('/'.$slug).'</loc>', false);
    }
});

it('menautkan artikel blog tentang stok dari halaman stok barang', function () {
    Article::query()->create([
        'title' => 'Cara Melakukan Stok Opname yang Benar',
        'slug' => 'cara-stok-opname',
        'excerpt' => 'Langkah demi langkah.',
        'status' => Article::STATUS_PUBLISHED,
        'published_at' => now()->subDay(),
    ]);

    $this->get('/aplikasi-stok-barang')->assertSee(url('/blog/cara-stok-opname'), false);
});

it('menautkan halaman fitur dari footer dan dari halaman jenis usaha', function () {
    $href = 'href="'.url('/aplikasi-stok-barang').'"';

    $this->get('/blog')->assertOk()->assertSee($href, false);
    $this->get('/aplikasi-kasir-toko-retail')->assertOk()->assertSee($href, false);
});

it('menampilkan tombol Google Play di halaman kasir Android saja', function () {
    $play = 'href="'.HalamanFitur::PLAY_STORE_URL.'"';

    $this->get('/aplikasi-kasir-android')->assertOk()->assertSee($play, false);
    $this->get('/aplikasi-stok-barang')->assertOk()->assertDontSee($play, false)->assertSee('Lihat panduan');
});

it('tidak memasukkan halaman fitur ke daftar jenis usaha', function () {
    expect(JenisUsaha::find('aplikasi-stok-barang'))->toBeNull()
        ->and(JenisUsaha::slugs())->not->toContain('aplikasi-stok-barang');
});
