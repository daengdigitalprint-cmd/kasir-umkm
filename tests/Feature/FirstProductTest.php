<?php

use App\Models\Store;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\SampleProducts;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function pemilikTokoBaru(string $businessType = 'general', ?SubscriptionPlan $plan = null): User
{
    $store = Store::query()->create(array_filter([
        'name' => 'Toko '.ucfirst($businessType),
        'slug' => $businessType.'-pertama-'.uniqid(),
        'business_type' => $businessType,
        'settings' => [],
        'is_active' => true,
        'is_subscription_active' => true,
        'subscription_plan_id' => $plan?->id,
        'subscription_end' => $plan ? now()->addYear() : null,
    ], fn ($v) => $v !== null));
    $user = User::factory()->create(['store_id' => $store->id, 'role' => 'admin', 'email_verified_at' => now()]);
    $store->members()->attach($user->id, ['role' => 'admin']);

    return $user;
}

it('membuat produk cepat dari nama dan harga lalu membuka kasir', function () {
    $user = pemilikTokoBaru();

    $this->actingAs($user)
        ->post(route('products.quick'), ['name' => 'Es Teh Manis', 'price' => 5000])
        ->assertRedirect(route('pos.index'))
        ->assertSessionHas('success');

    $product = $user->store->products()->sole();
    expect($product->name)->toBe('Es Teh Manis')
        ->and((float) $product->price)->toBe(5000.0)
        ->and($product->unit)->toBe('pcs')
        // Stok tanpa batas supaya bisa langsung dijual di kasir.
        ->and((bool) $product->unlimited_stock)->toBeTrue()
        ->and((bool) $product->track_stock)->toBeFalse()
        ->and((bool) $product->is_active)->toBeTrue();
});

it('memakai satuan bawaan jenis usaha untuk produk cepat', function () {
    $user = pemilikTokoBaru('fnb');

    $this->actingAs($user)->post(route('products.quick'), ['name' => 'Nasi Goreng', 'price' => 20000]);

    expect($user->store->products()->sole()->unit)->toBe('porsi');
});

it('menolak produk cepat tanpa nama atau harga', function () {
    $user = pemilikTokoBaru();

    $this->actingAs($user)
        ->post(route('products.quick'), ['name' => '', 'price' => ''])
        ->assertSessionHasErrors(['name', 'price']);

    expect($user->store->products()->count())->toBe(0);
});

it('mengarahkan apotek ke formulir lengkap karena golongan obat wajib', function () {
    $user = pemilikTokoBaru('pharmacy');

    $this->actingAs($user)
        ->post(route('products.quick'), ['name' => 'Paracetamol', 'price' => 5000])
        ->assertRedirect(route('products.create'));

    expect($user->store->products()->count())->toBe(0);
});

it('mengisi produk contoh sesuai jenis usaha tanpa menggandakannya', function () {
    $user = pemilikTokoBaru('fnb');
    $jumlah = count(SampleProducts::forType('fnb'));

    $this->actingAs($user)
        ->post(route('products.sample-starter'))
        ->assertRedirect(route('pos.index'))
        ->assertSessionHas('success');

    $products = $user->store->products()->get();
    expect($products)->toHaveCount($jumlah)
        ->and($products->every(fn ($p) => $p->unlimited_stock && $p->product_category_id !== null))->toBeTrue();

    // Kedua kalinya tidak menambah apa-apa.
    $this->actingAs($user)->post(route('products.sample-starter'))->assertSessionHas('info');
    expect($user->store->products()->count())->toBe($jumlah);
});

it('tidak melewati batas produk paket gratis saat mengisi contoh', function () {
    $starter = SubscriptionPlan::query()->create([
        'name' => 'Starter', 'slug' => 'starter', 'price' => 0, 'duration_days' => 0,
        'max_products' => 3, 'is_active' => true,
    ]);
    $user = pemilikTokoBaru('retail', $starter);

    $this->actingAs($user)->post(route('products.sample-starter'));

    expect($user->store->products()->count())->toBe(3);
});

it('tidak menyediakan produk contoh untuk jenis usaha tanpa daftar', function () {
    $user = pemilikTokoBaru('laundry');

    $this->actingAs($user)
        ->post(route('products.sample-starter'))
        ->assertSessionHas('error');

    expect($user->store->products()->count())->toBe(0);
});

it('mengirim data produk pertama ke dashboard', function () {
    $user = pemilikTokoBaru('bakery');

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('store.products_count', 0)
            ->where('store.quick_product_enabled', true)
            ->where('store.sample_products_available', true)
            ->where('store.quick_product_unit', 'pcs'));
});

it('setiap kategori produk contoh ada di katalog jenis usahanya', function () {
    foreach (['general', 'retail', 'fnb', 'bakery'] as $type) {
        $categories = \App\Support\BusinessTypePresets::catalog($type)['categories'];
        $units = \App\Support\BusinessTypePresets::catalog($type)['units'];
        foreach (SampleProducts::forType($type) as $sample) {
            expect($categories)->toContain($sample['category'])
                ->and($units)->toContain($sample['unit']);
        }
    }
});

it('produk cepat bisa langsung dijual di kasir tanpa mengatur stok', function () {
    // Paket Gratis: tanpa kewajiban buka shift kasir (shift hanya wajib di paket berbayar/masa coba).
    $starter = SubscriptionPlan::query()->create([
        'name' => 'Starter', 'slug' => 'starter', 'price' => 0, 'duration_days' => 0,
        'max_products' => 30, 'is_active' => true,
    ]);
    $user = pemilikTokoBaru('general', $starter);
    $this->actingAs($user)->post(route('products.quick'), ['name' => 'Kopi Hitam', 'price' => 8000]);
    $product = $user->store->products()->sole();

    $this->actingAs($user)->postJson('/pos/process-payment', [
        'items' => [['product_id' => $product->id, 'quantity' => 3, 'modifiers' => []]],
        'payment_method' => 'cash',
        'amount_paid' => 30000,
    ])->assertOk()->assertJsonPath('success', true);

    expect($user->store->transactions()->where('status', 'completed')->count())->toBe(1)
        ->and((float) $user->store->transactions()->value('total_amount'))->toBe(24000.0);
});
