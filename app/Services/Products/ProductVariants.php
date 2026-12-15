<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\CostVisibility;
use App\Support\InventoryType;
use App\Support\OnlinePrices;
use App\Support\ProductQuantity;
use Illuminate\Validation\ValidationException;

/**
 * Varian produk dari form produk: membaca JSON kiriman form, menyimpan ulang varian,
 * dan memastikan SKU/barcode varian unik di satu toko.
 */
class ProductVariants
{
    /**
     * @param  array<int, mixed>  $rows
     */
    /**
     * @return array<int, mixed>|null
     */
    public function decodeVariantsJson(?string $raw): ?array
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'variants_json' => 'Format data varian tidak valid (JSON).',
            ]);
        }

        return $decoded;
    }

    /**
     * Harga toko online (GoFood/GrabFood/ShopeeFood) untuk disimpan di produk.
     * Hanya produk jual yang punya harga online; bahan baku & kemasan selalu null.
     *
     * @return array<string, float>|null
     */
    public function onlinePricesForPayload(Store $store, ?string $inventoryType, mixed $raw): ?array
    {
        if (! OnlinePrices::enabled($store)) {
            return null;
        }
        if (in_array(InventoryType::normalize($inventoryType), [InventoryType::RAW_MATERIAL, InventoryType::PACKAGING], true)) {
            return null;
        }

        return OnlinePrices::normalize($raw);
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    public function replaceProductVariants(Product $product, Store $store, array $rows, Product $qtyContext): void
    {
        $this->assertVariantSkuBarcodeUniqueInStore($store, $product->id, $rows);

        $wholesaleEnabled = (bool) ($store->settings['wholesale_enabled'] ?? false);
        $onlineEnabled = OnlinePrices::enabled($store);
        $normalized = [];
        $sort = 0;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = isset($row['name']) ? trim((string) $row['name']) : '';
            if ($name === '') {
                continue;
            }

            $sku = isset($row['sku']) ? trim((string) $row['sku']) : '';
            $sku = $sku === '' ? null : mb_substr($sku, 0, 255);
            $barcode = isset($row['barcode']) ? trim((string) $row['barcode']) : '';
            $barcode = $barcode === '' ? null : mb_substr($barcode, 0, 255);

            $price = null;
            if (isset($row['price']) && $row['price'] !== '' && is_numeric($row['price'])) {
                $price = round((float) $row['price'], 2);
            }

            $cost = null;
            if (isset($row['cost_price']) && $row['cost_price'] !== '' && is_numeric($row['cost_price'])) {
                $cost = round((float) $row['cost_price'], 2);
            }

            $wholesalePrice = null;
            if ($wholesaleEnabled && isset($row['wholesale_price']) && $row['wholesale_price'] !== '' && is_numeric($row['wholesale_price']) && (float) $row['wholesale_price'] > 0) {
                $wholesalePrice = round((float) $row['wholesale_price'], 2);
            }

            $variantId = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null;
            if ($variantId !== null && ! ProductVariant::query()
                ->whereKey($variantId)
                ->where('product_id', $product->id)
                ->where('store_id', $store->id)
                ->exists()) {
                throw ValidationException::withMessages([
                    'variants_json' => 'Varian yang akan diperbarui tidak valid.',
                ]);
            }

            $normalized[] = [
                'id' => $variantId,
                'name' => mb_substr($name, 0, 120),
                'sku' => $sku,
                'barcode' => $barcode,
                'price' => $price,
                'cost_price' => $cost,
                'wholesale_price' => $wholesalePrice,
                // Tanpa kunci `online_prices` (saklar mati / klien lama) harga online varian lama dipertahankan.
                'has_online_prices' => $onlineEnabled && array_key_exists('online_prices', $row),
                'online_prices' => OnlinePrices::normalize($row['online_prices'] ?? null),
                'stock_quantity' => ProductQuantity::normalizeStorageAmount($qtyContext, $row['stock_quantity'] ?? 0),
                'min_stock_level' => ProductQuantity::normalizeStorageAmount($qtyContext, $row['min_stock_level'] ?? 0),
                'is_active' => (bool) ($row['is_active'] ?? true),
                'sort_order' => $sort,
            ];
            $sort++;
        }

        if ($normalized === []) {
            throw ValidationException::withMessages([
                'variants_json' => 'Minimal satu varian dengan nama terisi.',
            ]);
        }

        $keptVariantIds = [];
        foreach ($normalized as $r) {
            $variant = $r['id']
                ? ProductVariant::query()->whereKey($r['id'])->where('product_id', $product->id)->firstOrFail()
                : new ProductVariant([
                    'store_id' => $store->id,
                    'product_id' => $product->id,
                ]);
            $fill = [
                'name' => $r['name'],
                'sku' => $r['sku'],
                'barcode' => $r['barcode'],
                'price' => $r['price'],
                'cost_price' => $r['cost_price'],
                'wholesale_price' => $r['wholesale_price'],
                'stock_quantity' => $r['stock_quantity'],
                'min_stock_level' => $r['min_stock_level'],
                'is_active' => $r['is_active'],
                'sort_order' => $r['sort_order'],
            ];
            // Varian lama yang disimpan staf tanpa akses HPP: HPP-nya tidak ikut diubah.
            if ($r['id'] && ! CostVisibility::canSee(auth()->user())) {
                unset($fill['cost_price']);
            }
            if ($r['has_online_prices']) {
                $fill['online_prices'] = $r['online_prices'];
            }
            // Modul grosir mati: kolom Grosir tidak tampil, jadi harga grosir varian lama tidak disentuh.
            if ($r['id'] && ! $wholesaleEnabled) {
                unset($fill['wholesale_price']);
            }
            $variant->fill($fill);
            $variant->save();
            $keptVariantIds[] = $variant->id;
        }

        ProductVariant::query()
            ->where('product_id', $product->id)
            ->whereNotIn('id', $keptVariantIds)
            ->delete();

        $sum = (string) ProductVariant::where('product_id', $product->id)->sum('stock_quantity');
        $product->update([
            'stock_quantity' => ProductQuantity::normalizeStorageAmount($qtyContext, $sum),
        ]);
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    public function assertVariantSkuBarcodeUniqueInStore(Store $store, ?int $ignoreProductId, array $rows): void
    {
        $skus = [];
        $barcodes = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $sku = isset($row['sku']) ? trim((string) $row['sku']) : '';
            if ($sku !== '') {
                $k = mb_strtolower($sku);
                if (isset($skus[$k])) {
                    throw ValidationException::withMessages([
                        'variants_json' => 'SKU varian «'.$sku.'» duplikat dalam daftar.',
                    ]);
                }
                $skus[$k] = true;
            }
            $bc = isset($row['barcode']) ? trim((string) $row['barcode']) : '';
            if ($bc !== '') {
                $bk = mb_strtolower($bc);
                if (isset($barcodes[$bk])) {
                    throw ValidationException::withMessages([
                        'variants_json' => 'Barcode varian duplikat dalam daftar.',
                    ]);
                }
                $barcodes[$bk] = true;
            }
        }

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $sku = isset($row['sku']) ? trim((string) $row['sku']) : '';
            if ($sku !== '') {
                $q = Product::query()->where('store_id', $store->id)->whereRaw('LOWER(sku) = ?', [mb_strtolower($sku)]);
                if ($ignoreProductId) {
                    $q->where('id', '!=', $ignoreProductId);
                }
                if ($q->exists()) {
                    throw ValidationException::withMessages([
                        'variants_json' => 'SKU «'.$sku.'» sudah dipakai produk lain.',
                    ]);
                }

                $qv = ProductVariant::query()->where('store_id', $store->id)->whereRaw('LOWER(sku) = ?', [mb_strtolower($sku)]);
                if ($ignoreProductId) {
                    $qv->where('product_id', '!=', $ignoreProductId);
                }
                if ($qv->exists()) {
                    throw ValidationException::withMessages([
                        'variants_json' => 'SKU «'.$sku.'» sudah dipakai varian lain.',
                    ]);
                }
            }

            $bc = isset($row['barcode']) ? trim((string) $row['barcode']) : '';
            if ($bc !== '') {
                $q = Product::query()->where('store_id', $store->id)->whereRaw('LOWER(barcode) = ?', [mb_strtolower($bc)]);
                if ($ignoreProductId) {
                    $q->where('id', '!=', $ignoreProductId);
                }
                if ($q->exists()) {
                    throw ValidationException::withMessages([
                        'variants_json' => 'Barcode «'.$bc.'» sudah dipakai produk lain.',
                    ]);
                }

                $qv = ProductVariant::query()->where('store_id', $store->id)->whereRaw('LOWER(barcode) = ?', [mb_strtolower($bc)]);
                if ($ignoreProductId) {
                    $qv->where('product_id', '!=', $ignoreProductId);
                }
                if ($qv->exists()) {
                    throw ValidationException::withMessages([
                        'variants_json' => 'Barcode «'.$bc.'» sudah dipakai varian lain.',
                    ]);
                }
            }
        }
    }
}
