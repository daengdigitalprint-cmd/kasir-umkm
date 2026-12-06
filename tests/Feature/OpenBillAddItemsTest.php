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
