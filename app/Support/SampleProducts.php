<?php

namespace App\Support;

/**
 * Produk contoh untuk toko baru, supaya pemilik bisa langsung mencoba kasir
 * tanpa mengisi formulir produk lengkap.
 *
 * Data di produksi (Des 2026): 34 dari 72 pemilik yang membuat toko tidak pernah
 * menambah satu produk pun. Produk contoh + produk cepat menurunkan hambatan itu.
 *
 * Kategori harus ada di BusinessTypePresets::catalog() untuk jenis usaha yang sama.
 * Jenis usaha tanpa daftar di sini (apotek, laundry, barbershop, ikan) tidak
 * mendapat tombol produk contoh: apotek butuh golongan obat, laundry & ikan dijual
 * per kg, barbershop & ikan sudah punya contoh sendiri di halaman Produk.
 */
final class SampleProducts
{
    /**
     * @return list<array{name: string, price: int, category: string, unit: string}>|null
     */
    public static function forType(?string $businessType): ?array
    {
        return match ($businessType ?? 'general') {
            'general' => [
                ['name' => 'Air Mineral 600 ml', 'price' => 4000, 'category' => 'Umum', 'unit' => 'pcs'],
                ['name' => 'Kopi Sachet', 'price' => 2000, 'category' => 'Umum', 'unit' => 'pcs'],
                ['name' => 'Mi Instan Goreng', 'price' => 3500, 'category' => 'Umum', 'unit' => 'pcs'],
                ['name' => 'Roti Isi', 'price' => 6000, 'category' => 'Umum', 'unit' => 'pcs'],
                ['name' => 'Teh Botol', 'price' => 5000, 'category' => 'Umum', 'unit' => 'pcs'],
                ['name' => 'Kantong Plastik', 'price' => 500, 'category' => 'Lainnya', 'unit' => 'pcs'],
            ],
            'retail' => [
                ['name' => 'Beras 5 kg', 'price' => 75000, 'category' => 'Sembako', 'unit' => 'pcs'],
                ['name' => 'Minyak Goreng 1 Liter', 'price' => 18000, 'category' => 'Sembako', 'unit' => 'pcs'],
                ['name' => 'Gula Pasir 1 kg', 'price' => 17000, 'category' => 'Sembako', 'unit' => 'pcs'],
                ['name' => 'Air Mineral 600 ml', 'price' => 4000, 'category' => 'Minuman', 'unit' => 'pcs'],
                ['name' => 'Mi Instan Goreng', 'price' => 3500, 'category' => 'Sembako', 'unit' => 'bungkus'],
                ['name' => 'Sabun Mandi', 'price' => 4500, 'category' => 'Perlengkapan Mandi', 'unit' => 'pcs'],
            ],
            'fnb' => [
                ['name' => 'Kopi Susu', 'price' => 18000, 'category' => 'Minuman', 'unit' => 'gelas'],
                ['name' => 'Es Teh Manis', 'price' => 6000, 'category' => 'Minuman', 'unit' => 'gelas'],
                ['name' => 'Nasi Goreng', 'price' => 20000, 'category' => 'Makanan Utama', 'unit' => 'porsi'],
                ['name' => 'Mi Goreng', 'price' => 18000, 'category' => 'Makanan Utama', 'unit' => 'porsi'],
                ['name' => 'Kentang Goreng', 'price' => 15000, 'category' => 'Camilan', 'unit' => 'porsi'],
                ['name' => 'Air Mineral', 'price' => 5000, 'category' => 'Minuman', 'unit' => 'pcs'],
            ],
            'bakery' => [
                ['name' => 'Roti Sobek', 'price' => 15000, 'category' => 'Roti Manis', 'unit' => 'pcs'],
                ['name' => 'Roti Tawar', 'price' => 16000, 'category' => 'Roti Tawar', 'unit' => 'pcs'],
                ['name' => 'Donat Gula', 'price' => 5000, 'category' => 'Roti Manis', 'unit' => 'pcs'],
                ['name' => 'Bolu Pandan', 'price' => 35000, 'category' => 'Kue Basah', 'unit' => 'loyang'],
                ['name' => 'Nastar', 'price' => 85000, 'category' => 'Kue Kering', 'unit' => 'kotak'],
                ['name' => 'Brownies Potong', 'price' => 10000, 'category' => 'Kue Basah', 'unit' => 'slice'],
            ],
            default => null,
        };
    }

    /** Jenis usaha yang boleh memakai produk cepat (nama + harga) dari dashboard. */
    public static function allowsQuickProduct(?string $businessType): bool
    {
        // Apotek wajib golongan obat; ikan & laundry dijual per kg (butuh desimal).
        return ! in_array($businessType ?? 'general', ['pharmacy', 'fish', 'laundry'], true);
    }

    /** Satuan bawaan produk cepat per jenis usaha (satuan pertama di katalog). */
    public static function defaultUnit(?string $businessType): string
    {
        return BusinessTypePresets::catalog($businessType ?? 'general')['units'][0] ?? 'pcs';
    }
}
