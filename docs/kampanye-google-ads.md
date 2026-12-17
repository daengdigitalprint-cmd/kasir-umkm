# Kampanye Google Ads Search — Kasir UMKM

Disusun 16 Desember 2026 dari data Keyword Planner (Indonesia, Des 2025 – Nov 2026). Dokumen ini siap dipasang begitu akun Google Ads 154-786-2550 aktif lagi; belum ada yang dibuat di akun.

## Ringkasan

- **Jenis:** Search saja. Jaringan Display dan Search Partners dimatikan.
- **Target lokasi:** seluruh Indonesia, opsi "Presence" (orang yang berada di Indonesia). Riset lokal menunjukkan menargetkan Sulawesi Selatan saja hanya memberi ratusan pencarian per bulan dengan biaya per klik yang sama.
- **Bahasa:** Indonesia dan Inggris (banyak pengguna memakai antarmuka Google berbahasa Inggris).
- **Tahap 1:** dua kampanye, empat grup iklan, anggaran uji Rp50.000 per hari.
- **Konversi utama:** pendaftaran akun.

## Urutan pemasangan

| Tahap | Isi | Syarat membuka tahap ini |
|---|---|---|
| 1 | Kampanye Merek + kampanye Non-Merek (grup Gratis, Android, Umum) | Akun aktif dan pelacakan konversi sudah diuji |
| 2 | Grup Offline, PC, Stok Barang, dan jenis usaha (warung, kafe, laundry) | Tahap 1 berjalan 3–4 minggu dan biaya per pendaftar sudah diketahui |
| 3 | Kampanye Pesaing ("kasir pintar", "majoo kasir", "olsera pos") dengan anggaran sendiri | Tahap 1 menghasilkan pendaftar dengan biaya yang masih masuk hitungan di bawah |

Jangan membuka semua tahap sekaligus: anggaran uji terlalu kecil untuk dibagi ke banyak grup, dan data tiap grup jadi tidak cukup untuk dinilai.

## Anggaran dan hitungan balik modal

Anggaran uji tahap 1: **Rp50.000 per hari** (sekitar Rp1,5 juta per bulan), dibagi Rp5.000 untuk Merek dan Rp45.000 untuk Non-Merek. Google boleh membelanjakan sampai dua kali anggaran harian pada hari tertentu, tetapi totalnya diratakan per bulan.

Perkiraan hasil pada biaya per klik rata-rata Rp2.000 (sekitar 750 klik per bulan):

| Klik yang mendaftar | Pendaftar per bulan | Biaya per pendaftar |
|---|---|---|
| 5% | ±38 | ±Rp40.000 |
| 10% | ±75 | ±Rp20.000 |
| 15% | ±113 | ±Rp13.000 |

Persentase klik yang mendaftar belum diketahui; tabel ini skenario, bukan ramalan.

Batas biaya per pendaftar yang masih balik modal:

```
biaya maksimum per pendaftar = (% pendaftar yang jadi berbayar) × (rata-rata bulan berlangganan) × Rp99.000
```

Contoh: bila 5% pendaftar naik ke paket berbayar dan bertahan rata-rata 6 bulan, batasnya 0,05 × 6 × Rp99.000 ≈ **Rp30.000 per pendaftar**.

### Angka nyata dari database produksi (17 Desember 2026)

| Ukuran | Angka |
|---|---|
| Pendaftar pemilik toko (April–Desember 2026, tanpa akun demo) | 81 |
| Pernah membuat transaksi di kasir | 20 (±25%) |
| Pernah membayar langganan | 8 (±10% dari pendaftar, ±40% dari yang aktif berjualan) |
| Bayar bulanan / tahunan | 5 / 3 |
| Total pembayaran terkonfirmasi (langganan + add-on) | Rp7.254.000 |
| Pendapatan per pendaftar sejauh ini | ±Rp89.600 |
| Sama, tanpa satu pelanggan terbesar (54% pendapatan) | ±Rp42.000 |
| Jarak daftar ke bayar | 0–45 hari, tengahnya ±8 hari |

**Batas biaya per pendaftar yang dipakai: Rp25.000.** Angka nyata di atas Rp40.000–Rp90.000, tetapi (1) sampelnya hanya 8 pembayar dan setengah pendapatan datang dari satu pelanggan, (2) pendaftar dari kata kunci "gratis" kemungkinan lebih jarang membayar daripada rata-rata, dan (3) biaya layanan belum dikurangkan. Tinjau ulang batas ini setelah 50 pendaftar dari iklan.

Masalah terbesar yang terlihat bukan di iklan melainkan aktivasi: hanya ±25% pendaftar pernah membuat transaksi, padahal dari yang aktif berjualan ±40% akhirnya membayar.

## Pengaturan kampanye

| Pengaturan | Nilai |
|---|---|
| Jaringan | Google Search saja; Search Partners dan Display Network dimatikan |
| Lokasi | Indonesia; opsi lokasi "Presence" |
| Bahasa | Indonesian, English |
| Strategi bidding awal | Manual CPC (tanpa Enhanced CPC) |
| Pindah ke Maximize Conversions | Setelah kampanye mencapai 15 konversi per bulan |
| Pindah ke Target CPA | Setelah 30 konversi per bulan dan stabil; target di sekitar biaya aktual 30 hari terakhir |
| Jadwal & perangkat | Sepanjang hari, semua perangkat; diatur ulang setelah ada data |
| Penyesuaian lokasi (opsional) | Sulawesi Selatan +20%, bila pendampingan langsung di sana menjadi nilai jual |
| Auto-tagging | Aktif |
| Akhiran URL final | `utm_source=google&utm_medium=cpc&utm_campaign={campaignid}&utm_content={adgroupid}&utm_term={keyword}` |

Tawaran awal Manual CPC, diambil dari batas bawah Keyword Planner: grup Gratis Rp1.500, grup Android Rp2.000, grup Umum Rp3.000, Merek Rp1.000. Naikkan bertahap bila iklan jarang tampil.

## Pelacakan konversi

Situs memuat Google Tag Manager di semua halaman publik, dan aplikasi mengirim peristiwa `sign_up` ke dataLayer tepat satu kali setelah akun berhasil dibuat (kode: `resources/js/lib/analytics.ts`). Tag konversi dipasang di GTM dengan peristiwa itu sebagai pemicu.

1. Di Google Ads, buat tindakan konversi **"Daftar akun"** (kategori Sign-up, hitung satu per klik) sebagai konversi utama.
2. Di GTM, tambahkan tag **Conversion Linker** di semua halaman.
3. Di GTM, buat pemicu jenis **Custom Event** dengan nama peristiwa `sign_up`.
4. Di GTM, tambahkan tag **Google Ads Conversion Tracking** dengan ID dan label dari langkah 1, memakai pemicu dari langkah 3.
5. Uji dengan satu pendaftaran sungguhan lewat mode Preview GTM sebelum iklan dinyalakan: peristiwa `sign_up` harus muncul satu kali, dan tag konversi harus menyala pada peristiwa itu.

Peristiwa `sign_up` hanya terkirim untuk pendaftaran yang berhasil. Pendaftaran yang gagal validasi dan kunjungan ulang ke halaman pembuatan toko tidak mengirimnya.

**Cuplikan GTM:** sejak 17 Desember 2026 cuplikan di situs mengikuti urutan resmi Google (`gtm.start` didorong sebelum `gtm.js` dimuat), supaya pemicu Page View ("All Pages") menyala. Di langkah 5, pastikan tag Conversion Linker benar-benar menyala di setiap halaman.

Jangan menyalakan iklan sebelum langkah 5 lulus. Tanpa konversi, tidak ada cara menilai kata kunci mana yang layak dibayar.
---

Ad group structure:

**Kampanye `GOOG_Search_Merek`** (anggaran sendiri Rp5.000/hari)

- AG-Merek: `[kasir umkm]`, `[kasirumkm]`, `[maccapos]`, `[kasir umkm maccapos]`, `[kasir umkm login]`, `[aplikasi kasir umkm maccapos]` → RSA4. Halaman tujuan: `https://kasirumkm.web.id/`

**Kampanye `GOOG_Search_NonMerek_Kasir`** (anggaran sendiri Rp45.000/hari)

- AG-Gratis (pencari kasir gratis; tawaran termurah): `[aplikasi kasir gratis]`, `"aplikasi kasir gratis"`, `[kasir gratis]`, `[aplikasi kasir gratis selamanya]`, `[software kasir gratis]`, `[aplikasi pos gratis]`, `[kasir online gratis]`, `[pos kasir gratis]` → RSA1. Halaman tujuan: `https://kasirumkm.web.id/`
- AG-Android (pencari kasir untuk HP Android): `[aplikasi kasir android]`, `"aplikasi kasir android"`, `[aplikasi kasir gratis android]`, `[aplikasi kasir android gratis]`, `[aplikasi kasir android gratis selamanya]`, `[apk kasir]`, `[apk kasir gratis]`, `[aplikasi kasir hp]` → RSA2. Halaman tujuan: `https://kasirumkm.web.id/aplikasi-kasir-android`
- AG-Umum (pencari aplikasi kasir tanpa embel-embel): `[aplikasi kasir]`, `[aplikasi kasir online]`, `[kasir online]`, `[software kasir]`, `[program kasir]`, `[aplikasi kasir toko]`, `[aplikasi pos kasir]`, `[aplikasi kasir umkm]`, `"aplikasi kasir untuk umkm"` → RSA3. Halaman tujuan: `https://kasirumkm.web.id/`

Tanda `[ ]` berarti Exact, tanda `" "` berarti Phrase. Broad match tidak dipakai sampai kampanye punya 30 konversi per bulan dan smart bidding aktif.

Grup tahap 2, dibuat belakangan dengan pola yang sama:

| Grup | Kata kunci inti | Halaman tujuan |
|---|---|---|
| AG-Offline | `[aplikasi kasir offline]`, `[aplikasi kasir offline gratis]`, `[aplikasi kasir gratis offline]` | `/aplikasi-kasir-offline` |
| AG-PC | `[aplikasi kasir pc]`, `[aplikasi kasir untuk pc]`, `[aplikasi kasir laptop]`, `[web kasir]` | `/aplikasi-kasir-pc` |
| AG-Stok | `[aplikasi stok barang]`, `[aplikasi stok barang gratis]`, `[aplikasi persediaan barang]` | `/aplikasi-stok-barang` |
| AG-Warung | `[aplikasi kasir warung]`, `[aplikasi warung]`, `[aplikasi kasir toko sembako gratis]` | `/aplikasi-kasir-toko-kelontong` |
| AG-Kafe | `[aplikasi kasir cafe]`, `[kasir cafe]`, `[aplikasi kasir restoran]` | `/aplikasi-kasir-cafe` |
| AG-Laundry | `[aplikasi kasir laundry]`, `[kasir laundry]` | `/aplikasi-kasir-laundry` |

Catatan AG-Stok: tawaran bawahnya Rp5.925, sekitar empat kali grup Gratis, jadi masuk hanya bila hitungan balik modal masih longgar.

Negative keywords:

Tingkat kampanye (Non-Merek), semuanya Phrase kecuali disebut lain:

- Lowongan dan pekerjaan: `lowongan`, `loker`, `gaji`, `tugas kasir`, `kasir indomaret`, `kasir alfamart`
- Belajar dan tugas: `skripsi`, `makalah`, `jurnal`, `pdf`, `ppt`, `pengertian`, `adalah`, `cara membuat`
- Membuat sendiri: `excel`, `source code`, `github`, `php`, `vb`, `visual basic`, `java`, `coding`
- Bajakan: `crack`, `mod`, `full version`, `bajakan`
- Perangkat keras: `mesin kasir`, `printer`, `laci`, `komputer kasir`, `scanner`, `bekas`, `casio`
- Mainan: `mainan`, `game`, `kasir kasiran`
- Merek pesaing (dipindah ke kampanye Pesaing di tahap 3): `kasir pintar`, `majoo`, `moka`, `olsera`, `qasir`, `pawoon`, `ireap`, `nutapos`, `loyverse`, `griyo`
- Merek sendiri, **Exact** saja supaya "aplikasi kasir umkm" tetap lolos: `[kasir umkm]`, `[kasirumkm]`, `[maccapos]`

Kata `gratis`, `murah`, dan `download` **jangan** dijadikan negatif: paket gratis adalah penawaran utamanya.

Tingkat grup iklan (supaya tiap pencarian masuk ke satu grup saja):

- AG-Gratis: `android`, `apk`, `offline`, `pc`, `laptop`
- AG-Android: `pc`, `laptop`, `ios`, `iphone`
- AG-Umum: `gratis`, `android`, `apk`, `offline`, `pc`, `laptop`

Daftar ini titik awal. Setiap minggu buka laporan istilah penelusuran: istilah yang sudah mendapat 3 klik atau lebih tanpa konversi dan memang tidak relevan dijadikan negatif; istilah yang menghasilkan pendaftar tetapi belum jadi kata kunci ditambahkan sebagai Exact.

Sitelinks (≥4):

- Harga Paket (11) | Gratis selamanya atau berbayar (30) | Bayar bulanan atau tahunan (26) | `https://kasirumkm.web.id/#harga`
- Aplikasi Kasir Android (22) | Unduh gratis di Google Play (27) | Cetak struk via Bluetooth (25) | `https://kasirumkm.web.id/aplikasi-kasir-android`
- Aplikasi Stok Barang (20) | Stok terpotong otomatis (23) | Peringatan stok menipis (23) | `https://kasirumkm.web.id/aplikasi-stok-barang`
- Kasir untuk Kafe (16) | Opsi menu, QR meja, split bill (30) | HPP per gelas dari resep (24) | `https://kasirumkm.web.id/aplikasi-kasir-cafe`
- Kasir Toko Kelontong (20) | Scan barcode pakai kamera HP (28) | Catat utang pelanggan (21) | `https://kasirumkm.web.id/aplikasi-kasir-toko-kelontong`
- Video Tutorial (14) | Panduan per modul (17) | Dari pengaturan sampai laporan (30) | `https://kasirumkm.web.id/tutorial`

Batas: judul 25 karakter, tiap baris deskripsi 35 karakter.

Callouts (≥4, each ≤25 chars):

- Gratis Selamanya (16)
- Transaksi Tanpa Batas (21)
- Tanpa Kartu Kredit (18)
- Jalan di HP & Laptop (20)
- Cetak Struk Bluetooth (21)
- Tetap Jalan Saat Offline (24)
- Tanpa Biaya per Perangkat (25)

Structured snippets:

- Header **Types** (Jenis): Kafe, Restoran, Toko Kelontong, Toko Retail, Apotek, Laundry, Barbershop
- Header **Service catalog** (Katalog layanan): Kasir, Stok Barang, Laporan Penjualan, Pembelian, Piutang Pelanggan

RSA1 — AG-Gratis

Final URL: `https://kasirumkm.web.id/`
Path1: `kasir-gratis` Path2: `umkm`

Headlines (15, each ≤30 chars):

1. Aplikasi Kasir Gratis (21)
2. Kasir Gratis Selamanya (22)
3. Aplikasi Kasir untuk UMKM (25)
4. Transaksi Tanpa Batas (21)
5. Daftar Gratis, Langsung Pakai (29)
6. Tanpa Kartu Kredit (18)
7. Kasir di HP, Tablet, Laptop (27)
8. Cetak Struk via Bluetooth (25)
9. Stok Terpotong Otomatis (23)
10. Laporan Penjualan Harian (24)
11. Scan Barcode Pakai Kamera HP (28)
12. Tetap Jalan Saat Offline (24)
13. Kasir UMKM by MaccaPOS (22)
14. Mulai Jualan Hari Ini (21)
15. Paket Berbayar Rp99rb/Bulan (27)

Descriptions (4, each ≤90 chars):

1. Catat penjualan, kelola stok, dan cetak struk dari HP. Paket gratis selamanya. (78)
2. Transaksi tanpa batas di paket gratis. Daftar gratis, tanpa kartu kredit. (73)
3. Untuk warung, toko, kafe, laundry, dan apotek. Jalan di browser dan aplikasi Android. (85)
4. Penjualan tetap tercatat saat internet putus, lalu tersinkron saat tersambung lagi. (83)

Pinning: tidak ada yang disematkan.

RSA2 — AG-Android

Final URL: `https://kasirumkm.web.id/aplikasi-kasir-android`
Path1: `aplikasi-kasir` Path2: `android`

Headlines (15, each ≤30 chars):

1. Aplikasi Kasir Android (22)
2. Kasir Android Gratis (20)
3. Unduh di Google Play (20)
4. Kasir di HP Android Anda (24)
5. Gratis Selamanya (16)
6. Cetak Struk via Bluetooth (25)
7. Scan Barcode Pakai Kamera (25)
8. Tetap Jalan Saat Offline (24)
9. Untuk Android 6.0 ke Atas (25)
10. Tanpa Beli Mesin Kasir (22)
11. Transaksi Tanpa Batas (21)
12. Kasir UMKM by MaccaPOS (22)
13. Stok Terpotong Otomatis (23)
14. HP Jadi Mesin Kasir (19)
15. Daftar Gratis Sekarang (22)

Descriptions (4, each ≤90 chars):

1. Jadikan HP Android mesin kasir. Catat penjualan dan cetak struk ke printer Bluetooth. (85)
2. Unduh gratis di Google Play. Paket gratis selamanya dengan transaksi tanpa batas. (81)
3. Scan barcode pakai kamera HP, stok berkurang otomatis, laporan langsung terlihat. (81)
4. Penjualan tetap tercatat saat sinyal hilang dan tersinkron saat internet kembali. (81)

Pinning: tidak ada yang disematkan.

RSA3 — AG-Umum

Final URL: `https://kasirumkm.web.id/`
Path1: `aplikasi-kasir` Path2: `umkm`

Headlines (15, each ≤30 chars):

1. Aplikasi Kasir Online (21)
2. Aplikasi Kasir untuk Toko (25)
3. Software Kasir UMKM (19)
4. Kasir, Stok, dan Laporan (24)
5. Coba Gratis Tanpa Batas Waktu (29)
6. Tanpa Instal di Komputer (24)
7. Kasir UMKM by MaccaPOS (22)
8. Banyak Kasir, Satu Akun Toko (28)
9. Catat Tunai, QRIS, Transfer (27)
10. Laporan Bisa Ekspor Excel (25)
11. Paket Berbayar Rp99rb/Bulan (27)
12. Untuk Warung, Toko, dan Kafe (28)
13. Pantau Toko dari HP (19)
14. Data Tersimpan di Server (24)
15. Daftar Gratis Sekarang (22)

Descriptions (4, each ≤90 chars):

1. Aplikasi kasir berbasis web: kasir, stok, dan laporan dalam satu akun. Mulai gratis. (84)
2. Dipakai di HP, tablet, dan laptop dengan akun yang sama. Tanpa biaya per perangkat. (83)
3. Mode khusus untuk kafe, restoran, toko retail, apotek, laundry, dan barbershop. (79)
4. Paket gratis selamanya. Paket berbayar Rp99rb per bulan per outlet, bisa bulanan. (81)

Pinning: tidak ada yang disematkan.

RSA4 — AG-Merek

Final URL: `https://kasirumkm.web.id/`
Path1: `kasir-umkm` Path2: `resmi`

Headlines (15, each ≤30 chars):

1. Kasir UMKM by MaccaPOS (22)
2. Kasir UMKM: Situs Resmi (23)
3. Masuk ke Kasir UMKM (19)
4. Daftar Kasir UMKM Gratis (24)
5. Aplikasi Kasir untuk UMKM (25)
6. Paket Gratis Selamanya (22)
7. Unduh Aplikasi Android (22)
8. Lihat Harga Paket (17)
9. Panduan & Video Tutorial (24)
10. Kasir, Stok, dan Laporan (24)
11. Transaksi Tanpa Batas (21)
12. Tanpa Kartu Kredit (18)
13. Cetak Struk via Bluetooth (25)
14. Tetap Jalan Saat Offline (24)
15. kasirumkm.web.id (16)

Descriptions (4, each ≤90 chars):

1. Situs resmi Kasir UMKM by MaccaPOS. Masuk ke akun Anda atau daftar gratis sekarang. (83)
2. Aplikasi kasir untuk UMKM: catat penjualan, kelola stok, dan lihat laporan dari HP. (83)
3. Paket gratis selamanya dengan transaksi tanpa batas. Tanpa kartu kredit. (72)
4. Tersedia di browser HP, tablet, laptop, dan sebagai aplikasi Android di Google Play. (84)

Pinning: Headline 1 disematkan di posisi 1, supaya nama merek selalu tampil.

---

## Hal yang harus tetap benar di teks iklan

Setiap klaim di atas sudah dicocokkan dengan aplikasi per 16 Desember 2026. Ubah teksnya bila salah satu berubah:

- **Rp99rb per bulan:** harga paket GrowUp saat ini; ganti bila harga berubah.
- **Gratis selamanya, transaksi tanpa batas:** paket Starter, dengan batas 30 produk dan 50 pelanggan. Batas itu tidak disebut di iklan, jadi halaman tujuan harus tetap menyebutnya.
- **Tetap jalan saat offline:** yang berjalan offline adalah penjualan di kasir; masuk dan sinkron tetap butuh internet.
- **Android 6.0 ke atas:** sesuai versi aplikasi di Google Play.

Yang sengaja tidak dipakai: klaim "terbaik" atau "nomor 1", jumlah pengguna, dan nama pesaing di teks iklan.

## Sebelum menyalakan iklan

- [ ] Banding diterima dan akun aktif
- [ ] Verifikasi pengiklan selesai
- [ ] Metode pembayaran ditambahkan (akun prabayar: isi saldo dulu)
- [ ] Konversi "Daftar akun" teruji dengan satu pendaftaran sungguhan
- [ ] Search Partners dan Display Network dimatikan di kedua kampanye
- [ ] Opsi lokasi diubah ke "Presence"
- [ ] Daftar kata kunci negatif terpasang
- [ ] Kampanye desain logo yang lama tetap dijeda, supaya tidak ikut memakan saldo

## Pemeriksaan mingguan

Catat delapan angka ini tiap minggu: belanja, klik, pendaftar, biaya per pendaftar, pendaftar yang membuat toko, pendaftar yang naik ke berbayar, pangsa tayangan Search, dan istilah penelusuran yang paling boros.

- **Pangsa tayangan hilang karena anggaran** berarti iklannya layak tetapi kehabisan uang: naikkan anggaran paling banyak 20% sekali naik, lalu tunggu 3–5 hari.
- **Pangsa tayangan hilang karena peringkat** berarti tawaran atau kualitas iklan kurang: periksa kecocokan kata kunci, teks iklan, dan halaman tujuan sebelum menaikkan tawaran.
- **Jangan menilai grup iklan dari satu minggu.** Dengan anggaran ini, satu grup bisa hanya mendapat puluhan klik per minggu, dan nol pendaftar dari jumlah sekecil itu belum berarti apa-apa.
