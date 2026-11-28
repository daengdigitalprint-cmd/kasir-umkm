<?php

/*
 * COD lewat kurir — dua langkah, masing-masing oleh yang memegang uangnya:
 * 1. Kurir saat sampai memilih "tunai diterima" (lunas, uang di kurir, belum masuk shift mana pun)
 *    atau "transfer/QRIS ke toko" (kasir memverifikasi lewat Terima pembayaran).
 * 2. Kasir menerima setoran tunai: transaksi masuk ke shift kas kasir, selisih dicatat per kurir.
 */

use App\Models\CashShift;
use App\Models\CourierSettlement;
use App\Models\DeliveryOrder;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use App\Support\DeliveryFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    Storage::fake('public');
});

/** @return array{store: Store, cashier: User, courier: User, other: User} */
function codShop(): array
{
    $plan = \App\Models\SubscriptionPlan::query()->firstOrCreate(
        ['slug' => 'starter'],
        ['name' => 'Paket Starter', 'price' => 0, 'billing_cycle' => 'monthly', 'is_active' => true],
    );

    $store = Store::query()->create([
        'name' => 'Ayam Geprek Bu Ani',
        'slug' => 'cod-'.uniqid(),
        'is_active' => true,
        'is_subscription_active' => true,
        'subscription_plan_id' => $plan->id,
        'subscription_end' => now()->addDay(),
        'settings' => [
            'delivery_enabled' => true,
            'delivery_self_order_enabled' => true,
            'plan_unlocked_modules' => ['delivery'],
        ],
    ]);

    $member = function (string $name, string $role) use ($store): User {
        $user = User::factory()->create([
            'store_id' => $store->id,
            'role' => $role === 'courier' ? 'courier' : 'cashier',
            'name' => $name,
            'email_verified_at' => now(),
        ]);
        $user->stores()->attach($store->id, ['role' => $role]);

        return $user;
    };

    return [
        'store' => $store,
        'cashier' => $member('Kasir Sari', 'cashier'),
        'courier' => $member('Mas Joko', 'courier'),
        'other' => $member('Mas Budi', 'courier'),
    ];
}

/** Pesanan pesan antar (dibuat pelanggan lewat tautan), sudah diantar kurir. */
function codOrder(array $shop, float $total = 50000, bool $selfOrderUnpaid = true, ?User $courier = null): DeliveryOrder
{
    $transaction = Transaction::query()->create([
        'store_id' => $shop['store']->id,
        'user_id' => $shop['cashier']->id,
        'transaction_number' => 'TRX-'.Str::upper(Str::random(8)),
        'subtotal' => $total - 8000,
        'total_amount' => $total,
        'delivery_fee' => 8000,
        'amount_paid' => $selfOrderUnpaid ? 0 : $total,
        'payment_method' => 'cash',
        'payment_status' => $selfOrderUnpaid ? 'pending' : 'paid',
        'status' => $selfOrderUnpaid ? 'pending' : 'completed',
        'order_status' => 'accepted',
        'payment_details' => $selfOrderUnpaid ? ['source' => DeliveryFeatures::SELF_ORDER_SOURCE] : [],
    ]);

    return DeliveryOrder::query()->create([
        'store_id' => $shop['store']->id,
        'transaction_id' => $transaction->id,
        'recipient_name' => 'Pak Rahmat',
        'phone' => '081234567890',
        'address' => 'Jl. Pettarani No. 12, Makassar',
        'delivery_fee' => 8000,
        'status' => DeliveryOrder::STATUS_ON_THE_WAY,
        'courier_name' => ($courier ?? $shop['courier'])->name,
    ]);
}

function codArrive($test, User $courier, DeliveryOrder $order, ?string $method)
{
    return $test->actingAs($courier)->post("/kurir/{$order->id}/sampai", array_filter([
        'photo' => UploadedFile::fake()->image('bukti.jpg'),
        'cod_method' => $method,
    ]));
}

function codShift(Store $store, User $user): CashShift
{
    return CashShift::query()->create(['store_id' => $store->id, 'user_id' => $user->id, 'opening_cash' => 0, 'opened_at' => now()]);
}

it('pesanan belum lunas tidak bisa ditandai sampai tanpa memilih cara bayar', function () {
    $shop = codShop();
    $order = codOrder($shop);

    codArrive($this, $shop['courier'], $order, null)->assertSessionHasErrors('cod_method');

    expect($order->fresh()->status)->toBe(DeliveryOrder::STATUS_ON_THE_WAY)
        ->and($order->fresh()->cod_status)->toBeNull();
});

it('daftar tugas kurir menandai pesanan pesan antar belum lunas sebagai perlu ditagih', function () {
    $shop = codShop();
    $unpaid = codOrder($shop, 50000);
    $paid = codOrder($shop, 30000, selfOrderUnpaid: false);

    $this->actingAs($shop['courier'])->get('/kurir')
        ->assertInertia(fn ($page) => $page
            ->where('mine', fn ($tasks) => collect($tasks)->firstWhere('id', $unpaid->id)['collect'] === true
                && collect($tasks)->firstWhere('id', $paid->id)['collect'] === false
                && collect($tasks)->firstWhere('id', $paid->id)['paid'] === true));
});

it('pesanan yang sudah lunas tidak perlu memilih cara bayar', function () {
    $shop = codShop();
    $order = codOrder($shop, selfOrderUnpaid: false);

    codArrive($this, $shop['courier'], $order, null)->assertSessionHasNoErrors();

    expect($order->fresh()->status)->toBe(DeliveryOrder::STATUS_DELIVERED)
        ->and($order->fresh()->cod_status)->toBeNull();
});

it('tunai diterima kurir: transaksi lunas tetapi belum masuk shift kasir mana pun', function () {
    $shop = codShop();
    $order = codOrder($shop, 52000);

    codArrive($this, $shop['courier'], $order, 'cash')->assertSessionHasNoErrors()->assertSessionHas('success');

    $order->refresh();
    $trx = $order->transaction;
    expect($order->status)->toBe(DeliveryOrder::STATUS_DELIVERED)
        ->and($order->cod_status)->toBe(DeliveryOrder::COD_CASH_HELD)
        ->and((float) $order->cod_amount)->toBe(52000.0)
        ->and($order->cod_collected_by)->toBe($shop['courier']->id)
        ->and($trx->payment_status)->toBe('paid')
        ->and($trx->status)->toBe('completed')
        ->and((float) $trx->cash_amount)->toBe(52000.0)
        ->and($trx->cash_shift_id)->toBeNull()
        ->and($trx->payment_details['paid_via'])->toBe('courier_cod');

    // Kurir melihat uang di tangannya; kasir melihat setoran yang menunggu.
    $this->actingAs($shop['courier'])->get('/kurir')
        ->assertInertia(fn ($page) => $page->where('cashHeld.orders', 1)->where('cashHeld.total', 52000));
    $this->actingAs($shop['cashier'])->get('/deliveries?status=delivered')
        ->assertInertia(fn ($page) => $page
            ->has('courierCash', 1)
            ->where('courierCash.0.courier_id', $shop['courier']->id)
            ->where('courierCash.0.total', 52000)
            ->where('orders.data.0.cod_status', DeliveryOrder::COD_CASH_HELD));
});

it('kasir menerima setoran: uang masuk ke shift kasir dan uang di tangan kurir kembali nol', function () {
    $shop = codShop();
    $a = codOrder($shop, 50000);
    $b = codOrder($shop, 30000);
    codArrive($this, $shop['courier'], $a, 'cash');
    codArrive($this, $shop['courier'], $b, 'cash');
    $shift = codShift($shop['store'], $shop['cashier']);

    $this->actingAs($shop['cashier'])
        ->post('/deliveries/courier-settlements', ['courier_user_id' => $shop['courier']->id, 'received_amount' => 80000])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $settlement = CourierSettlement::query()->sole();
    expect($settlement->order_count)->toBe(2)
        ->and((float) $settlement->expected_amount)->toBe(80000.0)
        ->and((float) $settlement->difference)->toBe(0.0)
        ->and($settlement->cash_shift_id)->toBe($shift->id)
        ->and($settlement->received_by_user_id)->toBe($shop['cashier']->id);

    foreach ([$a, $b] as $order) {
        $order->refresh();
        expect($order->cod_status)->toBe(DeliveryOrder::COD_SETTLED)
            ->and($order->courier_settlement_id)->toBe($settlement->id)
            ->and($order->transaction->cash_shift_id)->toBe($shift->id);
    }

    // Kas shift kini menghitung uang setoran itu.
    expect((float) Transaction::query()->where('cash_shift_id', $shift->id)->where('status', 'completed')->sum('cash_amount'))->toBe(80000.0);

    $this->actingAs($shop['courier'])->get('/kurir')->assertInertia(fn ($page) => $page->where('cashHeld.total', 0));

    // Tidak ada lagi yang bisa disetor.
    $this->actingAs($shop['cashier'])
        ->post('/deliveries/courier-settlements', ['courier_user_id' => $shop['courier']->id, 'received_amount' => 0])
        ->assertSessionHasErrors('courier_user_id');
});

it('setoran kurang dicatat sebagai selisih atas nama kurir', function () {
    $shop = codShop();
    codArrive($this, $shop['courier'], codOrder($shop, 50000), 'cash');
    codShift($shop['store'], $shop['cashier']);

    $this->actingAs($shop['cashier'])
        ->post('/deliveries/courier-settlements', ['courier_user_id' => $shop['courier']->id, 'received_amount' => 45000, 'notes' => 'Kembalian kurang'])
        ->assertSessionHas('warning');

    $settlement = CourierSettlement::query()->sole();
    expect((float) $settlement->received_amount)->toBe(45000.0)
        ->and((float) $settlement->difference)->toBe(-5000.0)
        ->and($settlement->courier_name)->toBe('Mas Joko')
        ->and($settlement->notes)->toBe('Kembalian kurang');
});

it('setoran butuh shift kasir yang sedang buka, dan hanya mengambil uang kurir yang dipilih', function () {
    $shop = codShop();
    $joko = codOrder($shop, 50000);
    $budi = codOrder($shop, 20000, courier: $shop['other']);
    codArrive($this, $shop['courier'], $joko, 'cash');
    codArrive($this, $shop['other'], $budi, 'cash');

    $this->actingAs($shop['cashier'])
        ->post('/deliveries/courier-settlements', ['courier_user_id' => $shop['courier']->id, 'received_amount' => 50000])
        ->assertSessionHas('error');
    expect(CourierSettlement::query()->count())->toBe(0);

    codShift($shop['store'], $shop['cashier']);
    $this->actingAs($shop['cashier'])
        ->post('/deliveries/courier-settlements', ['courier_user_id' => $shop['courier']->id, 'received_amount' => 50000])
        ->assertSessionHas('success');

    expect($joko->fresh()->cod_status)->toBe(DeliveryOrder::COD_SETTLED)
        ->and($budi->fresh()->cod_status)->toBe(DeliveryOrder::COD_CASH_HELD);
});

it('transfer/QRIS: tetap belum lunas sampai kasir memverifikasi lewat Terima pembayaran', function () {
    $shop = codShop();
    $order = codOrder($shop, 50000);

    codArrive($this, $shop['courier'], $order, 'transfer')->assertSessionHasNoErrors();

    $order->refresh();
    expect($order->status)->toBe(DeliveryOrder::STATUS_DELIVERED)
        ->and($order->cod_status)->toBe(DeliveryOrder::COD_TRANSFER_CLAIMED)
        ->and($order->transaction->payment_status)->not->toBe('paid');

    // Tidak muncul sebagai uang di tangan kurir.
    $this->actingAs($shop['courier'])->get('/kurir')->assertInertia(fn ($page) => $page->where('cashHeld.total', 0));

    $shift = codShift($shop['store'], $shop['cashier']);
    $this->actingAs($shop['cashier'])
        ->post("/deliveries/{$order->id}/pay", ['payment_method' => 'transfer', 'payment_reference' => 'BCA 123'])
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->cod_status)->toBe(DeliveryOrder::COD_SETTLED)
        ->and($order->transaction->payment_status)->toBe('paid')
        ->and($order->transaction->cash_shift_id)->toBe($shift->id);
});

it('kasir tidak bisa mencatat pembayaran ganda untuk tunai yang sudah diterima kurir', function () {
    $shop = codShop();
    $order = codOrder($shop, 50000);
    codArrive($this, $shop['courier'], $order, 'cash');
    codShift($shop['store'], $shop['cashier']);

    $this->actingAs($shop['cashier'])
        ->post("/deliveries/{$order->id}/pay", ['payment_method' => 'cash'])
        ->assertSessionHas('error');

    expect($order->fresh()->cod_status)->toBe(DeliveryOrder::COD_CASH_HELD);
});

it('kurir tidak bisa memalsukan jumlah tunai', function () {
    $shop = codShop();
    $order = codOrder($shop, 50000);

    $this->actingAs($shop['courier'])->post("/kurir/{$order->id}/sampai", [
        'photo' => UploadedFile::fake()->image('bukti.jpg'),
        'cod_method' => 'cash',
        'cod_amount' => 1000,
        'amount' => 1000,
    ])->assertSessionHasNoErrors();

    expect((float) $order->fresh()->cod_amount)->toBe(50000.0);
});
