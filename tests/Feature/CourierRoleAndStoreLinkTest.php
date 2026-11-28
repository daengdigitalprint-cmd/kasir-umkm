<?php

/*
 * Kurir & tautan toko.
 *
 * - Peran Kurir hanya membuka Tugas Antar (/kurir): melihat pengantaran miliknya dan yang belum
 *   punya kurir, menekan "Mulai antar" lalu "Sampai" dengan foto bukti paket diterima.
 * - Pemilik toko bisa mengubah tautan toko (/antar/{slug}); tautan lama dialihkan ke yang baru.
 */

use App\Models\DeliveryOrder;
use App\Models\Store;
use App\Models\StoreSlugRedirect;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
});

/** @return array{store: Store, admin: User, cashier: User, courier: User, other: User} */
function kurirShop(?string $slug = null): array
{
    $plan = \App\Models\SubscriptionPlan::query()->firstOrCreate(
        ['slug' => 'starter'],
        ['name' => 'Paket Starter', 'price' => 0, 'billing_cycle' => 'monthly', 'is_active' => true],
    );

    $store = Store::query()->create([
        'name' => 'Ayam Geprek Bu Ani',
        'slug' => $slug ?? 'toko-'.uniqid(),
        'is_active' => true,
        'is_subscription_active' => true,
        'subscription_plan_id' => $plan->id,
        'subscription_end' => now()->addDay(),
        'settings' => [
            'delivery_enabled' => true,
            'delivery_self_order_enabled' => true,
            'delivery_default_fee' => 8000,
            'plan_unlocked_modules' => ['delivery'],
        ],
    ]);

    $member = function (string $name, string $role) use ($store): User {
        $user = User::factory()->create([
            'store_id' => $store->id,
            'role' => in_array($role, ['admin', 'courier'], true) ? $role : 'cashier',
            'name' => $name,
            'email_verified_at' => now(),
        ]);
        $user->stores()->attach($store->id, ['role' => $role]);

        return $user;
    };

    return [
        'store' => $store,
        'admin' => $member('Bu Ani', 'admin'),
        'cashier' => $member('Kasir Sari', 'cashier'),
        'courier' => $member('Mas Joko', 'courier'),
        'other' => $member('Mas Budi', 'courier'),
    ];
}

function kurirDelivery(Store $store, User $cashier, array $attrs = []): DeliveryOrder
{
    $transaction = Transaction::query()->create([
        'store_id' => $store->id,
        'user_id' => $cashier->id,
        'transaction_number' => 'TRX-'.Str::upper(Str::random(8)),
        'subtotal' => 30000,
        'total_amount' => 38000,
        'delivery_fee' => 8000,
        'amount_paid' => 38000,
        'payment_method' => 'cash',
        'payment_status' => 'paid',
        'status' => 'completed',
    ]);

    return DeliveryOrder::query()->create(array_merge([
        'store_id' => $store->id,
        'transaction_id' => $transaction->id,
        'recipient_name' => 'Pak Rahmat',
        'phone' => '081234567890',
        'address' => 'Jl. Pettarani No. 12, Makassar',
        'delivery_fee' => 8000,
        'status' => DeliveryOrder::STATUS_PREPARING,
    ], $attrs));
}

// ───────────────────────── Kurir ─────────────────────────

it('membuka dashboard sebagai kurir langsung dialihkan ke Tugas Antar', function () {
    $shop = kurirShop();

    $this->actingAs($shop['courier'])->get('/dashboard')->assertRedirect(route('courier.index'));
});

it('kurir tidak bisa membuka menu Pengantaran kasir, dan kasir tidak bisa membuka halaman kurir', function () {
    $shop = kurirShop();

    $this->actingAs($shop['courier'])->get('/deliveries')->assertRedirect();
    $this->actingAs($shop['cashier'])->get('/kurir')->assertRedirect(route('dashboard'));
});

it('menugaskan nama yang sama dengan akun kurir menautkan pengantaran ke akun itu', function () {
    $shop = kurirShop();
    $order = kurirDelivery($shop['store'], $shop['cashier']);

    $this->actingAs($shop['cashier'])
        ->patch("/deliveries/{$order->id}/courier", ['courier_name' => 'mas joko'])
        ->assertSessionHasNoErrors();

    expect($order->fresh()->courier_user_id)->toBe($shop['courier']->id);

    // Nama bebas (bukan akun) tetap hanya teks.
    $this->actingAs($shop['cashier'])->patch("/deliveries/{$order->id}/courier", ['courier_name' => 'Ojek Pangkalan']);
    expect($order->fresh()->courier_user_id)->toBeNull()
        ->and($order->fresh()->courier_name)->toBe('Ojek Pangkalan');
});

it('halaman kurir menampilkan tugasnya sendiri dan pengantaran tanpa kurir, bukan milik kurir lain', function () {
    $shop = kurirShop();
    $mine = kurirDelivery($shop['store'], $shop['cashier'], ['courier_name' => 'Mas Joko']);
    $open = kurirDelivery($shop['store'], $shop['cashier']);
    $others = kurirDelivery($shop['store'], $shop['cashier'], ['courier_name' => 'Mas Budi']);

    $this->actingAs($shop['courier'])->get('/kurir')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Courier/Index')
            ->has('mine', 1)->where('mine.0.id', $mine->id)
            ->has('open', 1)->where('open.0.id', $open->id)
            ->has('done', 0));

    expect($others->fresh()->courier_user_id)->toBe($shop['other']->id);
});

it('kurir mengambil pengantaran tanpa kurir, dan kurir kedua tidak bisa mengambilnya lagi', function () {
    $shop = kurirShop();
    $order = kurirDelivery($shop['store'], $shop['cashier']);

    $this->actingAs($shop['courier'])->post("/kurir/{$order->id}/ambil")->assertSessionHas('success');
    expect($order->fresh()->courier_user_id)->toBe($shop['courier']->id)
        ->and($order->fresh()->courier_name)->toBe('Mas Joko');

    $this->actingAs($shop['other'])->post("/kurir/{$order->id}/ambil")->assertSessionHas('error');
    expect($order->fresh()->courier_user_id)->toBe($shop['courier']->id);
});

it('kurir mulai antar lalu menekan sampai dengan foto bukti', function () {
    Storage::fake('public');
    $shop = kurirShop();
    $order = kurirDelivery($shop['store'], $shop['cashier'], ['courier_name' => 'Mas Joko']);

    $this->actingAs($shop['courier'])->post("/kurir/{$order->id}/berangkat")->assertSessionHas('success');
    expect($order->fresh()->status)->toBe(DeliveryOrder::STATUS_ON_THE_WAY)
        ->and($order->fresh()->dispatched_at)->not->toBeNull();

    $this->actingAs($shop['courier'])
        ->post("/kurir/{$order->id}/sampai", ['photo' => UploadedFile::fake()->image('bukti.jpg', 800, 600)])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->status)->toBe(DeliveryOrder::STATUS_DELIVERED)
        ->and($order->delivered_at)->not->toBeNull()
        ->and($order->delivered_by_user_id)->toBe($shop['courier']->id)
        ->and($order->proof_photo_path)->toStartWith('delivery-proofs/'.$shop['store']->id.'/');
    Storage::disk('public')->assertExists($order->proof_photo_path);

    // Kasir melihat bukti terima di menu Pengantaran.
    $this->actingAs($shop['cashier'])->get('/deliveries?status=delivered')
        ->assertInertia(fn ($page) => $page->where('orders.data.0.proof_url', fn ($url) => is_string($url) && str_contains($url, 'delivery-proofs/')));
});

it('sampai tanpa foto ditolak dan status tidak berubah', function () {
    $shop = kurirShop();
    $order = kurirDelivery($shop['store'], $shop['cashier'], ['courier_name' => 'Mas Joko', 'status' => DeliveryOrder::STATUS_ON_THE_WAY]);

    $this->actingAs($shop['courier'])->post("/kurir/{$order->id}/sampai", [])->assertSessionHasErrors('photo');
    $this->actingAs($shop['courier'])
        ->post("/kurir/{$order->id}/sampai", ['photo' => UploadedFile::fake()->create('catatan.pdf', 50, 'application/pdf')])
        ->assertSessionHasErrors('photo');

    expect($order->fresh()->status)->toBe(DeliveryOrder::STATUS_ON_THE_WAY);
});

it('kurir tidak bisa mengubah pengantaran milik kurir lain atau toko lain', function () {
    $shop = kurirShop();
    $others = kurirDelivery($shop['store'], $shop['cashier'], ['courier_name' => 'Mas Budi', 'status' => DeliveryOrder::STATUS_ON_THE_WAY]);

    $this->actingAs($shop['courier'])->post("/kurir/{$others->id}/berangkat")->assertForbidden();
    $this->actingAs($shop['courier'])
        ->post("/kurir/{$others->id}/sampai", ['photo' => UploadedFile::fake()->image('bukti.jpg')])
        ->assertForbidden();

    $foreign = kurirShop();
    $foreignOrder = kurirDelivery($foreign['store'], $foreign['cashier']);
    $this->actingAs($shop['courier'])->post("/kurir/{$foreignOrder->id}/ambil")->assertNotFound();

    expect($others->fresh()->status)->toBe(DeliveryOrder::STATUS_ON_THE_WAY);
});

it('admin toko bisa membuat akun kurir dengan PIN dari Tim & Akses', function () {
    $shop = kurirShop();

    expect(User::PIN_ONLY_ROLES)->toContain('courier');
    $shop['store']->forceFill(['cashier_login_mode' => 'pin'])->save();

    $this->actingAs($shop['admin'])
        ->post("/stores/{$shop['store']->slug}/members/create", [
            'login_method' => 'pin',
            'name' => 'Kurir Andi',
            'pin' => '482915',
            'role' => 'courier',
        ])
        ->assertSessionHasNoErrors();

    $andi = User::query()->where('name', 'Kurir Andi')->firstOrFail();
    expect($andi->role)->toBe('courier')
        ->and($andi->stores()->where('stores.id', $shop['store']->id)->first()->pivot->role)->toBe('courier');
});

// ───────────────────────── Tautan toko ─────────────────────────

it('admin mengubah tautan toko; tautan lama dialihkan ke yang baru', function () {
    $shop = kurirShop('idea');

    $this->actingAs($shop['admin'])
        ->patch('/deliveries/link', ['slug' => 'Ayam Geprek Bu Ani!'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    expect($shop['store']->fresh()->slug)->toBe('ayam-geprek-bu-ani');
    expect(StoreSlugRedirect::query()->where('old_slug', 'idea')->value('store_id'))->toBe($shop['store']->id);

    $this->get('/antar/ayam-geprek-bu-ani')->assertOk();
    $this->get('/antar/idea')->assertRedirect('/antar/ayam-geprek-bu-ani')->assertStatus(301);
    $this->get('/antar/idea/status/abc123')->assertRedirect('/antar/ayam-geprek-bu-ani/status/abc123');
    $this->get('/antar/tidak-ada')->assertNotFound();
});

it('tautan yang dipakai toko lain (termasuk tautan lamanya) ditolak', function () {
    $a = kurirShop('toko-a');
    $b = kurirShop('toko-b');

    $this->actingAs($a['admin'])->patch('/deliveries/link', ['slug' => 'toko-b'])->assertSessionHasErrors('slug');

    // Toko B pindah ke tautan baru: tautan lamanya tetap miliknya, tidak bisa diambil toko A.
    $this->actingAs($b['admin'])->patch('/deliveries/link', ['slug' => 'toko-b-baru'])->assertSessionHasNoErrors();
    $this->actingAs($a['admin'])->patch('/deliveries/link', ['slug' => 'toko-b'])->assertSessionHasErrors('slug');
    expect($a['store']->fresh()->slug)->toBe('toko-a');

    // Toko B boleh kembali ke tautan lamanya sendiri.
    $this->actingAs($b['admin'])->patch('/deliveries/link', ['slug' => 'toko-b'])->assertSessionHasNoErrors();
    expect($b['store']->fresh()->slug)->toBe('toko-b');
    expect(StoreSlugRedirect::query()->where('old_slug', 'toko-b')->exists())->toBeFalse();
    $this->get('/antar/toko-b-baru')->assertRedirect('/antar/toko-b');
});

it('tautan terlalu pendek ditolak, dan kasir tidak boleh mengubah tautan', function () {
    $shop = kurirShop('idea');

    $this->actingAs($shop['admin'])->patch('/deliveries/link', ['slug' => 'ab'])->assertSessionHasErrors('slug');
    $this->actingAs($shop['admin'])->patch('/deliveries/link', ['slug' => '!!!'])->assertSessionHasErrors('slug');
    $this->actingAs($shop['cashier'])->patch('/deliveries/link', ['slug' => 'tautan-baru'])->assertForbidden();

    expect($shop['store']->fresh()->slug)->toBe('idea');
});
