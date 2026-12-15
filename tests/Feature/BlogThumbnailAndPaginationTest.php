<?php

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** Simpan gambar asli berukuran tertentu ke disk publik palsu. */
function simpanGambar(string $nama, int $w, int $h): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 120, 80, 220));

    ob_start();
    imagejpeg($im, null, 80);
    $biner = (string) ob_get_clean();
    imagedestroy($im);

    $path = 'articles/'.$nama;
    Storage::disk('public')->put($path, $biner);

    return $path;
}

function buatArtikelBergambar(string $judul, ?string $gambar = null, int $menitLalu = 1): Article
{
    return Article::query()->create([
        'title' => $judul,
        'slug' => Article::uniqueSlug($judul),
        'excerpt' => 'Ringkasan.',
        'content_markdown' => "Isi.\n\n## Bagian\n\nIsi.",
        'content_html' => '<p>Isi.</p>',
        'featured_image' => $gambar,
        'status' => Article::STATUS_PUBLISHED,
        'published_at' => now()->subMinutes($menitLalu),
        'reading_time' => 2,
    ]);
}

it('memakai dimensi proporsional gambar pada kartu, bukan ukuran tetap', function (int $w, int $h, int $kw, int $kh) {
    Storage::fake('public');

    buatArtikelBergambar('Artikel Bergambar', simpanGambar("u-{$w}x{$h}.jpg", $w, $h));

    $this->get('/blog')
        ->assertOk()
        ->assertSee('width="'.$kw.'"', false)
        ->assertSee('height="'.$kh.'"', false)
        // Ukuran tetap lama pernah membatalkan aspect-ratio CSS lalu
        // memotong gambar; pastikan tidak kembali.
        ->assertDontSee('width="600"', false)
        ->assertDontSee('height="338"', false);
})->with([
    // Lebih lebar dari 800 px -> versi kartu 800 px dengan rasio yang sama.
    'lanskap 16:9' => [1280, 720, 800, 450],
    'persegi' => [1200, 1200, 800, 800],
    'panorama' => [1600, 600, 800, 300],
    'potret' => [900, 1200, 800, 1066],
    'kecil (tetap asli)' => [640, 360, 640, 360],
]);

it('membuat versi kartu 800 px yang jauh lebih kecil untuk beranda dan blog', function () {
    Storage::fake('public');

    $artikel = buatArtikelBergambar('Artikel Besar', simpanGambar('besar.jpg', 2752, 1536));
    $kartu = $artikel->featuredImageCard();

    expect($kartu['width'])->toBe(800)
        ->and($kartu['height'])->toBe(446)
        ->and($kartu['url'])->toEndWith('/storage/articles/kartu/besar-800.webp');

    Storage::disk('public')->assertExists('articles/kartu/besar-800.webp');
    [$w, $h] = getimagesize(Storage::disk('public')->path('articles/kartu/besar-800.webp'));
    expect([$w, $h])->toBe([800, 446]);

    $this->get('/blog')->assertOk()->assertSee('articles/kartu/besar-800.webp', false);
    expect(\App\Support\LandingSeo::latestArticles()[0]['image'])->toEndWith('articles/kartu/besar-800.webp');
});

it('memakai gambar asli bila versi kartu tidak bisa dibuat', function () {
    Storage::fake('public');
    Storage::disk('public')->put('articles/rusak.jpg', 'bukan gambar');

    $artikel = buatArtikelBergambar('Artikel Rusak', 'articles/rusak.jpg');

    expect($artikel->featuredImageCard()['url'])->toEndWith('/storage/articles/rusak.jpg');
});

it('tidak memotong thumbnail kartu', function () {
    Storage::fake('public');

    buatArtikelBergambar('Artikel Bergambar', simpanGambar('u.jpg', 1280, 720));

    $html = $this->get('/blog')->assertOk()->getContent();

    // Aturan CSS kartu harus proporsional: tanpa rasio paksa & tanpa cover.
    preg_match('/\.card \.thumb img \{([^}]*)\}/', $html, $m);

    expect($m[1] ?? '')->toContain('height: auto')
        ->not->toContain('object-fit: cover')
        ->not->toContain('aspect-ratio');
});

it('membagi halaman setelah lebih dari 10 artikel', function () {
    Storage::fake('public');

    foreach (range(1, 11) as $i) {
        buatArtikelBergambar("Artikel Nomor {$i}", null, $i);
    }

    $halaman1 = $this->get('/blog')->assertOk();
    $halaman2 = $this->get('/blog?page=2')->assertOk();

    expect(substr_count($halaman1->getContent(), 'class="card"'))->toBe(10)
        ->and(substr_count($halaman2->getContent(), 'class="card"'))->toBe(1);

    // Halaman lanjutan boleh diindeks dengan canonical ke dirinya sendiri (bukan ke halaman 1),
    // agar Google terus merayapi tautan artikel lama di sana.
    $halaman2->assertDontSee('noindex', false)
        ->assertSee('<link rel="canonical" href="'.url('/blog?page=2').'">', false)
        ->assertSee('Halaman 2', false);
});

it('tidak menampilkan pagination bila artikel 10 atau kurang', function () {
    Storage::fake('public');

    foreach (range(1, 10) as $i) {
        buatArtikelBergambar("Artikel Nomor {$i}", null, $i);
    }

    $this->get('/blog')->assertOk()->assertDontSee('class="pagination"', false);
});
