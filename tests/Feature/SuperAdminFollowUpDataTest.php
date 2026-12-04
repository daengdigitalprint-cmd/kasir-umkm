<?php

use App\Models\Product;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Str;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

/** Baris toko di daftar toko tunggal dashboard superadmin. */
function followUpStoreRow($response, Store $store): array
{
    return collect($response->viewData('page')['props']['singleStoreGroups']['data'])
        ->flatMap(fn (array $group) => $group['stores'])
        ->firstWhere('id', $store->id);
}

test('dashboard superadmin mengirim jumlah produk dan transaksi untuk template follow-up', function () {
    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    $owner = User::factory()->create(['phone' => '6281234567890']);
    $store = Store::create(['name' => 'Toko Ramai', 'slug' => 'toko-ramai-'.Str::random(5), 'is_active' => true]);
    $owner->stores()->attach($store->id, ['role' => 'admin']);

    Product::create(['store_id' => $store->id, 'name' => 'Kopi', 'price' => 10000]);
    Product::create(['store_id' => $store->id, 'name' => 'Teh', 'price' => 8000]);
    $transaction = Transaction::create([
        'store_id' => $store->id,
        'user_id' => $owner->id,
        'transaction_number' => 'TRX-FU-'.uniqid(),
        'subtotal' => 10000,
        'total_amount' => 10000,
        'amount_paid' => 10000,
        'change_amount' => 0,
        'payment_method' => 'cash',
    ]);

    $row = followUpStoreRow($this->actingAs($superAdmin)->get(route('superadmin.dashboard'))->assertOk(), $store);

    expect($row['products_count'])->toBe(2)
        ->and($row['transactions_count'])->toBe(1)
        ->and($row['transactions_max_created_at'])->toBe($transaction->fresh()->created_at->toISOString());
});

test('toko yang belum berisi apa pun dikirim dengan hitungan nol', function () {
    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    $owner = User::factory()->create(['phone' => '6281234567890']);
    $store = Store::create(['name' => 'Toko Baru', 'slug' => 'toko-baru-'.Str::random(5), 'is_active' => true]);
    $owner->stores()->attach($store->id, ['role' => 'admin']);

    $row = followUpStoreRow($this->actingAs($superAdmin)->get(route('superadmin.dashboard'))->assertOk(), $store);

    expect($row['products_count'])->toBe(0)
        ->and($row['transactions_count'])->toBe(0)
        ->and($row['transactions_max_created_at'])->toBeNull();
});
