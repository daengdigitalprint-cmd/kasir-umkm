# Rencana Implementasi: Jenis Usaha Pangan Segar (Ikan / Ayam / Daging)

Status: **rencana, belum diimplementasi** · Dibuat: 11 Des 2026
Referensi: video "Bisnis Ikan Segar OS" (LABQ Digital), analisa di sesi Claude 11 Des 2026.
Di luar cakupan: **asisten suara** (ditunda), integrasi timbangan digital.

---

## 1. Tujuan

Pedagang ikan/ayam/daging bisa melayani pembeli di kasir dengan cara pasar:

1. "Nila sekilo, dibersihkan" → pilih berat cepat + jasa olah, jasa olah ikut terhitung per kg.
2. "Lele 20 ribu" → ketik nominal, berat dihitung otomatis.
3. "Kurangi dong, 34 ribu sekilo" → harga per kg bisa ditawar, tercatat sebagai diskon.
4. Pemilik tahu ikan mana yang harus dijual hari ini dan mana yang sudah lewat.
5. Pemilik tahu pendapatan jasa olah (bersihkan/potong/fillet) terpisah: "uang bocor" tertutup.

Prinsip: fitur timbang (poin 1–3) **berlaku umum** untuk semua produk `allows_decimal`
(beras curah, sayur, daging, dst.), bukan khusus jenis usaha baru. Jenis usaha baru
hanya **preset** yang menyalakan dan mengisi semuanya.

## 2. Temuan dari kode (yang sudah ada)

| Kebutuhan | Kondisi sekarang | Dampak ke rencana |
|---|---|---|
| Qty desimal | `allows_decimal`, langkah 0,25 (`POS/Index.vue` `qtyStep`), presisi 4 desimal (`ProductQuantity`) | Tinggal tambah UI tombol cepat |
| Jasa olah per kg | Harga modifier **dijumlahkan ke harga satuan lalu dikali qty** (`POSController::processPayment` ±baris 804–816: `$unitPrice = $baseUnit + $modifierUnitSum; $lineTotal = $unitPrice * $qty`) | **Sudah per kg secara otomatis.** Cukup pakai Grup Pilihan "pilih satu" (`ModifierGroup::SELECTION_SINGLE`), yang tersedia untuk semua jenis usaha (`OptionGroupsPicker` tidak di-gate F&B) |
| Harga ditawar | Harga dari browser **diabaikan**, server selalu hitung sendiri. Yang ada: `line_discount` per baris, dibatasi `ProductDiscountFeatures::enabled()` + batas diskon kasir → butuh persetujuan | Tawar = diskon per baris. Reuse batas & persetujuan yang ada |
| Struk WA | Sudah ada (`POS/Index.vue` ±baris 4217, `wa.me`) | Tidak perlu dikerjakan |
| Kasbon, daftar kulakan | Piutang & `ShoppingList` sudah ada | Tidak perlu dikerjakan |
| Umur stok | `StockMovement` mencatat stok masuk; `ProductBatch` (ED per batch) terlalu berat untuk pedagang ikan | Umur stok dihitung dari stok masuk terakhir |
| Alasan susut | `StockAdjustment::REASON_DAMAGE/EXPIRED/...` | Cukup tambah label/alasan "Susut/Busuk" atau pakai `damage` |
| Jenis usaha | `BusinessTypePresets::TYPES` (7 jenis), dirujuk di ±14 file | Lihat Fase 4 |

## 3. Fase & tugas

### Fase 1 — Layar timbang di kasir (umum, semua jenis usaha)

**F1.1 Sheet "Tambah ke keranjang" untuk produk desimal**
- `resources/js/pages/POS/Index.vue` (atau komponen baru `components/pos/WeighSheet.vue`
  supaya Index.vue tidak makin besar).
- Muncul saat produk `allows_decimal` diketuk (menggantikan langsung-masuk-keranjang),
  dan saat ubah baris keranjang.
- Isi: nama, harga/satuan, stok · tab **Jumlah (kg) | Senilai rupiah** · tombol cepat
  · stepper − / + (langkah 0,25) · input harga per satuan (F1.3) · grup jasa olah
  (modifier, tampil di sheet yang sama, bukan popup kedua) · subtotal · Batal / Tambah.
- Tombol cepat berat: default `0,25 / 0,5 / 1 / 2` mengikuti satuan produk
  (kg → kg; gram → 250/500/1000). Bisa diatur di pengaturan toko (opsional, F1 cukup default).
- Tombol cepat nominal: `Rp2.000 / 5.000 / 10.000 / 20.000`.
- Satuan selain berat (ekor, ikat) yang `allows_decimal` tetap dapat sheet, tanpa tab rupiah? → **Tetap tampilkan**; rupiah dibagi harga satuan berlaku untuk apa pun.
- Saklar toko `settings.weigh_sheet_enabled` (default **on** untuk jenis usaha pangan segar
  & retail, **off** untuk lainnya agar kasir yang sudah biasa tidak berubah alurnya).

**F1.2 Mode "Senilai rupiah" (perlu perubahan server)**
- Payload item baru: `target_amount` (nullable, numeric, > 0). Hanya untuk produk `allows_decimal`.
- Server (`processPayment`, `storeOrderHold`, `payOrderHold`; validasi di ±baris 481 & 1468):
  1. Hitung harga satuan bersih = harga dasar + modifier − potongan tawar per satuan.
  2. `qty = round(target_amount / harga_bersih, 4)`, normalisasi via `ProductQuantity`.
  3. Validasi stok seperti biasa.
  4. `total_price` baris = `target_amount` persis; selisih pembulatan (maks ≈ Rp2) diserap.
     Simpan `target_amount` di `transaction_items.product_snapshot` (atau kolom baru,
     lihat §4) supaya struk & laporan tahu baris ini dijual per nominal.
- Klien menampilkan pratinjau berat ("Dapat 0,741 kg") dengan rumus yang sama; server tetap sumber kebenaran.
- `cartToHoldItems()` (±baris 3204) dan pemulihan bill tersimpan harus membawa `target_amount`.

**F1.3 Tawar harga per satuan**
- Payload item baru: `negotiated_unit_price` (nullable, ≤ harga dasar; tawar naik tidak diizinkan).
- Server mengubahnya jadi `line_discount = (harga_dasar − harga_tawar) × qty`, lalu lewat
  jalur yang sama dengan diskon manual: hormati `ProductDiscountFeatures::enabled()` dan
  `$cashierDiscountLimit` → bila melebihi batas, `needsDiscountApproval` seperti sekarang.
- Bila modul diskon per produk mati, input harga di sheet disembunyikan.
- Struk: baris menampilkan "1 kg × Rp34.000" (harga tawar), bukan harga katalog + diskon terpisah
  → sesuaikan `receiptPlainText.ts` & `Invoice.vue` agar baris dengan `negotiated_unit_price` dirender ringkas.
- Laporan diskon: tetap terbaca sebagai diskon (alasan "tawar" bila kolom alasan ada).

**F1.4 Tampilan struk & keranjang**
- Qty desimal ditulis dengan koma dan satuan: `0,741 kg`, bukan `0.741`.
- Jasa olah ditulis "Ikan nila · Bersihkan" seperti modifier saat ini (cek format sudah sesuai).

### Fase 2 — Jasa olah & laporannya

**F2.1 Preset grup "Jasa olah"**
- Grup Pilihan "pilih satu", opsi: Tanpa olah (0), Bersihkan (2.000), Potong (1.000), Fillet (8.000).
- Dibuat otomatis saat toko memilih jenis usaha pangan segar (Fase 4), ditempel ke produk
  kategori ikan/ayam/daging. Harga bisa diubah pemilik.
- UI: label harga opsi diberi akhiran "/kg" bila produk satuan berat (hanya teks;
  hitungan sudah per satuan).

**F2.2 Laporan pendapatan jasa olah**
- Sumber: `transaction_items.modifiers` (snapshot JSON `{key,label,price}`) × `quantity`.
- Tempat: kartu baru di laporan penjualan / produk: "Pendapatan opsi tambahan" per label.
  Berguna juga untuk F&B (topping), jadi dibuat umum.
- Perhatikan: query JSON di MySQL & SQLite (tes) — lebih aman agregasi di PHP per periode,
  atau simpan ringkasan modifier di kolom terpisah bila volume besar.

### Fase 3 — Kesegaran & susut

**F3.1 Umur jual produk**
- Kolom baru `products.fresh_days` (nullable smallint): berapa hari produk layak jual.
  Diisi di form produk, bagian stok (tampil hanya bila jenis usaha pangan segar atau saklar aktif).
- Umur stok = hari sejak `StockMovement` masuk terakhir (pembelian, penyesuaian masuk, transfer masuk).
  Keterbatasan: tidak FIFO per batch; bila stok lama tercampur stok baru, umur ikut baru.
  Cukup untuk v1; pemilik yang butuh presisi bisa pakai pelacakan batch yang sudah ada.
- Hitung di server saat memuat produk kasir (satu query agregat `MAX(created_at)` per produk
  untuk tipe masuk, jangan N+1).

**F3.2 Lencana di kartu produk kasir**
- `umur ≥ fresh_days − 1` → kuning **"Jual hari ini"**; `umur > fresh_days` → merah **"Lewat"**.
- Lencana hanya bila stok > 0.

**F3.3 Peringatan dasbor & susut**
- Kartu dasbor "Ikan harus habis hari ini" (daftar produk lencana kuning/merah).
- Alasan penyesuaian stok "Susut / busuk" (pakai `REASON_DAMAGE` dengan label disesuaikan
  untuk jenis usaha ini, atau konstanta baru `REASON_SPOILAGE`) agar kerugian terlihat di laporan.

### Fase 4 — Jenis usaha baru (preset)

Kunci: `fresh` · Label: **"Ikan / Ayam / Daging Segar"** (keputusan nama final masih terbuka,
alternatif: "Ikan & Seafood").

| File | Perubahan |
|---|---|
| `app/Support/BusinessTypePresets.php` | `TYPES['fresh']`; katalog: kategori Ikan air tawar, Ikan laut, Udang & kerang, Cumi & sotong, Ayam, Daging, Olahan & frozen, Lainnya; satuan kg, gram, ekor, pack, ikat |
| `app/Http/Controllers/StoreSettingsController.php` | `featureDefaultsForType('fresh')`: resep/produksi off; nyalakan `weigh_sheet_enabled`, diskon per produk; buat grup Jasa olah (F2.1) saat `wasChanged('business_type')` |
| `app/Support/UiMode.php` | `CORE_BY_BUSINESS_TYPE['fresh']` bila perlu menu tambahan (mis. daftar belanja) |
| `app/Support/StoreDefaultProductCategories.php` | otomatis dari preset |
| `resources/js/pages/settings/Profile.vue`, `auth/Register.vue` | opsi baru di pilihan jenis usaha |
| `app/Http/Controllers/Auth/RegisteredUserController.php`, `StoreController.php`, `Settings/ProfileController.php`, `AdLandingController.php` | cek validasi `in:` jenis usaha ikut daftar baru |
| `app/Services/SalesBot/BusinessKnowledge.php` | pengetahuan bot WA untuk jenis usaha ini (hanya fitur yang benar-benar ada) |
| `app/Support/AdLeadQualifier.php`, `KotaLayanan.php`, `Prospecting/OsmProspectSource.php` | pemetaan jenis usaha (mis. tag OSM `shop=seafood`, `shop=butcher`) |
| `app/Support/MobileDefaultData.php` | data awal aplikasi mobile bila dipakai |
| Seeder/produk contoh | produk contoh: Ikan nila, lele, bandeng, kembung, udang vaname, ayam potong (allows_decimal, satuan kg, fresh_days) |

### Fase 5 — Pemasaran (setelah Fase 1–4 rilis)

- Halaman SEO `aplikasi-kasir-penjual-ikan` (dan/atau `...-ayam-potong`) di `app/Support/JenisUsaha.php`
  — hanya klaim fitur yang sudah ada (aturan di file tersebut).
- Akun demo etalase penjual ikan untuk screenshot.
- Video: "Lele 20 ribu? Berat dihitung otomatis", "Biaya bersihin lupa ditagih = uang bocor".

## 4. Perubahan database

| Tabel | Kolom | Catatan |
|---|---|---|
| `products` | `fresh_days` smallint unsigned nullable | Fase 3 |
| `transaction_items` | `target_amount` decimal(14,2) nullable | Fase 1; alternatif simpan di `product_snapshot` tanpa migrasi |
| `transaction_items` | `negotiated_unit_price` decimal(14,2) nullable | Fase 1; untuk struk & laporan tawar |
| `stores.settings` (JSON) | `weigh_sheet_enabled`, `weigh_quick_amounts`, `weigh_quick_nominals` | tanpa migrasi |

Rekomendasi: pakai **kolom** untuk `target_amount` & `negotiated_unit_price` (mudah dilaporkan), bukan JSON.

## 5. Pengujian

- Feature test `processPayment`:
  - qty desimal + jasa olah: 1 kg nila Rp36.000 + Bersihkan 2.000 → total 38.000.
  - mode rupiah: lele Rp26.000/kg + Potong 1.000, target 20.000 → qty 0,7407, total tepat 20.000, stok berkurang 0,7407.
  - mode rupiah melebihi stok → ditolak.
  - tawar 88.000 → 80.000 × 1,2 kg → `line_discount` 9.600; melebihi batas kasir → butuh persetujuan; modul diskon mati → `negotiated_unit_price` diabaikan/ditolak.
  - tawar di atas harga dasar → ditolak.
  - `storeOrderHold` + `payOrderHold` membawa `target_amount` & `negotiated_unit_price` dengan hasil sama.
- Unit test perhitungan umur stok & lencana (batas `fresh_days − 1` dan `> fresh_days`).
- Ganti jenis usaha ke `fresh` → kategori, grup Jasa olah, dan saklar terbentuk sekali (tidak dobel bila diganti bolak-balik).
- Uji manual di HP (layar sentuh): sheet timbang, tombol cepat, numpad nominal.

## 6. Urutan & perkiraan

| Fase | Isi | Perkiraan |
|---|---|---|
| 1 | Sheet timbang, mode rupiah, tawar, format struk | 2–3 hari |
| 2 | Preset jasa olah + laporan opsi tambahan | 0,5–1 hari |
| 3 | Umur jual, lencana, dasbor, alasan susut | 1–1,5 hari |
| 4 | Jenis usaha `fresh` + preset + bot + produk contoh | 1 hari |
| 5 | SEO, demo, video | terpisah |

Fase 1 bisa dirilis sendiri (bermanfaat untuk toko retail curah yang sudah ada).

## 7. Keputusan terbuka

1. Nama jenis usaha: "Ikan / Ayam / Daging Segar" (luas) atau "Ikan & Seafood" (khusus).
2. Sheet timbang menggantikan langsung-masuk-keranjang untuk **semua** produk desimal,
   atau hanya bila saklar `weigh_sheet_enabled` aktif (rencana ini: saklar, default on hanya untuk `fresh` & retail).
3. Tawar: siapa yang boleh — semua kasir dalam batas diskon (rencana ini), atau hanya pemilik.
4. Paket: fitur timbang masuk paket gratis atau GrowUp? (cek `PlanModules`).

---

## 8. Status Fase 1 (11 Des 2026) — selesai, belum di-commit

Atas permintaan pemilik, Fase 1 **tidak** dibuat umum: kasir toko lain tidak berubah sama sekali.
Semua hanya aktif untuk jenis usaha baru `fish` ("Penjual Ikan / Seafood").

Yang berbeda dari rencana di atas:

- Gerbang fitur: `App\Support\FishFeatures::enabled()` (business_type = `fish`), bukan saklar `weigh_sheet_enabled`.
  Kunci jenis usaha `fish`, bukan `fresh`.
- Tawar: harga tawar dipakai sebagai **harga dasar baris** (`negotiated_unit_price`), bukan diubah jadi `line_discount`,
  supaya struk langsung menulis "1,2 kg x 80.000". Batas diskon kasir + PIN tetap berlaku (persen turun dari harga toko).
  Open bill menolak tawar di atas batas kasir (tidak ada langkah PIN di sana).
- Senilai rupiah: berat dihitung di kasir, server memeriksa berat × harga cocok dengan `target_amount`
  (toleransi pembulatan) lalu menggenapkan total baris ke nominal.
- Struk: `TransactionItem::qty_label` ("0,741 kg") hanya terisi untuk toko ikan.

Berkas: `app/Support/FishFeatures.php`, `resources/js/components/pos/WeighSheet.vue`, `POSController`,
`POS/Index.vue`, migrasi `2026_12_11_100000_add_weigh_columns_to_transaction_items`,
tes `tests/Feature/FishPosWeighTest.php`, toko demo `DemoTokoIkanSeeder` (demo.ikan@kasirumkm.test).

Belum: ubah baris keranjang lewat layar timbang (sekarang hapus lalu timbang ulang), tawar/nominal pada pre-order,
preset Jasa olah otomatis saat toko memilih jenis usaha ikan (Fase 2/4).

## 9. Status Fase 2 (11 Des 2026) — selesai, belum di-commit

- Grup pilihan **Jasa olah** (Tanpa olah / Bersihkan 2.000 / Potong 1.000 / Fillet 8.000, pilih satu, wajib) dibuat otomatis
  untuk toko `fish`: saat toko dibuat, saat jenis usaha diganti ke ikan, dan saat form produk baru dibuka
  (`FishFeatures::ensureDefaults`). Dibuat sekali; perubahan pemilik tidak ditimpa.
- Form produk baru: produk timbangan (`allows_decimal`) otomatis mencentang grup Jasa olah; bisa dilepas manual.
- Laporan Penjualan: kartu **Pendapatan Jasa Olah** per jenis (dipakai berapa kali, berat diolah, pendapatan),
  hanya tampil di toko ikan (`FishFeatures::processingRevenue`).

Belum: kartu ini belum ikut di ekspor laporan (PDF/Excel); impor produk massal tidak menempelkan grup otomatis.

## 10. Status Fase 3 (11 Des 2026) — selesai, belum di-commit

- Kolom `products.fresh_days` ("Layak jual (hari)") di form produk, hanya tampil di toko ikan.
- `FishFeatures::freshness()`: umur dihitung dari stok masuk terakhir (pembelian, transfer masuk, hasil produksi,
  penyesuaian/opname/pecah kemasan yang menambah stok); retur & pembalik tidak dihitung. Dengan umur jual N hari:
  hari masuk = hari ke-1, hari ke-N "Jual hari ini", sesudahnya "Lewat". Bukan per batch (keterbatasan v1).
- Lencana di kartu produk kasir (daftar HP & grid desktop), kartu "Kesegaran Stok" di Dashboard dan Dashboard Owner.
- Alasan penyesuaian stok baru `spoilage` ("Susut atau busuk"), hanya ditawarkan di toko ikan.
- Toko demo: kembung & cumi "Jual hari ini", cakalang "Lewat".

## 11. Status Fase 4 (11 Des 2026) — selesai, belum di-commit

- Jenis usaha `fish` muncul otomatis di pendaftaran, onboarding (ikon ikan), buat toko, dan Pengaturan Toko
  (semuanya membaca `BusinessTypePresets::TYPES`); ganti jenis usaha lewat jalur mana pun membuat grup Jasa olah.
- Form produk: toko ikan bisa menandai produk "Dijual per timbangan" di **semua paket** (sebelumnya pilihan desimal
  hanya tampil di paket dengan fitur retail lanjutan). Ini keputusan sementara, lihat keputusan terbuka no. 4.
- Tombol **Tambah Ikan Contoh** di halaman Produk (8 produk, stok 0, sudah timbangan + umur jual + Jasa olah).
- Bot WA: halaman `aplikasi-kasir-penjual-ikan` di `JenisUsaha` (sumber pengetahuan bot) + kata kunci di `BusinessKnowledge`.
  Halaman ini juga otomatis menjadi halaman SEO publik dan masuk sitemap saat di-deploy (bagian dari Fase 5).
- Iklan & prospek: pilihan "Penjual ikan / seafood" di form lead, judul landing iklan `?usaha=fish`,
  kategori prospek OSM `ikan` (shop=seafood/fishmonger).

Belum (Fase 5): halaman kota (`KotaLayanan`), kartu jenis usaha di landing utama (`LandingUseCase.vue` + prerender),
akun demo etalase untuk screenshot, video.
