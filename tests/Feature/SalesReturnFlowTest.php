<?php

use App\Models\CashShift;
use App\Models\CashTransaction;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Retur penjualan: dibuka dari Riwayat Transaksi untuk satu transaksi tertentu,
 * stok kembali, dan refund tunai tercatat sebagai uang keluar di shift aktif.
 */
function returSetup(): array
{
    $store = Store::query()->create([
        'name' => 'Toko Retur',
        'slug' => 'toko-retur-'.uniqid(),
        'is_active' => true,
        'is_subscription_active' => true,
    ]);
    $owner = User::factory()->create(['store_id' => $store->id, 'role' => 'owner', 'email_verified_at' => now()]);
    $owner->stores()->attach($store->id, ['role' => 'owner']);

    $product = Product::query()->create([
        'store_id' => $store->id,
        'name' => 'Croissant Butter',
        'sku' => 'CRS-'.uniqid(),
        'price' => 18000,
        'cost_price' => 9000,
        'stock_quantity' => 4,
        'track_stock' => true,
        'unit' => 'pcs',
        'is_active' => true,
    ]);

    $transaction = Transaction::query()->create([
        'store_id' => $store->id,
        'user_id' => $owner->id,
        'transaction_number' => 'TXN-RETUR-'.uniqid(),
        'subtotal' => 36000,
        'total_amount' => 36000,
        'amount_paid' => 36000,
        'change_amount' => 0,
        'payment_method' => 'cash',
        'status' => 'completed',
        'is_void' => false,
    ]);
    $item = TransactionItem::query()->create([
        'transaction_id' => $transaction->id,
        'product_id' => $product->id,
        'product_name' => $product->name,
        'quantity' => 2,
        'unit_price' => 18000,
        'total_price' => 36000,
    ]);

    return [$store, $owner, $product, $transaction, $item];
}

test('buat retur tanpa transaksi diarahkan ke riwayat transaksi', function () {
    [, $owner] = returSetup();

    $this->actingAs($owner)->get('/sales-returns/create')
        ->assertRedirect(route('pos.transactions'))
        ->assertSessionHas('info');
});

test('transaksi yang tidak ada diarahkan ke riwayat transaksi dengan pesan', function () {
    [, $owner] = returSetup();

    $this->actingAs($owner)->get('/sales-returns/create?transaction_id=999999')
        ->assertRedirect(route('pos.transactions'))
        ->assertSessionHas('error');
});

test('halaman retur memuat transaksi yang dipilih (is_void false)', function () {
    [, $owner, , $transaction] = returSetup();

    $this->actingAs($owner)->get('/sales-returns/create?transaction_id='.$transaction->id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('SalesReturns/Create')
            ->where('transaction.id', $transaction->id)
            ->has('lines', 1));
});

test('retur tunai mengembalikan stok dan mencatat uang keluar di shift aktif', function () {
    [$store, $owner, $product, $transaction, $item] = returSetup();
    $shift = CashShift::query()->create([
        'store_id' => $store->id,
        'user_id' => $owner->id,
        'shift_number' => 'SHIFT-'.uniqid(),
        'opened_at' => now()->subHour(),
        'opening_cash' => 100000,
    ]);

    $this->actingAs($owner)->post('/sales-returns', [
        'transaction_id' => $transaction->id,
        'refund_method' => 'cash',
        'notes' => 'Croissant gosong',
        'lines' => [['item_id' => $item->id, 'quantity' => 1, 'unit_price' => 18000, 'refund_amount' => 18000]],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $return = SalesReturn::query()->firstOrFail();
    expect((float) $return->total_amount)->toBe(18000.0)
        ->and($return->cash_shift_id)->toBe($shift->id)
        ->and((float) $product->fresh()->stock_quantity)->toBe(5.0);

    $out = CashTransaction::query()->where('cash_shift_id', $shift->id)->firstOrFail();
    expect($out->type)->toBe('out')
        ->and((float) $out->amount)->toBe(18000.0)
        ->and($out->notes)->toContain($return->return_number);
});

test('refund saldo toko tidak mencatat uang keluar', function () {
    [$store, $owner, , $transaction, $item] = returSetup();
    CashShift::query()->create([
        'store_id' => $store->id,
        'user_id' => $owner->id,
        'shift_number' => 'SHIFT-'.uniqid(),
        'opened_at' => now()->subHour(),
        'opening_cash' => 100000,
    ]);

    $this->actingAs($owner)->post('/sales-returns', [
        'transaction_id' => $transaction->id,
        'refund_method' => 'store_credit',
        'lines' => [['item_id' => $item->id, 'quantity' => 1, 'unit_price' => 18000, 'refund_amount' => 18000]],
    ])->assertSessionHasNoErrors();

    expect(SalesReturn::query()->count())->toBe(1)
        ->and(CashTransaction::query()->count())->toBe(0);
});
