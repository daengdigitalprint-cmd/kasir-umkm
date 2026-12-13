<?php

namespace App\Services\Pos;

use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use App\Support\BatchTracking;
use App\Support\PharmacyFeatures;
use App\Support\ProductQuantity;

/**
 * Pemotongan stok saat penjualan kasir (produk, varian, batch).
 */
class SaleStock
{
    /**
     * @param  array<int, mixed>|null  $raw
     * @return list<array{key: string, label: string, price: float}>
     */
    public function applySaleStockDeduction(
        Store $store,
        User $user,
        Product $product,
        ?ProductVariant $variant,
        string $qty,
        Transaction $transaction,
        ?string $noteSuffix = null,
    ): void {
        if (! $product->track_stock || $product->unlimited_stock) {
            return;
        }

        $balanceAfter = null;

        if (BatchTracking::enabled($store)) {
            if ($product->has_variants) {
                throw new \Exception("Produk «{$product->name}» bertingkat varian — mode batch tidak didukung.");
            }
            $this->ensureBatchStockAlignedWithProduct($product);
            $remaining = $qty;
            $batches = ProductBatch::query()
                ->where('product_id', $product->id)
                ->where('quantity_remaining', '>', 0)
                ->where('status', ProductBatch::STATUS_AVAILABLE)
                ->when(PharmacyFeatures::enabled($store), fn ($query) => $query->where(function ($query) {
                    $query->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', today());
                }))
                ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('expiry_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($batches as $batch) {
                if (ProductQuantity::cmp($remaining, '0.0000') <= 0) {
                    break;
                }
                $batchRem = ProductQuantity::normalizeStorageAmount($product, $batch->quantity_remaining);
                if (ProductQuantity::cmp($batchRem, '0.0000') <= 0) {
                    continue;
                }
                $take = ProductQuantity::min($remaining, $batchRem);
                if (ProductQuantity::cmp($take, '0.0000') > 0) {
                    $batch->decrement('quantity_remaining', $take);
                    $remaining = ProductQuantity::sub($remaining, $take);
                }
            }
            if (ProductQuantity::cmp($remaining, '0.0000') > 0 && ! $product->allow_negative_stock) {
                throw new \Exception("Stok batch produk {$product->name} tidak mencukupi.");
            }
            $synced = (string) ProductBatch::where('product_id', $product->id)->sum('quantity_remaining');
            $product->update(['stock_quantity' => $synced]);
            $balanceAfter = (string) $product->fresh()->stock_quantity;
        } elseif ($variant) {
            $variant->decrement('stock_quantity', $qty);
            $variant->refresh();
            $vSum = (string) ProductVariant::where('product_id', $product->id)->sum('stock_quantity');
            $product->update(['stock_quantity' => ProductQuantity::normalizeStorageAmount($product, $vSum)]);
            $balanceAfter = (string) $variant->stock_quantity;
        } else {
            $product->decrement('stock_quantity', $qty);
            $balanceAfter = (string) $product->fresh()->stock_quantity;
        }

        StockMovement::create([
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'user_id' => $user->id,
            'quantity_change' => bcsub('0.0000', $qty, ProductQuantity::SCALE),
            'type' => StockMovement::TYPE_SALE,
            'reference_type' => Transaction::class,
            'reference_id' => $transaction->id,
            'balance_after' => $balanceAfter ?? (string) $product->fresh()->stock_quantity,
            'notes' => $transaction->transaction_number.($noteSuffix ?? ''),
        ]);
    }

    public function ensureBatchStockAlignedWithProduct(Product $product): void
    {
        $batchSum = (string) ProductBatch::where('product_id', $product->id)->sum('quantity_remaining');
        $stockStr = ProductQuantity::normalizeStorageAmount($product, $product->stock_quantity);
        if (ProductQuantity::cmp($batchSum, '0.0000') === 0 && ProductQuantity::cmp($stockStr, '0.0000') > 0) {
            ProductBatch::create([
                'store_id' => $product->store_id,
                'product_id' => $product->id,
                'quantity_remaining' => $stockStr,
                'expiry_date' => null,
                'batch_code' => null,
            ]);

            return;
        }
        if (ProductQuantity::cmp($batchSum, $stockStr) !== 0) {
            throw new \Exception(
                "Stok batch tidak sinkron untuk {$product->name} (total batch {$batchSum} vs stok {$stockStr}). Buka edit produk lalu simpan."
            );
        }
    }
}
