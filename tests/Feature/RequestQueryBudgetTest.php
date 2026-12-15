<?php

use App\Models\Customer;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use App\Support\TableOrders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Penjaga kecepatan: data bersama Inertia (HandleInertiaRequests) hanya boleh dihitung saat
 * halaman dirender, dan pemeriksaan peran tidak boleh mengulang query yang sama.
 */
beforeEach(function () {
    $this->store = Store::query()->create([
        'name' => 'Toko Hemat Query',
        'slug' => 'hemat-query-'.uniqid(),
        'is_active' => true,
        'is_subscription_active' => true,
        'settings' => ['scan_meja_enabled' => true],
    ]);
    $this->cashier = User::factory()->create(['store_id' => $this->store->id, 'role' => 'cashier', 'email_verified_at' => now()]);
    $this->cashier->stores()->attach($this->store->id, ['role' => 'cashier']);
});

test('endpoint JSON kasir tidak ikut menghitung data bersama halaman', function () {
    Customer::query()->create(['store_id' => $this->store->id, 'name' => 'Bu Ani', 'phone' => '081234']);
    $cashier = User::query()->findOrFail($this->cashier->id);

    DB::enableQueryLog();
    $this->actingAs($cashier)->getJson('/customers/search?q=Ani')->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    // Sebelum data bersama dibuat malas: 15+ query (langganan, batas paket, lencana, daftar toko).
    expect($queries->count())->toBeLessThanOrEqual(8);
    expect($queries->filter(fn (string $sql) => str_contains($sql, 'subscription_'))->count())->toBe(0);
});

test('isOwner hanya sekali bertanya ke database per instance', function () {
    $cashier = User::query()->findOrFail($this->cashier->id);

    DB::enableQueryLog();
    $cashier->canAccessBackOffice();
    $cashier->canAccessInventory();
    $cashier->canAccessOwnerPanel();
    $ownerChecks = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'exists'))->count();
    DB::disableQueryLog();

    expect($ownerChecks)->toBe(1);

    // Memo dikosongkan saat peran berubah di request yang sama.
    $cashier->stores()->updateExistingPivot($this->store->id, ['role' => 'owner']);
    expect($cashier->forgetActiveRoleMemo()->isOwner())->toBeTrue();
});

test('lencana pesanan meja hanya menghitung pesanan yang menunggu diterima', function () {
    $order = fn (array $attributes) => Transaction::query()->create(array_merge([
        'store_id' => $this->store->id,
        'status_token' => 'tok-'.uniqid(),
        'status' => 'pending',
        'order_status' => 'pending',
        'payment_method' => 'cash',
        'payment_status' => 'unpaid',
        'subtotal' => 20000,
        'total_amount' => 20000,
        'amount_paid' => 0,
        'order_type' => 'dine_in',
        'payment_details' => ['source' => 'scan_meja'],
    ], $attributes));

    $order([]);
    $order(['order_status' => 'accepted']);
    // Penjualan kasir biasa: order_status bawaannya juga 'pending', tetapi bukan pesanan meja.
    $order(['status' => 'completed', 'payment_status' => 'paid', 'payment_details' => ['method' => 'cash']]);

    expect(TableOrders::pendingCount($this->store->id))->toBe(1);

    $this->actingAs($this->cashier)->get('/dashboard')
        ->assertInertia(fn ($page) => $page->where('pending_table_order_count', 1));
});
