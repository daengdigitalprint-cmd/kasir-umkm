<?php

use App\Models\CashShift;
use App\Models\Store;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** Toko masa coba / berbayar (shift kasir wajib) dengan satu pemilik. */
function tokoWajibShift(?SubscriptionPlan $plan = null): User
{
    $store = Store::query()->create(array_filter([
        'name' => 'Toko Shift',
        'slug' => 'toko-shift-'.uniqid(),
        'business_type' => 'general',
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

it('menandai shift pertama di kasir untuk toko yang belum pernah membuka shift', function () {
    $user = tokoWajibShift();

    $this->actingAs($user)->get(route('pos.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('firstShift', true)->where('cashShiftOpen', null));
});

it('membuka shift pertama dengan modal nol lalu kembali ke kasir dan bisa langsung berjualan', function () {
    $user = tokoWajibShift();
    $product = $user->store->products()->create([
        'name' => 'Es Teh', 'price' => 5000, 'unit' => 'pcs', 'track_stock' => false, 'unlimited_stock' => true,
        'stock_quantity' => 0, 'min_stock_level' => 0, 'tax_rate' => 0, 'is_active' => true,
    ]);

    $this->actingAs($user)
        ->post(route('cash-shifts.open'), ['opening_cash' => 0])
        ->assertRedirect(route('pos.index'));

    expect(CashShift::query()->where('store_id', $user->store_id)->whereNull('closed_at')->count())->toBe(1);

    $this->actingAs($user)->postJson('/pos/process-payment', [
        'items' => [['product_id' => $product->id, 'quantity' => 2, 'modifiers' => []]],
        'payment_method' => 'cash',
        'amount_paid' => 10000,
    ])->assertOk()->assertJsonPath('success', true);
});

it('tidak lagi menandai shift pertama setelah toko pernah membuka shift', function () {
    $user = tokoWajibShift();
    $this->actingAs($user)->post(route('cash-shifts.open'), ['opening_cash' => 0]);
    $shift = CashShift::query()->where('store_id', $user->store_id)->sole();
    $shift->forceFill(['closed_at' => now()])->save();

    $this->actingAs($user)->get(route('pos.index'))
        ->assertInertia(fn ($page) => $page->where('firstShift', false));
});

it('tidak menandai shift pertama untuk paket gratis yang memang tanpa shift', function () {
    $starter = SubscriptionPlan::query()->create([
        'name' => 'Starter', 'slug' => 'starter', 'price' => 0, 'duration_days' => 0, 'max_products' => 30, 'is_active' => true,
    ]);
    $user = tokoWajibShift($starter);

    $this->actingAs($user)->get(route('pos.index'))
        ->assertInertia(fn ($page) => $page->where('firstShift', false));
});
