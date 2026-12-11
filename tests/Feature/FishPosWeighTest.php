<?php

use App\Models\CashShift;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\Store;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Toko + kasir + produk timbangan (lele Rp26.000/kg, stok 15 kg) dengan grup Jasa olah.
 *
 * @return array{0: Store, 1: User, 2: Product, 3: ModifierGroup}
 */
function makeFishPosStore(string $businessType = 'fish', array $settings = [], string $role = 'owner'): array
{
    $store = Store::query()->create([
        'name' => 'Ikan Segar Bu Ani',
        'slug' => 'ikan-segar-'.uniqid(),
        'business_type' => $businessType,
        'settings' => $settings,
        'is_active' => true,
        'is_subscription_active' => true,
    ]);

    $user = User::factory()->create([
        'store_id' => $store->id,
        'role' => $role,
        'email_verified_at' => now(),
    ]);
    $store->members()->attach($user->id, ['role' => $role]);

    CashShift::query()->create([
        'store_id' => $store->id,
        'user_id' => $user->id,
        'opening_cash' => 100000,
        'opened_at' => now(),
    ]);

    $product = Product::query()->create([
        'store_id' => $store->id,
        'name' => 'Ikan lele',
        'price' => 26000,
        'unit' => 'kg',
        'allows_decimal' => true,
        'stock_quantity' => 15,
        'track_stock' => true,
        'is_active' => true,
    ]);

    $group = ModifierGroup::query()->create([
        'store_id' => $store->id,
        'name' => 'Jasa olah',
        'selection' => 'single',
        'is_required' => false,
        'options' => [
            ['key' => 'bersihkan', 'label' => 'Bersihkan', 'price' => 2000],
            ['key' => 'potong', 'label' => 'Potong', 'price' => 1000],
        ],
    ]);
    $product->modifierGroups()->attach($group->id);

    return [$store, $user, $product, $group];
}

function fishPay($test, User $user, array $item, float $paid = 500000)
{
    return $test->actingAs($user)
        ->withSession(['_token' => 'csrf-token'])
        ->postJson('/pos/process-payment', [
            'items' => [$item],
            'payment_method' => 'cash',
            'amount_paid' => $paid,
        ]);
}

it('menghitung jasa olah per kg pada produk timbangan', function () {
    [, $user, $product, $group] = makeFishPosStore();

    $response = fishPay($this, $user, [
        'product_id' => $product->id,
        'quantity' => 1.5,
        'modifiers' => [['key' => "g{$group->id}:bersihkan"]],
    ]);

    $response->assertOk()->assertJsonPath('success', true);
    $item = TransactionItem::query()->latest('id')->first();
    expect((float) $item->unit_price)->toBe(28000.0)
        ->and((float) $item->total_price)->toBe(42000.0)
        ->and($item->negotiated_unit_price)->toBeNull()
        ->and($item->target_amount)->toBeNull();
});

it('menjual senilai rupiah: total pas nominal, stok berkurang sesuai berat', function () {
    [, $user, $product, $group] = makeFishPosStore();

    // Lele 26.000 + potong 1.000 = 27.000/kg; Rp20.000 → 0,7407 kg.
    $response = fishPay($this, $user, [
        'product_id' => $product->id,
        'quantity' => 0.7407,
        'target_amount' => 20000,
        'modifiers' => [['key' => "g{$group->id}:potong"]],
    ]);

    $response->assertOk()->assertJsonPath('success', true);
    $response->assertJsonPath('transaction.items.0.qty_label', '0,741 kg');
    $item = TransactionItem::query()->latest('id')->first();
    expect((float) $item->total_price)->toBe(20000.0)
        ->and((float) $item->target_amount)->toBe(20000.0)
        ->and((float) $item->quantity)->toBe(0.7407)
        ->and((float) $item->transaction->total_amount)->toBe(20000.0)
        ->and(round((float) $product->fresh()->stock_quantity, 4))->toBe(14.2593);
});

it('menolak nominal yang tidak cocok dengan berat dan harga server', function () {
    [, $user, $product] = makeFishPosStore();

    // 1 kg × 26.000 tidak mungkin senilai 20.000.
    $response = fishPay($this, $user, [
        'product_id' => $product->id,
        'quantity' => 1,
        'target_amount' => 20000,
    ]);

    expect($response->json('success'))->toBeFalse()
        ->and($response->json('message'))->toContain('timbang ulang');
    expect(TransactionItem::query()->count())->toBe(0);
});

it('memakai harga tawar sebagai harga dasar dan mencatatnya', function () {
    [, $user, $product, $group] = makeFishPosStore();

    $response = fishPay($this, $user, [
        'product_id' => $product->id,
        'quantity' => 2,
        'negotiated_unit_price' => 24000,
        'modifiers' => [['key' => "g{$group->id}:bersihkan"]],
    ]);

    $response->assertOk()->assertJsonPath('success', true);
    $item = TransactionItem::query()->latest('id')->first();
    expect((float) $item->unit_price)->toBe(26000.0)
        ->and((float) $item->negotiated_unit_price)->toBe(24000.0)
        ->and((float) $item->total_price)->toBe(52000.0);
});

it('menolak harga tawar di atas harga toko', function () {
    [, $user, $product] = makeFishPosStore();

    $response = fishPay($this, $user, [
        'product_id' => $product->id,
        'quantity' => 1,
        'negotiated_unit_price' => 30000,
    ]);

    expect($response->json('success'))->toBeFalse()
        ->and($response->json('message'))->toContain('di atas harga toko');
});

it('meminta PIN bila kasir menawar di atas batas diskon', function () {
    [, $cashier, $product] = makeFishPosStore('fish', ['cashier_discount_limit_percent' => 5], 'cashier');

    // 26.000 → 20.000 = turun 23%, di atas batas 5%.
    $response = fishPay($this, $cashier, [
        'product_id' => $product->id,
        'quantity' => 1,
        'negotiated_unit_price' => 20000,
    ]);

    $response->assertStatus(422);
    expect($response->json('errors.approval_pin.0'))->not->toBeNull();
    expect(TransactionItem::query()->count())->toBe(0);

    // Tawar dalam batas (26.000 → 25.000 = 3,8%) lolos tanpa PIN.
    fishPay($this, $cashier, [
        'product_id' => $product->id,
        'quantity' => 1,
        'negotiated_unit_price' => 25000,
    ])->assertOk()->assertJsonPath('success', true);
});

it('mengabaikan harga tawar dan nominal untuk toko selain ikan', function () {
    [, $user, $product] = makeFishPosStore('retail');

    $response = fishPay($this, $user, [
        'product_id' => $product->id,
        'quantity' => 1,
        'negotiated_unit_price' => 1000,
        'target_amount' => 1000,
    ]);

    $response->assertOk()->assertJsonPath('success', true);
    $response->assertJsonPath('transaction.items.0.qty_label', null);
    $item = TransactionItem::query()->latest('id')->first();
    expect((float) $item->unit_price)->toBe(26000.0)
        ->and((float) $item->total_price)->toBe(26000.0)
        ->and($item->negotiated_unit_price)->toBeNull()
        ->and($item->target_amount)->toBeNull();
});

it('membuat grup Jasa olah otomatis untuk toko ikan, sekali saja', function () {
    $store = Store::query()->create([
        'name' => 'Ikan Baru',
        'slug' => 'ikan-baru-'.uniqid(),
        'business_type' => 'fish',
        'is_active' => true,
        'is_subscription_active' => true,
    ]);

    $group = ModifierGroup::query()->where('store_id', $store->id)->where('name', 'Jasa olah')->first();
    expect($group)->not->toBeNull()
        ->and($group->selection)->toBe('single')
        ->and(collect($group->options)->pluck('key')->all())->toBe(['tanpa_olah', 'bersihkan', 'potong', 'fillet']);

    // Pemilik mengubah harga; pemanggilan ulang tidak menimpa dan tidak menggandakan.
    $group->update(['options' => [['key' => 'bersihkan', 'label' => 'Bersihkan', 'price' => 3000]]]);
    \App\Support\FishFeatures::ensureDefaults($store);
    expect(ModifierGroup::query()->where('store_id', $store->id)->count())->toBe(1)
        ->and($group->fresh()->options[0]['price'])->toBe(3000);

    $retail = Store::query()->create([
        'name' => 'Kelontong',
        'slug' => 'kelontong-'.uniqid(),
        'business_type' => 'retail',
        'is_active' => true,
        'is_subscription_active' => true,
    ]);
    expect(ModifierGroup::query()->where('store_id', $retail->id)->count())->toBe(0);
});

it('merangkum pendapatan jasa olah per jenis', function () {
    [$store, $user, $product, $group] = makeFishPosStore();

    fishPay($this, $user, ['product_id' => $product->id, 'quantity' => 1.5, 'modifiers' => [['key' => "g{$group->id}:bersihkan"]]])->assertOk();
    fishPay($this, $user, ['product_id' => $product->id, 'quantity' => 2, 'modifiers' => [['key' => "g{$group->id}:bersihkan"]]])->assertOk();
    fishPay($this, $user, ['product_id' => $product->id, 'quantity' => 1, 'modifiers' => [['key' => "g{$group->id}:potong"]]])->assertOk();
    fishPay($this, $user, ['product_id' => $product->id, 'quantity' => 1])->assertOk();

    $rows = \App\Support\FishFeatures::processingRevenue([$store->id], now()->toDateString(), now()->toDateString());

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray(['label' => 'Bersihkan', 'line_count' => 2, 'quantity' => 3.5, 'revenue' => 7000.0])
        ->and($rows[1])->toMatchArray(['label' => 'Potong', 'line_count' => 1, 'quantity' => 1.0, 'revenue' => 1000.0]);

    $this->actingAs($user)->get('/reports/sales')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('fishEnabled', true)->has('processingBreakdown', 2));
});

it('menandai kesegaran dari stok masuk terakhir', function () {
    [$store, $user, $product] = makeFishPosStore();
    $product->forceFill(['fresh_days' => 2])->save();

    $arrive = function (int $daysAgo) use ($store, $product) {
        \App\Models\StockMovement::query()->where('product_id', $product->id)->delete();
        $m = \App\Models\StockMovement::query()->create([
            'store_id' => $store->id,
            'product_id' => $product->id,
            'quantity_change' => 5,
            'type' => 'purchase',
            'balance_after' => 15,
        ]);
        $m->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
    };
    $status = fn () => \App\Support\FishFeatures::freshness($store->fresh())[$product->id]['status'] ?? null;

    $arrive(0);
    expect($status())->toBeNull();
    $arrive(1);
    expect($status())->toBe('today');
    $arrive(2);
    expect($status())->toBe('expired');

    // Stok habis atau umur jual kosong: tidak ditandai.
    $product->update(['stock_quantity' => 0]);
    expect($status())->toBeNull();
    $product->update(['stock_quantity' => 5, 'fresh_days' => null]);
    expect($status())->toBeNull();

    // Toko lain tidak pernah mendapat lencana.
    [$retail] = makeFishPosStore('retail');
    expect(\App\Support\FishFeatures::freshness($retail))->toBe([]);

    $product->forceFill(['fresh_days' => 2])->save();
    $this->actingAs($user)->get('/pos')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('freshness.'.$product->id, 'expired'));
});

it('menawarkan alasan susut hanya di toko ikan', function () {
    [$fish] = makeFishPosStore();
    [$retail] = makeFishPosStore('retail');

    expect(\App\Models\StockAdjustment::manualReasonLabels($fish))->toHaveKey('spoilage')
        ->and(\App\Models\StockAdjustment::manualReasonLabels($retail))->not->toHaveKey('spoilage')
        ->and(\App\Models\StockAdjustment::reasonLabel('spoilage'))->toBe('Susut atau busuk')
        ->and(\App\Models\StockAdjustment::directionFor('spoilage'))->toBe('decrease');
});

it('menambahkan produk contoh toko ikan sekali saja, lengkap dengan jasa olah', function () {
    [$store, $user] = makeFishPosStore();

    $this->actingAs($user)->post('/products/sample-fish')->assertRedirect();
    $this->actingAs($user)->post('/products/sample-fish')->assertRedirect();

    $nila = Product::query()->where('store_id', $store->id)->where('name', 'Ikan nila')->get();
    expect($nila)->toHaveCount(1)
        ->and($nila[0]->allows_decimal)->toBeTrue()
        ->and($nila[0]->fresh_days)->toBe(2)
        ->and($nila[0]->modifierGroups()->where('name', 'Jasa olah')->exists())->toBeTrue()
        // "Ikan lele" sudah ada dari awal: tidak digandakan.
        ->and(Product::query()->where('store_id', $store->id)->where('name', 'Ikan lele')->count())->toBe(1);

    [, $retailUser] = makeFishPosStore('retail');
    $this->actingAs($retailUser)->post('/products/sample-fish')->assertSessionHas('error');
});

it('mengenali penjual ikan di bot dan form lead', function () {
    expect(\App\Services\SalesBot\BusinessKnowledge::detect('saya jualan ikan di pasar'))->toBe(['aplikasi-kasir-penjual-ikan'])
        ->and(\App\Services\SalesBot\BusinessKnowledge::detect('', ['fish']))->toBe(['aplikasi-kasir-penjual-ikan'])
        // "ikan bakar" adalah rumah makan, bukan penjual ikan.
        ->and(\App\Services\SalesBot\BusinessKnowledge::detect('rumah makan ikan bakar'))->not->toContain('aplikasi-kasir-penjual-ikan')
        ->and(\App\Support\AdLeadQualifier::BUSINESS_TYPES)->toHaveKey('fish')
        ->and(\App\Support\BusinessTypePresets::isValidType('fish'))->toBeTrue();

    $this->get('/aplikasi-kasir-penjual-ikan')->assertOk()->assertSee('Aplikasi Kasir Penjual Ikan');
});
