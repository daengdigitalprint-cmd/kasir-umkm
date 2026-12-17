<?php

namespace App\Http\Controllers;

use App\Support\InventoryType;
use App\Support\SampleProducts;
use App\Support\StoreDefaultProductCategories;
use App\Support\StorePlanLimits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Jalan pintas produk pertama untuk toko baru: produk cepat (nama + harga) dan
 * produk contoh per jenis usaha. Keduanya langsung mengarahkan ke kasir supaya
 * pemilik bisa mencoba transaksi pertama.
 *
 * Produk dibuat dengan stok tanpa batas (unlimited_stock) agar bisa langsung dijual;
 * pengaturan stok, HPP, varian, dll. tetap bisa dilengkapi di halaman Edit produk.
 */
class FirstProductController extends Controller
{
    public function quick(Request $request): RedirectResponse
    {
        $store = $request->user()->store;
        if (! $store) {
            return redirect()->route('stores.create')->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        if (! SampleProducts::allowsQuickProduct($store->business_type)) {
            return redirect()->route('products.create');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0|max:999999999',
        ], [
            'name.required' => 'Nama produk wajib diisi.',
            'price.required' => 'Harga jual wajib diisi.',
        ]);

        StorePlanLimits::assertCanCreateProduct($store);

        $store->products()->create($this->payload(
            trim($validated['name']),
            (float) $validated['price'],
            SampleProducts::defaultUnit($store->business_type),
            null,
            null,
        ));

        return redirect()->route('pos.index')
            ->with('success', 'Produk tersimpan. Coba jual sekarang: ketuk produknya lalu bayar.');
    }

    public function samples(Request $request): RedirectResponse
    {
        $store = $request->user()->store;
        if (! $store) {
            return redirect()->route('stores.create')->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $samples = SampleProducts::forType($store->business_type);
        if ($samples === null) {
            return back()->with('error', 'Produk contoh belum tersedia untuk jenis usaha ini.');
        }

        StoreDefaultProductCategories::ensureForStore($store);
        $categoryIds = $store->productCategories()->pluck('id', 'name');
        $existing = $store->products()->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $max = StorePlanLimits::maxProducts($store);

        $created = 0;
        foreach ($samples as $sample) {
            if (in_array(mb_strtolower($sample['name']), $existing, true)) {
                continue;
            }
            // Jangan melewati batas produk paket Gratis.
            if ($max !== null && StorePlanLimits::currentProductCount($store) >= $max) {
                break;
            }

            $store->products()->create($this->payload(
                $sample['name'],
                $sample['price'],
                $sample['unit'],
                $sample['category'],
                $categoryIds[$sample['category']] ?? null,
            ));
            $created++;
        }

        if ($created === 0) {
            return redirect()->route('pos.index')->with('info', 'Produk contoh sudah ada di toko Anda.');
        }

        return redirect()->route('pos.index')->with('success', sprintf(
            '%d produk contoh ditambahkan. Coba jual sekarang, lalu ubah atau hapus contohnya di menu Produk.',
            $created,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $name, float $price, string $unit, ?string $category, ?int $categoryId): array
    {
        return [
            'name' => $name,
            'price' => $price,
            'unit' => $unit,
            'category' => $category,
            'product_category_id' => $categoryId,
            'inventory_type' => InventoryType::normalize('sellable'),
            'track_stock' => false,
            'unlimited_stock' => true,
            'allow_negative_stock' => false,
            'stock_quantity' => 0,
            'min_stock_level' => 0,
            'tax_rate' => 0,
            'is_active' => true,
        ];
    }
}
