<?php

namespace App\Http\Controllers\Concerns;

use App\Models\ProductCategory;
use App\Models\Store;
use Illuminate\Database\Eloquent\Builder;

/**
 * Query kategori produk milik satu toko, dipakai form produk dan halaman kategori.
 */
trait QueriesProductCategories
{
    /**
     * Kategori produk untuk toko — query langsung ke model (tetap jalan jika VPS belum deploy relasi Store::productCategories()).
     *
     * @return Builder<ProductCategory>
     */
    private function productCategoriesQuery(Store $store): Builder
    {
        return ProductCategory::query()->where('store_id', $store->id);
    }
}
