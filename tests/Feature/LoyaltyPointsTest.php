<?php

use App\Models\Customer;
use App\Models\LoyaltyReward;
use App\Models\Store;
use App\Models\SubscriptionPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\LoyaltyService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @return array{store: Store, user: User}
 */
function loyaltyStore(array $loyalty = []): array
{
    $store = Store::query()->create([
        'name' => 'Toko Loyalitas',
        'slug' => 'toko-loyalitas-'.uniqid(),
        'is_active' => true,
        'currency' => 'IDR',
        'settings' => ['loyalty' => array_merge([
            'enabled' => true,
            'rupiah_per_point' => 10000,
            'expiry_months' => 12,
            'expiry_warn_days' => 30,
        ], $loyalty)],
    ]);

    $user = User::factory()->create([
        'store_id' => $store->id,
        'role' => 'admin',
        'email_verified_at' => now(),
    ]);

    return ['store' => $store, 'user' => $user];
}

function loyaltyCustomer(Store $store): Customer
{
    return $store->customers()->create(['name' => 'Budi']);
}

test('poin diperoleh dari nilai transaksi sesuai aturan', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    $customer = loyaltyCustomer($store);

    $transaction = Transaction::query()->create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'user_id' => $user->id,
        'status' => 'completed',
        'payment_method' => 'cash',
        'subtotal' => 55000,
        'total_amount' => 55000,
        'amount_paid' => 55000,
        'change_amount' => 0,
    ]);

    $earned = app(LoyaltyService::class)->earnFromTransaction($transaction);

    // 55.000 / 10.000 = 5 poin (dibulatkan ke bawah)
    expect($earned)->toBe(5);
    expect($customer->fresh()->points_balance)->toBe(5);
    expect($customer->pointLedgers()->where('type', 'earn')->count())->toBe(1);
});

test('poin tidak diperoleh saat loyalitas nonaktif', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore(['enabled' => false]);
    $customer = loyaltyCustomer($store);

    $transaction = Transaction::query()->create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'user_id' => $user->id,
        'status' => 'completed',
        'payment_method' => 'cash',
        'subtotal' => 55000,
        'total_amount' => 55000,
        'amount_paid' => 55000,
        'change_amount' => 0,
    ]);

    expect(app(LoyaltyService::class)->earnFromTransaction($transaction))->toBe(0);
    expect($customer->fresh()->points_balance)->toBe(0);
});

test('penukaran hadiah berhasil saat saldo cukup', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    $service = app(LoyaltyService::class);
    $service->earn($customer, 500, 'earn', 'seed');

    $reward = LoyaltyReward::query()->create([
        'store_id' => $store->id,
        'name' => 'Voucher 10rb',
        'type' => 'voucher',
        'points_cost' => 300,
        'voucher_value' => 10000,
        'stock' => 5,
        'is_active' => true,
    ]);

    $redemption = $service->redeem($customer->fresh(), $reward, $user->id);

    expect($redemption->points_spent)->toBe(300);
    expect($redemption->voucher_code)->not->toBeNull();
    expect($customer->fresh()->points_balance)->toBe(200);
    expect($reward->fresh()->stock)->toBe(4);
    expect($reward->fresh()->redeemed_count)->toBe(1);
});

test('penukaran ditolak saat saldo tidak cukup', function () {
    ['store' => $store] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    app(LoyaltyService::class)->earn($customer, 100, 'earn', 'seed');

    $reward = LoyaltyReward::query()->create([
        'store_id' => $store->id,
        'name' => 'Voucher mahal',
        'type' => 'voucher',
        'points_cost' => 300,
        'voucher_value' => 10000,
        'stock' => 5,
        'is_active' => true,
    ]);

    expect(fn () => app(LoyaltyService::class)->redeem($customer->fresh(), $reward))
        ->toThrow(RuntimeException::class);

    expect($customer->fresh()->points_balance)->toBe(100);
    expect($reward->fresh()->stock)->toBe(5);
});

test('penukaran ditolak saat stok hadiah habis', function () {
    ['store' => $store] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    app(LoyaltyService::class)->earn($customer, 500, 'earn', 'seed');

    $reward = LoyaltyReward::query()->create([
        'store_id' => $store->id,
        'name' => 'Voucher habis',
        'type' => 'voucher',
        'points_cost' => 100,
        'voucher_value' => 10000,
        'stock' => 0,
        'is_active' => true,
    ]);

    expect(fn () => app(LoyaltyService::class)->redeem($customer->fresh(), $reward))
        ->toThrow(RuntimeException::class);
});

test('poin kadaluarsa dihitung otomatis', function () {
    ['store' => $store] = loyaltyStore(['expiry_months' => 12]);
    $customer = loyaltyCustomer($store);
    $service = app(LoyaltyService::class);
    $ledger = $service->earn($customer, 200, 'earn', 'seed');

    // Paksa baris ledger sudah kadaluarsa.
    $ledger->forceFill(['expires_at' => now()->subDay()])->save();

    $expired = $service->expirePointsForStore($store);

    expect($expired)->toBe(200);
    expect($customer->fresh()->points_balance)->toBe(0);
    expect($customer->pointLedgers()->where('type', 'expire')->count())->toBe(1);
});

test('penyesuaian negatif tidak boleh membuat saldo negatif', function () {
    ['store' => $store] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    app(LoyaltyService::class)->earn($customer, 50, 'earn', 'seed');

    expect(fn () => app(LoyaltyService::class)->adjust($customer->fresh(), -100, 'koreksi'))
        ->toThrow(RuntimeException::class);

    expect($customer->fresh()->points_balance)->toBe(50);
});

test('baris ledger memiliki hash integritas yang valid', function () {
    ['store' => $store] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    $ledger = app(LoyaltyService::class)->earn($customer, 100, 'earn', 'seed');

    expect($ledger->fresh()->hasValidIntegrity())->toBeTrue();
});

test('panel admin loyalitas menampilkan statistik akurat', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    app(LoyaltyService::class)->earn($customer, 300, 'earn', 'seed');

    $this->actingAs($user)
        ->get('/loyalty')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Loyalty/Index')
            ->where('stats.total_circulating', 300)
            ->where('stats.total_earned', 300)
            ->where('stats.members_with_points', 1)
        );
});

test('endpoint redeem admin memotong saldo poin pelanggan', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    app(LoyaltyService::class)->earn($customer, 500, 'earn', 'seed');

    $reward = LoyaltyReward::query()->create([
        'store_id' => $store->id,
        'name' => 'Voucher 20rb',
        'type' => 'voucher',
        'points_cost' => 200,
        'voucher_value' => 20000,
        'stock' => null,
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->post('/loyalty/redeem', [
            'customer_id' => $customer->id,
            'reward_id' => $reward->id,
        ])
        ->assertRedirect();

    expect($customer->fresh()->points_balance)->toBe(300);
    expect($store->loyaltyRedemptions()->count())->toBe(1);
});

test('penukaran voucher memberi tahu kode voucher ke kasir', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    app(LoyaltyService::class)->earn($customer, 500, 'earn', 'seed');

    $reward = LoyaltyReward::query()->create([
        'store_id' => $store->id,
        'name' => 'Voucher 10rb',
        'type' => 'voucher',
        'points_cost' => 100,
        'voucher_value' => 10000,
        'stock' => null,
        'is_active' => true,
    ]);

    $response = $this->actingAs($user)->post('/loyalty/redeem', [
        'customer_id' => $customer->id,
        'reward_id' => $reward->id,
    ]);

    $code = $store->loyaltyRedemptions()->first()->voucher_code;
    expect($code)->toStartWith('RWD-');
    $response->assertSessionHas('success', "Penukaran hadiah berhasil. Kode voucher: {$code}");
    expect($customer->pointLedgers()->where('type', 'redeem')->first()->description)->toContain($code);

    $this->actingAs($user)
        ->get("/customers/{$customer->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('loyalty.vouchers.0.code', $code)
            ->where('loyalty.vouchers.0.voucher_value', 10000)
        );
});

test('preview voucher di POS mengembalikan nilai tanpa mengubah status', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    $service = app(LoyaltyService::class);
    $service->earn($customer, 300, 'earn', 'seed');

    $reward = LoyaltyReward::query()->create([
        'store_id' => $store->id,
        'name' => 'Voucher 10rb',
        'type' => 'voucher',
        'points_cost' => 100,
        'voucher_value' => 10000,
        'stock' => null,
        'is_active' => true,
    ]);

    $redemption = $service->redeem($customer->fresh(), $reward, $user->id);

    $this->actingAs($user)
        ->postJson('/pos/loyalty-voucher-preview', ['code' => $redemption->voucher_code])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('voucher.value', 10000)
        ->assertJsonPath('voucher.customer_name', 'Budi');

    // Preview tidak boleh menandai voucher terpakai.
    expect($redemption->fresh()->used_at)->toBeNull();
    expect($redemption->fresh()->status)->toBe('fulfilled');
});

test('preview voucher ditolak untuk kode yang tidak ditemukan', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();

    $this->actingAs($user)
        ->postJson('/pos/loyalty-voucher-preview', ['code' => 'RWD-TIDAK-ADA'])
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Kode voucher tidak ditemukan.');
});

test('preview voucher ditolak untuk kode yang sudah pernah dipakai', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    $service = app(LoyaltyService::class);
    $service->earn($customer, 300, 'earn', 'seed');

    $reward = LoyaltyReward::query()->create([
        'store_id' => $store->id,
        'name' => 'Voucher 10rb',
        'type' => 'voucher',
        'points_cost' => 100,
        'voucher_value' => 10000,
        'stock' => null,
        'is_active' => true,
    ]);

    $redemption = $service->redeem($customer->fresh(), $reward, $user->id);
    $redemption->forceFill(['used_at' => now(), 'status' => 'fulfilled'])->save();

    $this->actingAs($user)
        ->postJson('/pos/loyalty-voucher-preview', ['code' => $redemption->voucher_code])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Kode voucher sudah pernah dipakai.');
});

test('hadiah lintas toko ditolak saat di-toggle', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    ['store' => $otherStore] = loyaltyStore();

    $reward = LoyaltyReward::query()->create([
        'store_id' => $otherStore->id,
        'name' => 'Voucher toko lain',
        'type' => 'voucher',
        'points_cost' => 100,
        'voucher_value' => 5000,
        'stock' => null,
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->patch("/loyalty/rewards/{$reward->id}/toggle")
        ->assertForbidden();

    expect($reward->fresh()->is_active)->toBeTrue();
});

test('hadiah tipe voucher wajib memiliki nilai voucher', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();

    $this->actingAs($user)
        ->post('/loyalty/rewards', [
            'name' => 'Voucher kosong',
            'type' => 'voucher',
            'points_cost' => 100,
        ])
        ->assertSessionHasErrors('voucher_value');

    expect($store->loyaltyRewards()->count())->toBe(0);
});

test('rute loyalitas diblokir untuk paket starter', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();

    $plan = SubscriptionPlan::query()->create([
        'name' => 'Starter',
        'slug' => 'starter',
        'price' => 0,
        'duration_days' => 30,
        'is_active' => true,
    ]);

    $store->forceFill([
        'subscription_plan_id' => $plan->id,
        'is_subscription_active' => true,
        'subscription_end' => now()->addDays(30),
    ])->save();

    $this->actingAs($user)
        ->get('/loyalty')
        ->assertRedirect(route('dashboard'));
});

test('void transaksi membatalkan poin yang diperoleh pelanggan', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    $customer = loyaltyCustomer($store);

    $transaction = Transaction::query()->create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'user_id' => $user->id,
        'status' => 'completed',
        'payment_method' => 'cash',
        'subtotal' => 55000,
        'total_amount' => 55000,
        'amount_paid' => 55000,
        'change_amount' => 0,
    ]);

    $service = app(LoyaltyService::class);
    expect($service->earnFromTransaction($transaction))->toBe(5);

    $reversed = $service->reverseEarnedPoints($transaction, 'Pembatalan poin void transaksi #'.$transaction->transaction_number, $user->id);

    expect($reversed)->toBe(5);
    expect($customer->fresh()->points_balance)->toBe(0);
    expect($customer->fresh()->points_earned_total)->toBe(0);

    $adjust = $customer->pointLedgers()->where('type', 'adjust')->first();
    expect($adjust)->not->toBeNull();
    expect($adjust->hasValidIntegrity())->toBeTrue();

    // Panggilan kedua tidak mengulang pembatalan.
    expect($service->reverseEarnedPoints($transaction))->toBe(0);
    expect($customer->fresh()->points_balance)->toBe(0);
});

test('notifikasi loyalitas bisa difilter per jenis dan status belum dibaca', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    $customer = loyaltyCustomer($store);
    $service = app(LoyaltyService::class);
    $service->earn($customer, 100, 'earn', 'seed');
    $service->earn($customer, 50, 'earn', 'seed');
    $service->broadcastPromo($store, 'Double poin', 'Akhir pekan ini.');
    $store->loyaltyNotifications()->where('type', 'promo')->update(['read_at' => now()]);

    $this->actingAs($user)
        ->get('/loyalty/notifications?type=promo')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Loyalty/Notifications')
            ->has('notifications.data', 1)
            ->where('filters.type', 'promo')
            ->where('typeCounts.points_earned', 2)
            ->where('unreadCount', 2));

    $this->actingAs($user)
        ->get('/loyalty/notifications?status=unread&type=tidak-valid')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('notifications.data', 2)
            ->where('filters.type', null)
            ->where('filters.status', 'unread'));
});

test('tandai semua notifikasi loyalitas dibaca hanya untuk toko sendiri', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    ['store' => $otherStore] = loyaltyStore();
    app(LoyaltyService::class)->earn(loyaltyCustomer($store), 100, 'earn', 'seed');
    app(LoyaltyService::class)->earn(loyaltyCustomer($otherStore), 100, 'earn', 'seed');

    $this->actingAs($user)
        ->post('/loyalty/notifications/read-all')
        ->assertRedirect();

    expect($store->loyaltyNotifications()->whereNull('read_at')->count())->toBe(0)
        ->and($otherStore->loyaltyNotifications()->whereNull('read_at')->count())->toBe(1);
});

test('struk PDF mencantumkan potongan voucher poin', function () {
    ['store' => $store, 'user' => $user] = loyaltyStore();
    $customer = loyaltyCustomer($store);

    $transaction = Transaction::query()->create([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'user_id' => $user->id,
        'status' => 'completed',
        'payment_method' => 'cash',
        'subtotal' => 47000,
        'tax_amount' => 3700,
        'total_amount' => 40700,
        'amount_paid' => 40700,
        'change_amount' => 0,
        'payment_details' => ['loyalty_voucher' => ['code' => 'RWD-TEST1234', 'amount' => 10000, 'redemption_id' => 1]],
    ]);
    $transaction->load(['items', 'store', 'user', 'customer']);

    $html = view('pdf.invoice', [
        'transaction' => $transaction,
        'store' => $store,
        'receipt' => App\Support\ReceiptSettings::payload($store),
    ])->render();

    expect($html)->toContain('Voucher poin')->toContain('- Rp 10.000');
});
