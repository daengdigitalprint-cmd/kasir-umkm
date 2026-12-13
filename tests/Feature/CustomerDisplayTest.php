<?php

/*
 * Layar Pelanggan (customer display): layar kedua yang menghadap pembeli.
 * Fitur dinyalakan di Pengaturan → Fitur, tampilannya diatur di halaman Layar Pelanggan,
 * POS mengirim keadaan keranjang ke cache, dan layar publik (/layar/{token})
 * mengambilnya tanpa login.
 */

use App\Models\Store;
use App\Models\User;
use App\Support\CustomerDisplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    Storage::fake('public');
});

/**
 * @return array{0: Store, 1: User, 2: User}
 */
function cdShop(array $settings = ['customer_display_enabled' => true]): array
{
    $plan = \App\Models\SubscriptionPlan::query()->firstOrCreate(
        ['slug' => 'starter'],
        ['name' => 'Paket Starter', 'price' => 0, 'billing_cycle' => 'monthly', 'is_active' => true],
    );

    $store = Store::query()->create([
        'name' => 'Kedai Kopi Senja',
        'slug' => 'kedai-'.uniqid(),
        'business_type' => 'fnb',
        'phone' => '081234567890',
        'is_active' => true,
        'is_subscription_active' => true,
        'subscription_plan_id' => $plan->id,
        'subscription_end' => now()->addDay(),
        'settings' => $settings,
    ]);

    $admin = User::factory()->create(['store_id' => $store->id, 'role' => 'admin', 'email_verified_at' => now()]);
    $admin->stores()->attach($store->id, ['role' => 'admin']);

    $cashier = User::factory()->create(['store_id' => $store->id, 'role' => 'cashier', 'email_verified_at' => now()]);
    $cashier->stores()->attach($store->id, ['role' => 'cashier']);

    return [$store, $admin, $cashier];
}

function cdForm(array $override = []): array
{
    return array_merge([
        'welcome' => 'Halo, selamat datang',
        'tagline' => 'Kopi enak tiap hari',
        'thanks' => 'Terima kasih',
        'banner_seconds' => 8,
        'accent_color' => '#0f766e',
        'show_qris' => true,
    ], $override);
}

function cdState(array $override = []): array
{
    return array_merge([
        'phase' => 'cart',
        'ver' => 1700000000123,
        'items' => [
            ['name' => 'Kopi Susu Aren', 'detail' => 'Dingin · Less sugar', 'qty' => 2, 'unit' => '', 'total' => 44000, 'discount' => 0],
            ['name' => 'Croissant', 'detail' => '', 'qty' => 1, 'unit' => 'pcs', 'total' => 25000, 'discount' => 5000],
        ],
        'item_count' => 3,
        'totals' => ['subtotal' => 74000, 'discount' => 5000, 'service' => 0, 'tax' => 7590, 'total' => 76590, 'due' => 76590],
        'tax_name' => 'PPN',
        'payment' => ['method' => '', 'label' => '', 'paid' => 0, 'change' => 0],
        'customer' => 'Bu Rina',
        'cashier' => 'Sari',
    ], $override);
}

test('admin menyimpan pengaturan layar pelanggan beserta banner', function () {
    [$store, $admin] = cdShop();

    $this->actingAs($admin)
        ->post('/pos/customer-display', cdForm(['banners' => [UploadedFile::fake()->image('promo.jpg', 1920, 1080)]]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $store->refresh();
    expect(CustomerDisplay::enabled($store))->toBeTrue()
        ->and($store->settings['customer_display_welcome'])->toBe('Halo, selamat datang')
        ->and($store->settings['customer_display_banner_seconds'])->toBe(8)
        ->and($store->settings['customer_display_color'])->toBe('#0f766e')
        ->and($store->settings['customer_display_banners'])->toHaveCount(1)
        ->and($store->settings['customer_display_token'])->toMatch('/^[a-z0-9]{32}$/');

    Storage::disk('public')->assertExists($store->settings['customer_display_banners'][0]);

    $config = CustomerDisplay::screenConfig($store);
    expect($config['banner_urls'])->toHaveCount(1)
        ->and($config['welcome'])->toBe('Halo, selamat datang')
        ->and($config['banner_seconds'])->toBe(8);
});

test('admin memilih tata letak layar dan pilihan yang tidak dikenal ditolak', function () {
    [$store, $admin] = cdShop();

    // Belum pernah memilih: gaya minimarket (promo kiri, belanjaan kanan).
    expect(CustomerDisplay::screenConfig($store)['layout'])->toBe('minimarket');

    foreach (CustomerDisplay::LAYOUTS as $layout) {
        $this->actingAs($admin)->post('/pos/customer-display', cdForm(['layout' => $layout]))->assertSessionHasNoErrors();
        expect(CustomerDisplay::screenConfig($store->refresh())['layout'])->toBe($layout)
            ->and(CustomerDisplay::settingsPayload($store)['layout'])->toBe($layout);
    }

    $this->actingAs($admin)->post('/pos/customer-display', cdForm(['layout' => 'ngawur']))->assertSessionHasErrors('layout');
    expect(CustomerDisplay::screenConfig($store->refresh())['layout'])->toBe('fokus');

    // Form lama tanpa kolom tata letak tidak mengubah pilihan yang sudah ada.
    $this->actingAs($admin)->post('/pos/customer-display', cdForm())->assertSessionHasNoErrors();
    expect(CustomerDisplay::screenConfig($store->refresh())['layout'])->toBe('fokus');
});

test('banner bisa dihapus dan jumlahnya dibatasi', function () {
    [$store, $admin] = cdShop();

    $this->actingAs($admin)->post('/pos/customer-display', cdForm([
        'banners' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')],
    ]))->assertSessionHasNoErrors();

    $paths = $store->refresh()->settings['customer_display_banners'];
    expect($paths)->toHaveCount(2);

    $this->actingAs($admin)->post('/pos/customer-display', cdForm(['remove_banners' => [basename($paths[0])]]))
        ->assertSessionHasNoErrors();

    $left = $store->refresh()->settings['customer_display_banners'];
    expect($left)->toBe([$paths[1]]);
    Storage::disk('public')->assertMissing($paths[0]);

    $tooMany = array_map(fn ($i) => UploadedFile::fake()->image("x{$i}.jpg"), range(1, CustomerDisplay::MAX_BANNERS));
    $this->actingAs($admin)->post('/pos/customer-display', cdForm(['banners' => $tooMany]))
        ->assertSessionHasErrors('banners');
    expect($store->refresh()->settings['customer_display_banners'])->toBe([$paths[1]]);
});

test('kasir boleh membuka halaman tetapi tidak boleh mengubah pengaturan', function () {
    [$store, , $cashier] = cdShop();

    $this->actingAs($cashier)->get('/pos/customer-display')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('CustomerDisplay/Settings')->where('canManage', false));

    $this->actingAs($cashier)->post('/pos/customer-display', cdForm())->assertForbidden();
    $this->actingAs($cashier)->post('/pos/customer-display/regenerate')->assertForbidden();

    expect($store->refresh()->settings)->not->toHaveKey('customer_display_welcome');
});

test('fitur dinyalakan dan dimatikan lewat Pengaturan Fitur, bukan dari halaman Layar Pelanggan', function () {
    [$store, $admin] = cdShop([]);

    // Belum dinyalakan: halaman hanya memberi petunjuk, pengaturan tidak bisa disimpan, menu tersembunyi.
    $this->actingAs($admin)->get('/pos/customer-display')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('display.enabled', false)->where('customer_display_enabled', false));
    $this->actingAs($admin)->post('/pos/customer-display', cdForm())->assertNotFound();
    $this->actingAs($admin)->post('/pos/customer-display/regenerate')->assertNotFound();
    expect(CustomerDisplay::posConfig($store->refresh()))->toBeNull();

    // Kiriman "enabled" dari halaman Layar Pelanggan tidak punya pengaruh apa pun.
    $this->actingAs($admin)->post('/pos/customer-display', cdForm(['enabled' => true]));
    expect(CustomerDisplay::enabled($store->refresh()))->toBeFalse();

    // Dinyalakan di Pengaturan → Fitur.
    $this->actingAs($admin)->put('/settings/features/customer_display', ['enabled' => true])
        ->assertRedirect()
        ->assertSessionHas('success');
    expect(CustomerDisplay::enabled($store->refresh()))->toBeTrue();

    $this->actingAs($admin)->get('/pos/customer-display')
        ->assertInertia(fn ($page) => $page->where('display.enabled', true)->where('customer_display_enabled', true));
    $this->actingAs($admin)->post('/pos/customer-display', cdForm())->assertSessionHasNoErrors();
    $token = $store->refresh()->settings['customer_display_token'];
    $this->getJson("/layar/{$token}/state")->assertOk();

    // Dimatikan lagi: tautan langsung mati (tanpa menunggu cache), pengaturan tampilan tetap tersimpan.
    $this->actingAs($admin)->put('/settings/features/customer_display', ['enabled' => false])->assertSessionHas('success');
    $store->refresh();
    expect(CustomerDisplay::enabled($store))->toBeFalse()
        ->and($store->settings['customer_display_welcome'])->toBe('Halo, selamat datang');
    $this->getJson("/layar/{$token}/state")->assertNotFound();

    // Dinyalakan lagi: tautan yang sama hidup kembali.
    $this->actingAs($admin)->put('/settings/features/customer_display', ['enabled' => true]);
    $this->getJson("/layar/{$token}/state")->assertOk();
});

test('Layar Pelanggan terdaftar di katalog Fitur Tambahan dan bisa dinyalakan di semua mode tampilan', function () {
    [$store] = cdShop([]);

    $card = collect(\App\Support\OptionalFeatures::forFrontend($store))
        ->firstWhere('key', 'pelanggan')['features'];
    $card = collect($card)->firstWhere('key', 'customer_display');

    expect($card)->not->toBeNull()
        ->and($card['active'])->toBeFalse()
        ->and($card['toggleable'])->toBeTrue()
        ->and($card['needs_upgrade'])->toBeFalse()
        ->and($card['in_use'])->toBeFalse();

    \App\Support\OptionalFeatures::enable($store, 'customer_display');
    expect(\App\Support\OptionalFeatures::isActive($store->refresh(), 'customer_display'))->toBeTrue();
});

test('layar publik menampilkan keranjang yang dikirim POS', function () {
    [$store, $admin, $cashier] = cdShop();
    $this->actingAs($admin)->post('/pos/customer-display', cdForm());
    $token = $store->refresh()->settings['customer_display_token'];

    $this->actingAs($cashier)->postJson('/pos/customer-display/state', ['state' => cdState()])
        ->assertOk()
        ->assertJson(['ok' => true, 'enabled' => true, 'remote' => false]);

    auth()->logout();

    $this->get("/layar/{$token}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('CustomerDisplay/Screen')
            ->where('config.store_name', 'Kedai Kopi Senja')
            ->where('config.welcome', 'Halo, selamat datang')
            ->where('initialState.phase', 'cart')
            ->where('initialState.items.0.name', 'Kopi Susu Aren')
        );

    $this->getJson("/layar/{$token}/state")
        ->assertOk()
        ->assertJsonPath('state.phase', 'cart')
        ->assertJsonPath('state.totals.total', 76590)
        ->assertJsonPath('state.items.1.discount', 5000)
        ->assertJsonPath('ver', 1700000000123);

    // Tidak ada perubahan sejak versi itu: isi keranjang tidak dikirim ulang.
    $this->getJson("/layar/{$token}/state?since=1700000000123")
        ->assertOk()
        ->assertJsonPath('same', true)
        ->assertJsonPath('state', null);
});

test('tiap kasir punya keadaan sendiri dan layar tanpa kode kasir mengikuti yang terakhir aktif', function () {
    [$store, $admin, $cashier] = cdShop();
    $this->actingAs($admin)->post('/pos/customer-display', cdForm());
    $token = $store->refresh()->settings['customer_display_token'];

    $this->actingAs($admin)->postJson('/pos/customer-display/state', ['state' => cdState(['ver' => 11, 'customer' => 'Dari admin'])]);
    $this->actingAs($cashier)->postJson('/pos/customer-display/state', ['state' => cdState(['ver' => 22, 'customer' => 'Dari kasir'])]);
    auth()->logout();

    $this->getJson("/layar/{$token}/state?k={$admin->id}")->assertJsonPath('state.customer', 'Dari admin');
    $this->getJson("/layar/{$token}/state?k={$cashier->id}")->assertJsonPath('state.customer', 'Dari kasir');
    $this->getJson("/layar/{$token}/state")->assertJsonPath('state.customer', 'Dari kasir');
});

test('layar yang memberi tanda hadir terlihat oleh POS', function () {
    [$store, $admin] = cdShop();
    $this->actingAs($admin)->post('/pos/customer-display', cdForm());
    $token = $store->refresh()->settings['customer_display_token'];

    auth()->logout();
    $this->getJson("/layar/{$token}/state?ping=1")->assertOk();

    $this->actingAs($admin)->postJson('/pos/customer-display/state', ['state' => cdState()])
        ->assertJson(['remote' => true]);
});

test('keadaan kiriman POS dirapikan dan dibatasi', function () {
    $state = CustomerDisplay::sanitizeState([
        'phase' => 'ngawur',
        'ver' => 5,
        'items' => array_fill(0, 400, ['name' => str_repeat('a', 500), 'qty' => -3, 'total' => 'abc', 'html' => '<script>']),
        'totals' => ['total' => '1500.456', 'asing' => 9],
        'payment' => ['method' => 'cash', 'label' => 'Tunai', 'paid' => 2000, 'change' => 500],
        'rahasia' => 'tidak boleh ikut',
    ]);

    expect($state['phase'])->toBe('idle')
        ->and($state['items'])->toHaveCount(CustomerDisplay::MAX_ITEMS)
        ->and(strlen($state['items'][0]['name']))->toBe(120)
        ->and($state['items'][0]['qty'])->toBe(0.0)
        ->and($state['items'][0]['total'])->toBe(0.0)
        ->and($state['items'][0])->not->toHaveKey('html')
        ->and($state['totals']['total'])->toBe(1500.46)
        ->and($state['totals'])->not->toHaveKey('asing')
        ->and($state)->not->toHaveKey('rahasia')
        ->and($state['payment']['change'])->toBe(500.0);
});

test('tautan tidak berlaku saat fitur dimatikan, token salah, atau token diganti', function () {
    [$store, $admin] = cdShop();
    $this->actingAs($admin)->post('/pos/customer-display', cdForm());
    $token = $store->refresh()->settings['customer_display_token'];

    $this->getJson("/layar/{$token}/state")->assertOk();
    $this->getJson('/layar/'.str_repeat('x', 32).'/state')->assertNotFound();
    $this->getJson('/layar/bukan-token/state')->assertNotFound();

    // Token diganti: tautan lama mati, tautan baru hidup.
    $this->actingAs($admin)->post('/pos/customer-display/regenerate')->assertRedirect();
    $newToken = $store->refresh()->settings['customer_display_token'];
    expect($newToken)->not->toBe($token);
    $this->getJson("/layar/{$token}/state")->assertNotFound();
    $this->getJson("/layar/{$newToken}/state")->assertOk();

    // Fitur dimatikan di Pengaturan → Fitur: layar diberi tahu, POS berhenti mengirim.
    $this->actingAs($admin)->put('/settings/features/customer_display', ['enabled' => false]);
    $this->getJson("/layar/{$newToken}/state")->assertNotFound();
    $this->actingAs($admin)->postJson('/pos/customer-display/state', ['state' => cdState()])
        ->assertJson(['ok' => false, 'enabled' => false]);

    auth()->logout();
    $this->get("/layar/{$newToken}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('CustomerDisplay/Screen')->where('config', null));
});

test('versi pengaturan berubah saat pengaturan disimpan supaya layar memuat ulang', function () {
    [$store, $admin] = cdShop();
    $this->actingAs($admin)->post('/pos/customer-display', cdForm());
    $token = $store->refresh()->settings['customer_display_token'];

    $before = $this->getJson("/layar/{$token}/state")->json('config');

    $this->actingAs($admin)->post('/pos/customer-display', cdForm(['welcome' => 'Promo akhir tahun']));
    $after = $this->getJson("/layar/{$token}/state")->json('config');

    expect($before)->not->toBe($after)->and($after)->toBe(CustomerDisplay::version($store->refresh()));
});

test('halaman POS menerima konfigurasi layar pelanggan hanya saat fitur aktif', function () {
    [$store, $admin] = cdShop([]);

    expect(CustomerDisplay::posConfig($store))->toBeNull();

    $this->actingAs($admin)->put('/settings/features/customer_display', ['enabled' => true]);
    $config = CustomerDisplay::posConfig($store->refresh());

    expect($config['url'])->toEndWith('/layar/'.$store->settings['customer_display_token'])
        ->and($config['channel'])->toBe('kasir-layar-'.$store->settings['customer_display_token']);
});
