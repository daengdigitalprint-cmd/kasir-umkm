<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\QueriesProductCategories;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Store;
use App\Support\CacheKeys;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Kategori produk: daftar, tambah (termasuk tambah cepat dari form produk), ubah, hapus, dan urutan.
 */
class ProductCategoryController extends Controller
{
    use QueriesProductCategories;

    /** Izin kategori: sama dengan ProductCategoryPolicy (inline agar tidak bergantung file Policy di VPS). */
    private function authorizeInventoryProductCategoriesAccess(): void
    {
        $user = auth()->user();
        abort_unless($user && $user->store_id !== null, 403, 'Akses ditolak.');
    }

    private function authorizeProductCategoryForUserStore(ProductCategory $productCategory): void
    {
        $user = auth()->user();
        abort_unless(
            $user
                && $user->store_id !== null
                && (int) $user->store_id === (int) $productCategory->store_id,
            403,
            'Akses ditolak.',
        );
    }

    /** Kategori produk — di ProductController agar satu file ikut deploy VPS (hindari class terpisah hilang). */
    public function productCategoriesIndex()
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $this->authorizeInventoryProductCategoriesAccess();

        $categories = $this->productCategoriesQuery($store)
            ->withCount('products')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return Inertia::render('ProductCategories/Index', [
            'categories' => $categories,
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
            ],
        ]);
    }

    public function productCategoriesStore(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return redirect()->route('stores.create')
                ->with('error', 'Anda perlu membuat toko terlebih dahulu.');
        }

        $this->authorizeInventoryProductCategoriesAccess();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('product_categories', 'name')->where('store_id', $store->id)],
            'sort_order' => 'nullable|integer|min:0|max:65535',
        ], [
            'name.unique' => 'Kategori dengan nama ini sudah ada.',
        ]);

        ProductCategory::query()->create([
            'store_id' => $store->id,
            'name' => trim($validated['name']),
            // Tanpa urutan: taruh di paling akhir.
            'sort_order' => isset($validated['sort_order'])
                ? (int) $validated['sort_order']
                : $this->nextCategorySortOrder($store),
        ]);

        return redirect()->route('product-categories.index')
            ->with('success', 'Kategori berhasil ditambahkan.');
    }

    /** Buat kategori via popup halaman tambah produk — balas JSON agar tetap di halaman. */
    public function productCategoriesQuickStore(Request $request)
    {
        $user = auth()->user();
        $store = $user->store;

        if (! $store) {
            return response()->json(['message' => 'Anda perlu membuat toko terlebih dahulu.'], 400);
        }

        $this->authorizeInventoryProductCategoriesAccess();

        $validated = $request->validate([
            'name' => 'required|string|max:100',
        ]);

        $name = trim($validated['name']);

        // Cegah duplikat (unique store_id+name) — jika sudah ada, kembalikan kategori itu.
        $existing = ProductCategory::query()
            ->where('store_id', $store->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();

        if ($existing) {
            return response()->json([
                'id' => $existing->id,
                'name' => $existing->name,
            ]);
        }

        $category = ProductCategory::query()->create([
            'store_id' => $store->id,
            'name' => $name,
            'sort_order' => $this->nextCategorySortOrder($store),
        ]);

        return response()->json([
            'id' => $category->id,
            'name' => $category->name,
        ]);
    }

    public function productCategoriesUpdate(Request $request, ProductCategory $productCategory)
    {
        $this->authorizeProductCategoryForUserStore($productCategory);

        $validated = $request->validate([
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('product_categories', 'name')
                    ->where('store_id', $productCategory->store_id)
                    ->ignore($productCategory->id),
            ],
            'sort_order' => 'nullable|integer|min:0|max:65535',
        ], [
            'name.unique' => 'Kategori dengan nama ini sudah ada.',
        ]);

        $oldName = $productCategory->name;
        $productCategory->update([
            'name' => trim($validated['name']),
            'sort_order' => (int) ($validated['sort_order'] ?? $productCategory->sort_order),
        ]);

        if ($oldName !== $productCategory->name) {
            Product::query()
                ->where('product_category_id', $productCategory->id)
                ->update(['category' => $productCategory->name]);
        }

        return redirect()->route('product-categories.index')
            ->with('success', 'Kategori diperbarui.');
    }

    public function productCategoriesDestroy(Request $request, ProductCategory $productCategory)
    {
        $this->authorizeProductCategoryForUserStore($productCategory);

        // Opsional: pindahkan produknya ke kategori lain di toko yang sama.
        $moveTo = null;
        if ($request->filled('move_to')) {
            $moveTo = ProductCategory::query()
                ->where('store_id', $productCategory->store_id)
                ->whereKeyNot($productCategory->id)
                ->find((int) $request->input('move_to'));
            abort_if(! $moveTo, 422, 'Kategori tujuan tidak ditemukan.');
        }

        $moved = Product::query()
            ->where('product_category_id', $productCategory->id)
            ->update([
                'product_category_id' => $moveTo?->id,
                'category' => $moveTo?->name,
            ]);

        $productCategory->delete();
        Cache::forget(CacheKeys::productCategories((int) $productCategory->store_id));

        return redirect()->route('product-categories.index')
            ->with('success', $moveTo && $moved > 0
                ? "Kategori dihapus. {$moved} produk dipindah ke «{$moveTo->name}»."
                : 'Kategori dihapus.');
    }

    /**
     * Simpan urutan kategori hasil geser (daftar id dari atas ke bawah).
     */
    public function productCategoriesReorder(Request $request): RedirectResponse
    {
        $store = $request->user()->store;
        abort_if(! $store, 404);
        $this->authorizeInventoryProductCategoriesAccess();

        $ids = $request->validate(['ids' => 'required|array|max:500', 'ids.*' => 'integer'])['ids'];

        $owned = ProductCategory::query()->where('store_id', $store->id)->whereIn('id', $ids)->pluck('id')->all();
        $position = 0;
        foreach ($ids as $id) {
            if (! in_array((int) $id, $owned, true)) {
                continue;
            }
            $position += 10;
            ProductCategory::query()->whereKey($id)->update(['sort_order' => $position]);
        }

        return back();
    }

    private function nextCategorySortOrder(Store $store): int
    {
        return (int) ProductCategory::query()->where('store_id', $store->id)->max('sort_order') + 10;
    }
}
