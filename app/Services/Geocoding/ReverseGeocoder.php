<?php

namespace App\Services\Geocoding;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Titik peta → teks alamat (reverse geocoding) untuk form pesan antar.
 *
 * Penyedia dipilih lewat config('services.geocoding.driver'):
 *  - 'nominatim' (bawaan): OpenStreetMap, gratis tanpa kunci API. Aturan pemakaiannya
 *    maksimal 1 permintaan per detik dan wajib memakai User-Agent yang jelas, jadi
 *    hasil di-cache per titik (dibulatkan ±11 m) dan permintaan keluar dibatasi.
 *  - 'none': dimatikan; pembeli mengetik alamat sendiri.
 * Penyedia lain (mis. Google Geocoding) cukup ditambahkan sebagai cabang di lookup().
 *
 * Gagal atau dibatasi → null. Pemanggil tidak boleh menggagalkan pesanan karenanya.
 */
class ReverseGeocoder
{
    private const CACHE_DAYS = 30;

    public function lookup(float $latitude, float $longitude): ?string
    {
        $driver = (string) config('services.geocoding.driver', 'nominatim');
        if ($driver !== 'nominatim') {
            return null;
        }

        $lat = round($latitude, 4);
        $lng = round($longitude, 4);
        $key = "geocoding:reverse:{$driver}:{$lat},{$lng}";

        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }

        // Batas penyedia berlaku untuk seluruh aplikasi, bukan per pengunjung.
        $address = RateLimiter::attempt('geocoding:nominatim', 1, fn () => $this->viaNominatim($lat, $lng) ?? false, 1);
        if (! is_string($address) || $address === '') {
            return null;
        }

        Cache::put($key, $address, now()->addDays(self::CACHE_DAYS));

        return $address;
    }

    private function viaNominatim(float $lat, float $lng): ?string
    {
        try {
            $response = Http::withHeaders([
                'User-Agent' => $this->userAgent(),
                'Accept-Language' => 'id',
            ])
                ->timeout(5)
                ->get(rtrim((string) config('services.geocoding.nominatim_url'), '/').'/reverse', array_filter([
                    'format' => 'jsonv2',
                    'lat' => $lat,
                    'lon' => $lng,
                    'zoom' => 18,
                    'addressdetails' => 1,
                    'email' => config('services.geocoding.email'),
                ], fn ($value) => $value !== null && $value !== ''));

            if (! $response->successful()) {
                return null;
            }

            return self::formatNominatim((array) $response->json());
        } catch (\Throwable $e) {
            Log::warning('[geocoding] reverse gagal', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Susun alamat ringkas gaya Indonesia: jalan + nomor, lingkungan/kelurahan, kecamatan,
     * kota/kabupaten, provinsi, kode pos. Bila rinciannya kosong, pakai display_name apa adanya.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function formatNominatim(array $payload): ?string
    {
        $a = is_array($payload['address'] ?? null) ? $payload['address'] : [];
        $pick = function (array $keys) use ($a): ?string {
            foreach ($keys as $k) {
                $v = isset($a[$k]) ? trim((string) $a[$k]) : '';
                if ($v !== '') {
                    return $v;
                }
            }

            return null;
        };

        $road = $pick(['road', 'pedestrian', 'footway', 'path', 'residential']);
        if ($road !== null && ($number = $pick(['house_number'])) !== null) {
            $road .= ' No. '.$number;
        }

        $parts = array_filter([
            $pick(['amenity', 'building', 'shop', 'office']),
            $road,
            $pick(['neighbourhood', 'hamlet', 'quarter']),
            $pick(['village', 'suburb']),
            $pick(['city_district', 'district', 'subdistrict', 'municipality']),
            $pick(['city', 'town', 'county', 'regency']),
            $pick(['state', 'region']),
            $pick(['postcode']),
        ]);
        // Nama yang sama bisa muncul di dua tingkat (mis. kota = kabupaten).
        $parts = array_values(array_unique($parts));

        $text = $parts !== [] ? implode(', ', $parts) : trim((string) ($payload['display_name'] ?? ''));

        return $text !== '' ? mb_substr($text, 0, 500) : null;
    }

    private function userAgent(): string
    {
        $custom = trim((string) config('services.geocoding.user_agent'));

        return $custom !== '' ? $custom : sprintf('%s (%s)', config('app.name', 'Laravel'), config('app.url'));
    }
}
