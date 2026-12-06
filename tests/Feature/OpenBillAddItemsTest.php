<?php

use App\Models\Product;
use App\Models\QueueEntry;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use App\Support\BaseUnit;
use App\Support\InventoryType;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** Outlet dengan open bill aktif + kasir (paket starter: tanpa wajib shift). */
function openBillStore(array $settings = [], string $planSlug = 'starter'): array
{
    // Paket starter: tanpa wajib shift. Papan dapur butuh paket bisnis.
    $plan = \App\Models\SubscriptionPlan::query()->firstOrCreate(
        ['slug' => $planSlug],
        ['name' => 'Paket '.$planSlug, 'price' => 0, 'billing_cycle' => 'monthly', 'is_active' => true],
    );

    $store = Store::query()->create([
        'name' => 'Kafe Uji Open Bill',
        'slug' => 'open-bill-'.uniqid(),
        'business_type' => 'general',
        'is_active' => true,
        'is_subscription_active' => true,
        'subscription_plan_id' => $plan->id,
        'subscription_end' => now()->addDay(),
        'settings' => array_merge(['open_bill_enabled' => true], $settings),
    ]);

    $cashier = User::factory()->create([
        'store_id' => $store->id,
        'role' => 'cashier',
        'email_verified_at' => now(),
    ]);
    $store->members()->attach($cashier->id, ['role' => 'cashier']);

    return [$store, $cashier];
}

function openBillProduct(Store $store, string $name, float $price): Product
{
    return Product::query()->create([
        'store_id' => $store->id,
        'name' => $name,
        'sku' => 'OB-'.uniqid(),
        'price' => $price,
        'cost_price' => 1000,
        'stock_quantity' => 20,
        'unit' => 'pcs',
        'inventory_type' => InventoryType::SELLABLE,
        'base_unit' => BaseUnit::PIECE,
        'track_stock' => true,
        'is_active' => true,
    ]);
}

test('Simpan Order dari bill yang dibuka memperbarui bill itu, bukan membuat bill baru', function () {
    [$store, $cashier] = openBillStore();
    $kopi = openBillProduct($store, 'Es Kopi', 20000);
    $roti = openBillProduct($store, 'Croissant', 15000);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 2]],
        'table_reference' => '3',
        'customer_name' => 'Bu Lina',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'hold_id' => $hold->id,
        'items' => [
            ['product_id' => $kopi->id, 'quantity' => 2],
            ['product_id' => $roti->id, 'quantity' => 1],
        ],
        'table_reference' => '3',
    ])->assertOk()->assertJsonPath('updated', true);

    $hold->refresh();
    expect(Transaction::query()->where('store_id', $store->id)->count())->toBe(1)
        ->and($hold->items()->count())->toBe(2)
        ->and((float) $hold->subtotal)->toBe(55000.0)
        ->and($hold->order_status)->toBe('open')
        ->and($hold->customer?->name)->toBe('Bu Lina');
});

test('membayar bill dengan menu tambahan menagih dan memotong stok menu tambahan', function () {
    [$store, $cashier] = openBillStore();
    $kopi = openBillProduct($store, 'Es Kopi', 20000);
    $roti = openBillProduct($store, 'Croissant', 15000);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 1]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    // Keranjang setelah tamu menambah 2 croissant: total 50.000.
    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", [
        'payment_method' => 'cash',
        'amount_paid' => 50000,
        'items' => [
            ['product_id' => $kopi->id, 'quantity' => 1],
            ['product_id' => $roti->id, 'quantity' => 2],
        ],
    ])->assertOk()->assertJsonPath('success', true);

    $hold->refresh();
    expect((float) $hold->total_amount)->toBe(50000.0)
        ->and($hold->payment_status)->toBe('paid')
        ->and($hold->items()->count())->toBe(2)
        ->and((float) $kopi->fresh()->stock_quantity)->toBe(19.0)
        ->and((float) $roti->fresh()->stock_quantity)->toBe(18.0);
});

test('bayar kurang dari total baru ditolak dan isi bill tidak berubah', function () {
    [$store, $cashier] = openBillStore();
    $kopi = openBillProduct($store, 'Es Kopi', 20000);
    $roti = openBillProduct($store, 'Croissant', 15000);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 1]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", [
        'payment_method' => 'cash',
        'amount_paid' => 20000,
        'items' => [
            ['product_id' => $kopi->id, 'quantity' => 1],
            ['product_id' => $roti->id, 'quantity' => 1],
        ],
    ])->assertStatus(500)->assertJsonPath('success', false);

    $hold->refresh();
    expect($hold->payment_status)->toBe('unpaid')
        ->and($hold->items()->count())->toBe(1)
        ->and((float) $hold->subtotal)->toBe(20000.0)
        ->and((float) $roti->fresh()->stock_quantity)->toBe(20.0);
});

test('bayar tanpa daftar item tetap memakai isi bill tersimpan', function () {
    [$store, $cashier] = openBillStore();
    $kopi = openBillProduct($store, 'Es Kopi', 20000);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 2]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", [
        'payment_method' => 'cash',
        'amount_paid' => 40000,
    ])->assertOk();

    expect((float) $hold->fresh()->total_amount)->toBe(40000.0)
        ->and((float) $kopi->fresh()->stock_quantity)->toBe(18.0);
});

test('menambah menu ke bill yang sudah siap mengembalikan pesanan dapur ke Sedang Dibuat', function () {
    [$store, $cashier] = openBillStore(['kitchen_queue_enabled' => true], 'bisnis');
    $kopi = openBillProduct($store, 'Es Kopi', 20000);
    $roti = openBillProduct($store, 'Croissant', 15000);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 1]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    $entry = QueueEntry::query()->where('transaction_id', $hold->id)->firstOrFail();
    $items = $entry->items;
    $items[0]['done'] = true;
    $entry->update(['items' => $items, 'status' => 'ready', 'ready_at' => now()]);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'hold_id' => $hold->id,
        'items' => [
            ['product_id' => $kopi->id, 'quantity' => 1],
            ['product_id' => $roti->id, 'quantity' => 1],
        ],
        'table_reference' => '3',
    ])->assertOk();

    $entry->refresh();
    expect(QueueEntry::query()->where('transaction_id', $hold->id)->count())->toBe(1)
        ->and($entry->status)->toBe('serving')
        ->and($entry->ready_at)->toBeNull()
        ->and(collect($entry->items)->pluck('done', 'product_name')->all())
        ->toBe(['Es Kopi' => true, 'Croissant' => false]);
});

test('memperbarui bill yang sudah dibatalkan ditolak dengan kode khusus', function () {
    [$store, $cashier] = openBillStore();
    $kopi = openBillProduct($store, 'Es Kopi', 20000);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 1]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();
    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/cancel", ['reason' => 'batal'])->assertOk();

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'hold_id' => $hold->id,
        'items' => [['product_id' => $kopi->id, 'quantity' => 3]],
    ])->assertStatus(422)->assertJsonPath('code', 'order_cancelled');

    expect(Transaction::query()->where('store_id', $store->id)->count())->toBe(1)
        ->and((float) $hold->fresh()->subtotal)->toBe(20000.0);
});

test('kode diskon dipakai saat membayar open bill', function () {
    [$store, $cashier] = openBillStore();
    $kopi = openBillProduct($store, 'Es Kopi', 20000);
    $discount = \App\Models\Discount::query()->create([
        'store_id' => $store->id,
        'name' => 'Hemat 10%',
        'code' => 'HEMAT10',
        'type' => 'percentage',
        'value' => 10,
        'is_active' => true,
        'used_count' => 0,
    ]);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 2]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    // Total 40.000 − 10% = 36.000: bayar pas harus diterima.
    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", [
        'payment_method' => 'cash',
        'amount_paid' => 36000,
        'discount_code' => 'hemat10',
    ])->assertOk()->assertJsonPath('success', true);

    $hold->refresh();
    expect((float) $hold->total_amount)->toBe(36000.0)
        ->and((float) $hold->discount_amount)->toBe(4000.0)
        ->and($hold->discount_id)->toBe($discount->id)
        ->and((int) $discount->fresh()->used_count)->toBe(1);
});

test('kode diskon tidak berlaku ditolak dan bill tetap belum dibayar', function () {
    [$store, $cashier] = openBillStore();
    $kopi = openBillProduct($store, 'Es Kopi', 20000);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 1]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", [
        'payment_method' => 'cash',
        'amount_paid' => 20000,
        'discount_code' => 'TIDAKADA',
    ])->assertStatus(500)->assertJsonPath('message', 'Kode diskon tidak valid atau sudah tidak berlaku.');

    expect($hold->fresh()->payment_status)->toBe('unpaid')
        ->and((float) $kopi->fresh()->stock_quantity)->toBe(20.0);
});

test('promo beli 1 gratis 1 di open bill mencatat unit gratis', function () {
    [$store, $cashier] = openBillStore();
    $kopi = openBillProduct($store, 'Es Kopi', 20000);
    \App\Models\Discount::query()->create([
        'store_id' => $store->id,
        'name' => 'B1G1',
        'code' => 'B1G1',
        'type' => 'buy_x_get_y',
        'value' => 0,
        'buy_x' => 1,
        'get_y' => 1,
        'is_active' => true,
        'used_count' => 0,
    ]);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 2]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", [
        'payment_method' => 'cash',
        'amount_paid' => 20000,
        'discount_code' => 'B1G1',
    ])->assertOk();

    $item = $hold->items()->firstOrFail();
    expect((float) $hold->fresh()->total_amount)->toBe(20000.0)
        ->and((float) $item->free_quantity)->toBe(1.0)
        ->and((float) $item->discount_amount)->toBe(20000.0);
});

test('diskon manual per barang ikut dipotong saat membayar open bill', function () {
    [$store, $cashier] = openBillStore(['product_discount_enabled' => true]);
    $kopi = openBillProduct($store, 'Es Kopi', 20000);
    $roti = openBillProduct($store, 'Croissant', 15000);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 2]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    // 40.000 + 15.000 − diskon croissant 5.000 = 50.000.
    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", [
        'payment_method' => 'cash',
        'amount_paid' => 50000,
        'items' => [
            ['product_id' => $kopi->id, 'quantity' => 2, 'line_discount' => 0],
            ['product_id' => $roti->id, 'quantity' => 1, 'line_discount' => 5000],
        ],
    ])->assertOk()->assertJsonPath('success', true);

    $hold->refresh();
    $items = $hold->items()->orderBy('id')->get();
    expect((float) $hold->total_amount)->toBe(50000.0)
        ->and((float) $hold->discount_amount)->toBe(5000.0)
        ->and((float) $items[0]->discount_amount)->toBe(0.0)
        ->and((float) $items[1]->discount_amount)->toBe(5000.0);
});

test('diskon per barang di atas batas kasir di open bill meminta PIN persetujuan', function () {
    [$store, $cashier] = openBillStore([
        'product_discount_enabled' => true,
        'cashier_discount_limit_percent' => 10,
        'cash_approval_pin_hash' => \Illuminate\Support\Facades\Hash::make('4826'),
    ]);
    $kopi = openBillProduct($store, 'Es Kopi', 20000);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 1]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    $body = [
        'payment_method' => 'cash',
        'amount_paid' => 15000,
        'items' => [['product_id' => $kopi->id, 'quantity' => 1, 'line_discount' => 5000]],
    ];
    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", $body)
        ->assertStatus(422)->assertJsonStructure(['errors' => ['approval_pin']]);
    expect($hold->fresh()->payment_status)->toBe('unpaid');

    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", $body + ['approval_pin' => '4826'])
        ->assertOk();
    expect((float) $hold->fresh()->total_amount)->toBe(15000.0);
});

test('voucher loyalitas dipakai saat membayar open bill dan tercatat terpakai', function () {
    [$store, $cashier] = openBillStore();
    $kopi = openBillProduct($store, 'Es Kopi', 20000);
    $customer = \App\Models\Customer::query()->create(['store_id' => $store->id, 'name' => 'Bu Lina']);
    $voucher = \App\Models\LoyaltyRedemption::query()->forceCreate([
        'store_id' => $store->id,
        'customer_id' => $customer->id,
        'reward_name' => 'Voucher 5rb',
        'reward_type' => 'voucher',
        'points_spent' => 50,
        'voucher_value' => 5000,
        'status' => 'pending',
        'voucher_code' => 'VCOB0001',
    ]);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 2]],
        'table_reference' => '3',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", [
        'payment_method' => 'cash',
        'amount_paid' => 35000,
        'loyalty_voucher_code' => 'vcob0001',
    ])->assertOk()->assertJsonPath('success', true);

    $hold->refresh();
    $voucher->refresh();
    expect((float) $hold->total_amount)->toBe(35000.0)
        ->and($hold->customer_id)->toBe($customer->id)
        ->and($hold->payment_details['loyalty_voucher']['amount'] ?? null)->toEqual(5000)
        ->and($voucher->used_transaction_id)->toBe($hold->id)
        ->and($voucher->used_at)->not->toBeNull();
});

test('voucher milik pelanggan lain ditolak di open bill', function () {
    [$store, $cashier] = openBillStore();
    $kopi = openBillProduct($store, 'Es Kopi', 20000);
    $owner = \App\Models\Customer::query()->create(['store_id' => $store->id, 'name' => 'Pak Joko']);
    \App\Models\LoyaltyRedemption::query()->forceCreate([
        'store_id' => $store->id,
        'customer_id' => $owner->id,
        'reward_name' => 'Voucher 5rb',
        'reward_type' => 'voucher',
        'points_spent' => 50,
        'voucher_value' => 5000,
        'status' => 'pending',
        'voucher_code' => 'VCOB0002',
    ]);

    $this->actingAs($cashier)->postJson('/pos/order-hold', [
        'items' => [['product_id' => $kopi->id, 'quantity' => 1]],
        'table_reference' => '3',
        'customer_name' => 'Bu Lina',
    ])->assertOk();
    $hold = Transaction::query()->where('store_id', $store->id)->firstOrFail();

    $this->actingAs($cashier)->postJson("/pos/order-holds/{$hold->id}/pay", [
        'payment_method' => 'cash',
        'amount_paid' => 15000,
        'loyalty_voucher_code' => 'VCOB0002',
    ])->assertStatus(500)->assertJsonPath('message', 'Voucher bukan milik pelanggan yang dipilih.');

    expect($hold->fresh()->payment_status)->toBe('unpaid');
});
