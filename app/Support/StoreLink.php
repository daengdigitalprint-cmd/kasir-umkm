<?php

namespace App\Support;

use App\Models\Store;
use App\Models\StoreSlugRedirect;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tautan toko (slug) untuk halaman publik seperti /antar/{slug}.
 *
 * Slug dibuat otomatis dari nama toko saat mendaftar. Di sini pemilik bisa menggantinya;
 * tautan lama tetap dialihkan ke yang baru (lihat StoreSlugRedirect).
 */
final class StoreLink
{
    public const MIN_LENGTH = 3;

    public const MAX_LENGTH = 60;

    /** Rapikan masukan pengguna menjadi slug: huruf kecil, angka, dan tanda hubung. */
    public static function normalize(?string $raw): string
    {
        return Str::slug(trim((string) $raw));
    }

    /**
     * Ganti tautan toko. Melempar ValidationException (field `slug`) bila tidak valid
     * atau sudah dipakai toko lain (termasuk sebagai tautan lama toko lain).
     */
    public static function change(Store $store, ?string $raw): string
    {
        $slug = self::normalize($raw);

        if (mb_strlen($slug) < self::MIN_LENGTH || mb_strlen($slug) > self::MAX_LENGTH) {
            throw ValidationException::withMessages([
                'slug' => 'Tautan harus '.self::MIN_LENGTH.'–'.self::MAX_LENGTH.' karakter: huruf, angka, dan tanda hubung.',
            ]);
        }

        if ($slug === $store->slug) {
            return $slug;
        }

        $taken = Store::query()->where('slug', $slug)->whereKeyNot($store->id)->exists()
            || StoreSlugRedirect::query()->where('old_slug', $slug)->where('store_id', '!=', $store->id)->exists();
        if ($taken) {
            throw ValidationException::withMessages(['slug' => 'Tautan "'.$slug.'" sudah dipakai toko lain. Coba nama lain.']);
        }

        DB::transaction(function () use ($store, $slug) {
            $old = $store->slug;

            // Kembali ke tautan lama milik sendiri: baris pengalihannya tidak diperlukan lagi.
            StoreSlugRedirect::query()->where('store_id', $store->id)->where('old_slug', $slug)->delete();
            if ($old) {
                StoreSlugRedirect::query()->updateOrCreate(['old_slug' => $old], ['store_id' => $store->id]);
            }

            $store->forceFill(['slug' => $slug])->save();
        });

        return $slug;
    }

    /**
     * Cari toko dari slug di URL publik.
     *
     * @return array{0: ?Store, 1: bool} Toko (atau null) dan apakah slug itu tautan lama (perlu dialihkan).
     */
    public static function resolve(string $slug): array
    {
        $store = Store::query()->where('slug', $slug)->first();
        if ($store) {
            return [$store, false];
        }

        $redirect = StoreSlugRedirect::query()->where('old_slug', $slug)->with('store')->first();

        return [$redirect?->store, $redirect?->store !== null];
    }
}
