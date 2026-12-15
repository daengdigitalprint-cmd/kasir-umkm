<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProductBundleItem;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\ProductQuantity;
use Illuminate\Validation\ValidationException;

/**
 * Produk paket (bundle): katalog komponen, membaca JSON form, dan menyimpan isi paket.
 */
class ProductBundles
{
    /**
     * Produk yang boleh dipakai sebagai komponen paket (bukan paket lain).
     *
     * @return list<array<string, mixed>>
     */
    public function bundleCatalogProductsForStore(Store $store, ?Product $excludeProduct): array
    {
        $q = $store->products()
            ->where('is_bundle', false)
            ->where('is_active', true);
        if ($excludeProduct) {
            $q->where('id', '!=', $excludeProduct->id);
        }

        return $q->with(['variants' => fn ($vq) => $vq->where('is_active', true)->orderBy('sort_order')->orderBy('id')])
            ->orderBy('name')
            ->get(['id', 'name', 'has_variants', 'allows_decimal', 'unit'])
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'has_variants' => (bool) $p->has_variants,
                'allows_decimal' => (bool) $p->allows_decimal,
                'unit' => $p->unit,
                'variants' => $p->variants->map(fn (ProductVariant $v) => [
                    'id' => $v->id,
                    'name' => $v->name,
                ])->values()->all(),
            ])->values()->all();
    }

    /**
     * @return array<int, mixed>|null
     */
    public function decodeBundlesJson(?string $raw): ?array
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'bundles_json' => 'Format data paket tidak valid (JSON).',
            ]);
        }

        return $decoded;
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    public function replaceProductBundleItems(Product $bundleProduct, Store $store, array $rows): void
    {
        $normalized = [];
        $sort = 0;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $cid = (int) ($row['component_product_id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $vid = null;
            if (isset($row['component_product_variant_id']) && $row['component_product_variant_id'] !== '' && $row['component_product_variant_id'] !== null) {
                $vid = (int) $row['component_product_variant_id'];
            }

            $comp = Product::query()->where('store_id', $store->id)->where('id', $cid)->first();
            if (! $comp) {
                throw ValidationException::withMessages([
                    'bundles_json' => 'Komponen produk tidak ditemukan.',
                ]);
            }
            $qtyNorm = ProductQuantity::normalizeStorageAmount($comp, $row['quantity'] ?? 1);
            if (ProductQuantity::cmp($qtyNorm, '0.0000') <= 0) {
                throw ValidationException::withMessages([
                    'bundles_json' => 'Kuantitas komponen «'.$comp->name.'» harus lebih dari nol.',
                ]);
            }

            $this->assertBundleComponentPairValid($store, $bundleProduct, $comp, $vid);

            $normalized[] = [
                'component_product_id' => $cid,
                'component_product_variant_id' => $vid,
                'quantity' => $qtyNorm,
                'sort_order' => $sort,
            ];
            $sort++;
        }

        if ($normalized === []) {
            throw ValidationException::withMessages([
                'bundles_json' => 'Minimal satu komponen paket dengan produk valid.',
            ]);
        }

        ProductBundleItem::where('bundle_product_id', $bundleProduct->id)->delete();

        foreach ($normalized as $r) {
            ProductBundleItem::create([
                'bundle_product_id' => $bundleProduct->id,
                'component_product_id' => $r['component_product_id'],
                'component_product_variant_id' => $r['component_product_variant_id'],
                'quantity' => $r['quantity'],
                'sort_order' => $r['sort_order'],
            ]);
        }
    }

    public function assertBundleComponentPairValid(Store $store, Product $bundleProduct, Product $component, ?int $variantId): void
    {
        if ($component->id === $bundleProduct->id) {
            throw ValidationException::withMessages([
                'bundles_json' => 'Komponen tidak boleh sama dengan produk paket itu sendiri.',
            ]);
        }
        if ($component->is_bundle) {
            throw ValidationException::withMessages([
                'bundles_json' => 'Komponen «'.$component->name.'» adalah paket — tidak bisa dipakai sebagai isi paket.',
            ]);
        }
        if ($component->has_variants) {
            if (! $variantId) {
                throw ValidationException::withMessages([
                    'bundles_json' => 'Pilih varian untuk komponen «'.$component->name.'».',
                ]);
            }
            $v = ProductVariant::query()
                ->where('id', $variantId)
                ->where('product_id', $component->id)
                ->where('store_id', $store->id)
                ->where('is_active', true)
                ->first();
            if (! $v) {
                throw ValidationException::withMessages([
                    'bundles_json' => 'Varian komponen «'.$component->name.'» tidak valid.',
                ]);
            }
        } elseif ($variantId) {
            throw ValidationException::withMessages([
                'bundles_json' => 'Komponen «'.$component->name.'» tidak memakai varian.',
            ]);
        }
    }
}
