<?php

use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\Store;
use App\Models\User;
use App\Support\BaseUnit;
use App\Support\InventoryType;
use App\Support\StoreLocationType;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Owner boleh membuat batch produksi, jadi harus bisa juga menyelesaikan
 * dan membatalkannya (sebelumnya tombol tidak muncul dan POST ditolak 403).
 */
function ownerProductionSetup(): array
{
    $store = Store::query()->create([
        'name' => 'Toko Owner Produksi',
        'slug' => 'prod-owner-'.uniqid(),
        'location_type' => StoreLocationType::OUTLET,
        'is_active' => true,
        'is_subscription_active' => true,
        'settings' => ['recipes_enabled' => true, 'productions_enabled' => true],
    ]);

    $owner = User::factory()->create([
        'store_id' => $store->id,
        'role' => 'owner',
        'email_verified_at' => now(),
    ]);
    $owner->stores()->attach($store->id, ['role' => 'owner']);

    $base = [
        'store_id' => $store->id,
        'price' => 0,
        'cost_price' => 10,
        'average_cost' => '10.000000',
        'track_stock' => true,
        'is_active' => true,
    ];
    $output = Product::query()->create($base + [
        'name' => 'Base Kopi',
        'inventory_type' => InventoryType::PRODUCTION_OUTPUT,
        'base_unit' => BaseUnit::MILLILITER,
        'unit' => 'ml',
        'stock_quantity' => '0.0000',
    ]);
    $kopi = Product::query()->create($base + [
        'name' => 'Biji Kopi',
        'inventory_type' => InventoryType::RAW_MATERIAL,
        'base_unit' => BaseUnit::GRAM,
        'unit' => 'gram',
        'stock_quantity' => '500.0000',
    ]);

    $recipe = Recipe::create([
        'store_id' => $store->id,
        'name' => 'Base Kopi',
        'product_id' => $output->id,
        'output_quantity' => '1000.0000',
        'output_unit' => BaseUnit::MILLILITER,
        'version' => 1,
        'is_active' => true,
        'created_by' => $owner->id,
    ]);
    RecipeIngredient::create([
        'recipe_id' => $recipe->id,
        'product_id' => $kopi->id,
        'quantity' => '100.0000',
        'base_unit' => BaseUnit::GRAM,
        'sort_order' => 0,
    ]);

    return [$store, $owner, $recipe, $kopi, $output];
}

test('owner bisa menyelesaikan batch produksi', function () {
    [$store, $owner, $recipe, $kopi, $output] = ownerProductionSetup();

    $this->actingAs($owner)->post('/productions', ['recipe_id' => $recipe->id, 'multiplier' => 2])->assertRedirect();
    $batch = ProductionBatch::where('store_id', $store->id)->firstOrFail();

    $this->actingAs($owner)->get("/productions/{$batch->id}")
        ->assertInertia(fn ($page) => $page->where('canComplete', true)->where('canCancel', true));

    $this->actingAs($owner)->post("/productions/{$batch->id}/complete")->assertRedirect();

    expect($batch->fresh()->status)->toBe(ProductionBatch::STATUS_COMPLETED)
        ->and($kopi->fresh()->stock_quantity)->toBe('300.0000')
        ->and($output->fresh()->stock_quantity)->toBe('2000.0000');
});

test('owner bisa membatalkan batch produksi', function () {
    [$store, $owner, $recipe] = ownerProductionSetup();

    $this->actingAs($owner)->post('/productions', ['recipe_id' => $recipe->id, 'multiplier' => 1])->assertRedirect();
    $batch = ProductionBatch::where('store_id', $store->id)->firstOrFail();

    $this->actingAs($owner)->post("/productions/{$batch->id}/cancel", ['cancel_reason' => 'Salah input'])->assertRedirect();

    expect($batch->fresh()->status)->toBe(ProductionBatch::STATUS_CANCELLED);
});
