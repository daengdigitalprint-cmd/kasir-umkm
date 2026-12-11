<?php

namespace Database\Seeders;

use App\Models\CashShift;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\FishFeatures;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * Toko demo "Ikan Segar Bahari" untuk mencoba kasir timbang (jenis usaha ikan):
 * produk per kg, grup Jasa olah, dan shift kasir terbuka.
 *
 *   php artisan db:seed --class=DemoTokoIkanSeeder
 *
 * Login: demo.ikan@kasirumkm.test / password (lokal). Di server: php artisan demo:toko-ikan --production (kata sandi acak). Aman diulang: toko, akun,
 * produk, dan grup diperbarui di tempat; transaksi yang sudah ada tidak dihapus.
 */
class DemoTokoIkanSeeder extends Seeder
{
    public const EMAIL = 'demo.ikan@kasirumkm.test';

    public const STORE_SLUG = 'demo-ikan-segar-bahari';

    /** Kata sandi akun demo; null = "password" (hanya dipakai di local). */
    public ?string $password = null;

    /** Diisi true oleh perintah demo:toko-ikan --production. */
    public bool $allowProduction = false;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) && ! $this->allowProduction) {
            $this->command?->error('Seeder toko ikan hanya untuk local. Di server pakai: php artisan demo:toko-ikan --production');

            return;
        }
        $password = $this->password ?? 'password';

        DB::transaction(function () use ($password) {
            $plan = SubscriptionPlan::query()->where('slug', 'bisnis')->first();

            $store = Store::query()->updateOrCreate(['slug' => self::STORE_SLUG], [
                'name' => 'Ikan Segar Bahari',
                'business_type' => FishFeatures::TYPE,
                'address' => 'Pasar Terong Blok C No. 7, Makassar',
                'phone' => '0811-4000-2027',
                'currency' => 'IDR',
                'timezone' => 'Asia/Makassar',
                'is_active' => true,
                'subscription_plan_id' => $plan?->id,
                'subscription_start' => now()->subMonth(),
                'subscription_end' => now()->addYear(),
                'is_subscription_active' => true,
                'subscription_notes' => 'Akun demo toko ikan',
                'settings' => [
                    'ui_mode' => 'simple',
                    'receipt_footer' => 'Terima kasih sudah belanja ikan segar!',
                ],
            ]);

            $owner = User::query()->updateOrCreate(['email' => self::EMAIL], [
                'name' => 'Bu Ani (Owner)',
                'password' => Hash::make($password),
                'role' => 'owner',
                'store_id' => $store->id,
                'email_verified_at' => now(),
            ]);
            $owner->stores()->syncWithoutDetaching([$store->id => ['role' => 'owner']]);

            if (! CashShift::query()->where('store_id', $store->id)->whereNull('closed_at')->exists()) {
                CashShift::query()->create([
                    'store_id' => $store->id,
                    'user_id' => $owner->id,
                    'shift_number' => 'SH-'.now()->format('ymd').'-01',
                    'opened_at' => now(),
                    'opening_cash' => 200000,
                ]);
            }

            $olah = ModifierGroup::query()->updateOrCreate(['store_id' => $store->id, 'name' => 'Jasa olah'], [
                'selection' => 'single',
                'is_required' => true,
                'options' => [
                    ['key' => 'tanpa_olah', 'label' => 'Tanpa olah', 'price' => 0],
                    ['key' => 'bersihkan', 'label' => 'Bersihkan', 'price' => 2000],
                    ['key' => 'potong', 'label' => 'Potong', 'price' => 1000],
                    ['key' => 'fillet', 'label' => 'Fillet', 'price' => 8000],
                ],
                'sort_order' => 0,
            ]);

            // [nama, kategori, harga, stok, satuan, timbangan?, ilustrasi]
            $items = [
                ['Ikan nila', 'Ikan Air Tawar', 36000, 12, 'kg', true, 'ikan-nila'],
                ['Ikan lele', 'Ikan Air Tawar', 26000, 15, 'kg', true, 'ikan-lele'],
                ['Ikan gurame', 'Ikan Air Tawar', 55000, 6, 'kg', true, null],
                ['Ikan bandeng', 'Ikan Laut', 37000, 10, 'kg', true, 'ikan-bandeng'],
                ['Ikan kembung', 'Ikan Laut', 46000, 9, 'kg', true, 'ikan-kembung'],
                ['Ikan cakalang', 'Ikan Laut', 42000, 5, 'kg', true, 'ikan-cakalang'],
                ['Kakap merah', 'Ikan Laut', 88000, 3, 'kg', true, 'kakap-merah'],
                ['Ikan tenggiri', 'Ikan Laut', 95000, 4, 'kg', true, null],
                ['Udang vaname', 'Udang & Kerang', 88000, 4.8, 'kg', true, 'udang-vaname'],
                ['Cumi-cumi', 'Cumi & Sotong', 78000, 3.5, 'kg', true, 'cumi-cumi'],
                ['Bakso ikan', 'Olahan & Frozen', 24000, 8, 'pack', false, 'bakso-ikan'],
                ['Bandeng presto', 'Olahan & Frozen', 28000, 6, 'pack', false, null],
                ['Bumbu racik ikan', 'Bumbu', 2500, 30, 'bungkus', false, null],
            ];

            foreach ($items as $i => [$name, $categoryName, $price, $stock, $unit, $weighed, $art]) {
                // Ilustrasi produk (bukan foto) dari database/seeders/assets/ikan.
                $source = $art ? __DIR__.'/assets/ikan/'.$art.'.jpg' : null;
                $imagePath = null;
                if ($source && is_file($source)) {
                    $imagePath = 'products/demo-ikan/'.$art.'.jpg';
                    Storage::disk('public')->put($imagePath, file_get_contents($source));
                }
                $category = ProductCategory::query()->firstOrCreate(
                    ['store_id' => $store->id, 'name' => $categoryName],
                    ['sort_order' => $i],
                );
                $product = Product::query()->updateOrCreate(['store_id' => $store->id, 'name' => $name], [
                    'sku' => 'IKN-'.str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT),
                    'price' => $price,
                    'cost_price' => round($price * 0.75),
                    'stock_quantity' => $stock,
                    'category' => $categoryName,
                    'product_category_id' => $category->id,
                    'unit' => $unit,
                    'allows_decimal' => $weighed,
                    'track_stock' => true,
                    'is_active' => true,
                    'images' => $imagePath ? [$imagePath] : null,
                ]);
                if ($weighed && ! in_array($categoryName, ['Udang & Kerang', 'Cumi & Sotong'], true)) {
                    $product->modifierGroups()->syncWithoutDetaching([$olah->id]);
                }

                // Kesegaran: ikan segar layak jual 2 hari sejak stok masuk. Kembung masuk kemarin
                // ("Jual hari ini"), cakalang masuk 3 hari lalu ("Lewat"), sisanya baru masuk hari ini.
                if ($weighed) {
                    $product->forceFill(['fresh_days' => 2])->save();
                    $arrived = match ($name) {
                        'Ikan kembung', 'Cumi-cumi' => now()->subDay(),
                        'Ikan cakalang' => now()->subDays(3),
                        default => now(),
                    };
                    StockMovement::query()->where('product_id', $product->id)->where('notes', 'Stok awal demo')->delete();
                    $movement = StockMovement::query()->create([
                        'store_id' => $store->id,
                        'product_id' => $product->id,
                        'user_id' => $owner->id,
                        'quantity_change' => $stock,
                        'type' => StockMovement::TYPE_PURCHASE,
                        'balance_after' => $stock,
                        'notes' => 'Stok awal demo',
                    ]);
                    $movement->forceFill(['created_at' => $arrived, 'updated_at' => $arrived])->save();
                }
            }
        });

        $this->command?->info('Demo toko ikan siap: '.self::EMAIL.' / '.$password);
    }
}
