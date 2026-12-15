<?php

use App\Models\Store;
use App\Models\SubscriptionPlan;
use App\Support\ReceiptSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function receiptWatermarkStore(string $planSlug, int $price, bool $active = true): Store
{
    $plan = SubscriptionPlan::query()->firstOrCreate(
        ['slug' => $planSlug],
        ['name' => 'Paket '.$planSlug, 'price' => $price, 'billing_cycle' => 'monthly', 'is_active' => true],
    );

    return Store::query()->create([
        'name' => 'Toko Struk '.$planSlug,
        'slug' => 'toko-struk-'.uniqid(),
        'is_active' => true,
        'is_subscription_active' => $active,
        'subscription_plan_id' => $plan->id,
        'subscription_end' => $active ? now()->addMonth() : now()->subDay(),
    ]);
}

test('struk toko paket Gratis membawa tanda Kasir UMKM dan alamat situs', function () {
    $payload = ReceiptSettings::payload(receiptWatermarkStore('starter', 0));

    expect($payload['watermark'])->toBe(['Kasir UMKM by MaccaPOS', 'kasirumkm.web.id']);
});

test('struk toko paket Gratis tahunan juga membawa tanda', function () {
    $payload = ReceiptSettings::payload(receiptWatermarkStore('starter-tahunan', 0));

    expect($payload['watermark'])->toHaveCount(2);
});

test('struk toko paket berbayar membawa tanda selama saklarnya belum dimatikan', function () {
    $store = receiptWatermarkStore('bisnis', 99000);

    expect(ReceiptSettings::brandingLocked($store))->toBeFalse()
        ->and(ReceiptSettings::payload($store)['watermark'])->toHaveCount(2);
});

test('toko paket berbayar boleh mematikan tanda', function () {
    $store = receiptWatermarkStore('bisnis', 99000);
    $store->update(['settings' => ['receipt_show_branding' => false]]);

    expect(ReceiptSettings::payload($store->fresh())['watermark'])->toBe([]);
});

test('toko paket Gratis tidak bisa mematikan tanda', function () {
    $store = receiptWatermarkStore('starter', 0);
    $store->update(['settings' => ['receipt_show_branding' => false]]);

    expect(ReceiptSettings::brandingLocked($store->fresh()))->toBeTrue()
        ->and(ReceiptSettings::payload($store->fresh())['watermark'])->toHaveCount(2);
});

test('toko masa coba tetap membawa tanda walau saklarnya dimatikan', function () {
    $store = receiptWatermarkStore('bisnis', 99000);
    $store->forceFill([
        'pro_trial_active' => true,
        'pro_trial_end' => now()->addDays(7),
        'settings' => ['receipt_show_branding' => false],
    ])->save();

    expect(ReceiptSettings::brandingLocked($store->fresh()))->toBeTrue()
        ->and(ReceiptSettings::payload($store->fresh())['watermark'])->toHaveCount(2);
});

test('kaki struk buatan toko tetap ada bersama tanda', function () {
    $store = receiptWatermarkStore('starter', 0);
    $store->update(['settings' => ['receipt_footer' => 'Sampai jumpa lagi', 'receipt_footer_line2' => 'IG @tokostruk']]);

    $payload = ReceiptSettings::payload($store->fresh());

    expect($payload['footer'])->toBe('Sampai jumpa lagi')
        ->and($payload['footer_line2'])->toBe('IG @tokostruk')
        ->and($payload['watermark'])->toHaveCount(2);
});

test('migrasi: toko berbayar yang sudah ada tetap tanpa tanda, toko Gratis dan masa coba tidak disentuh', function () {
    $paid = receiptWatermarkStore('bisnis', 99000);
    $free = receiptWatermarkStore('starter', 0);
    $trial = receiptWatermarkStore('bisnis', 99000);
    $trial->forceFill(['pro_trial_active' => true, 'pro_trial_end' => now()->addDays(7)])->save();
    $paidOn = receiptWatermarkStore('bisnis', 99000);
    $paidOn->update(['settings' => ['receipt_show_branding' => true]]);

    (require database_path('migrations/2026_12_15_100000_keep_receipt_branding_off_for_existing_paid_stores.php'))->up();

    expect(ReceiptSettings::payload($paid->fresh())['watermark'])->toBe([])
        ->and($free->fresh()->settings['receipt_show_branding'] ?? null)->toBeNull()
        ->and($trial->fresh()->settings['receipt_show_branding'] ?? null)->toBeNull()
        ->and(ReceiptSettings::payload($paidOn->fresh())['watermark'])->toHaveCount(2);
});
