<?php

declare(strict_types=1);

namespace App\Services\SalesBot;

/**
 * Menentukan apakah sebuah chat dari nomor yang belum dikenal membahas Kasir UMKM.
 *
 * Dipakai saat nomor pusat juga nomor pribadi admin: chat yang tidak membahas
 * produk tidak dibalas bot dan tidak disimpan di inbox. Pencocokan memakai kata
 * kunci di server, bukan AI, supaya isi chat pribadi tidak pernah dikirim ke
 * penyedia AI.
 */
final class TopicFilter
{
    /** Frasa yang cukup berdiri sendiri. */
    private const PHRASES = [
        'kasir umkm', 'kasirumkm', 'maccapos', 'macca pos',
        'aplikasi kasir', 'app kasir', 'apk kasir', 'apps kasir', 'software kasir', 'program kasir', 'sistem kasir', 'mesin kasir',
        'aplikasi pos', 'point of sale', 'aplikasi toko', 'aplikasi jualan', 'aplikasi stok', 'aplikasi penjualan',
    ];

    /** "kasir" baru dianggap soal produk bila disertai salah satu kata ini. */
    private const WITH_KASIR = [
        'aplikasi', 'aplikasinya', 'app', 'apk', 'daftar', 'langganan', 'berlangganan', 'paket', 'harga', 'biaya', 'demo', 'trial',
        'coba', 'fitur', 'gratis', 'berbayar', 'toko', 'usaha', 'struk', 'stok', 'laporan', 'printer', 'install', 'download', 'unduh',
    ];

    /**
     * @param  string|null  $extra  kata kunci tambahan dari admin, dipisah koma atau baris baru
     */
    public static function isAboutProduct(string $text, ?string $extra = null): bool
    {
        $text = ' '.mb_strtolower((string) preg_replace('/\s+/u', ' ', $text)).' ';

        foreach (array_merge(self::PHRASES, self::extraPhrases($extra)) as $phrase) {
            if (str_contains($text, $phrase)) {
                return true;
            }
        }

        if (preg_match('/(?<![\p{L}])kasir/u', $text) !== 1) {
            return false;
        }

        foreach (self::WITH_KASIR as $word) {
            if (preg_match('/(?<![\p{L}])'.preg_quote($word, '/').'(?![\p{L}])/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function extraPhrases(?string $extra): array
    {
        return collect(preg_split('/[,\n]+/u', mb_strtolower((string) $extra)) ?: [])
            ->map(fn (string $phrase) => trim($phrase))
            // Frasa terlalu pendek akan menangkap chat pribadi.
            ->filter(fn (string $phrase) => mb_strlen($phrase) >= 4)
            ->values()
            ->all();
    }
}
