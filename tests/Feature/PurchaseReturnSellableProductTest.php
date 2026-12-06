<?php

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\InventoryType;
use App\Support\StoreLocationType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

/**
 * Barang jadi yang dibeli dari supplier (mis. roti titipan) boleh dicatat di Pembelian,
 * jadi harus bisa juga diretur ke supplier — bukan hanya bahan baku & kemasan.
 */
it('produk jual yang dilacak stoknya muncul di formulir retur dan bisa diretur', function () {
    $store = Store::query()->create([
        'name' => 'Toko Retur '.uniqid(),
        'slug' => 'toko-retur-'.uniqid(),
        'location_type' => StoreLocationType::OUTLET,
        'is_active' => true,
        'is_subscription_active' => true,
        'subscription_end' => null,
    ]);
    $user = User::factory()->create([
        'store_id' => $store->id,
        'role' => 'admin',
        'email_verified_at' => now(),
    ]);
    $product = Product::query()->create([
        'store_id' => $store->id,
        'name' => 'Croissant Titipan',
        'price' => 15000,
        'cost_price' => 9000,
        'average_cost' => 9000,
        'stock_quantity' => '10.0000',
        'inventory_type' => InventoryType::SELLABLE,
        'base_unit' => 'pcs',
        'unit' => 'pcs',
        'track_stock' => true,
        'unlimited_stock' => false,
        'allows_decimal' => false,
        'has_variants' => false,
        'is_bundle' => false,
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->get(route('purchase-returns.create'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('PurchaseReturns/Create')
            ->where('products', fn ($products) => collect($products)->pluck('id')->contains($product->id)));

    $this->actingAs($user)
        ->withSession(['_token' => 'csrf-token'])
        ->post(route('purchase-returns.store'), [
            '_token' => 'csrf-token',
            'returned_at' => now()->format('Y-m-d'),
            'lines' => [['product_id' => $product->id, 'quantity' => 2]],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect((string) $product->fresh()->stock_quantity)->toBe('8.0000');
});
