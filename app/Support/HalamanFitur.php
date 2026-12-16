<?php

namespace App\Support;

/**
 * Konten halaman SEO per kebutuhan/fitur, mis. "Aplikasi Stok Barang".
 *
 * Bentuk datanya sama dengan App\Support\JenisUsaha sehingga memakai view yang
 * sama (resources/views/jenis-usaha/show.blade.php), tetapi sengaja dipisah:
 * JenisUsaha juga dipakai bot sales, tautan afiliasi, dan halaman kota sebagai
 * "daftar jenis usaha", jadi halaman fitur tidak boleh ikut masuk ke sana.
 *
 * Kunci tambahan yang hanya ada di sini (menggantikan teks "aplikasi kasir
 * [jenis usaha]" di view): crumb, brand_tag, features_title, pricing_title, faq_title,
 * dan cta (opsional: tombol kedua di hero, mis. tautan Google Play).
 *
 * ATURAN (sama dengan JenisUsaha): setiap klaim fitur harus benar-benar ada di
 * aplikasi. Fitur yang dijaga gerbang paket berbayar (middleware plan.advanced /
 * StorePlanLimits::allowsAdvancedRetailFeatures) diberi 'paid' => true.
 *
 * Halaman ditampilkan oleh JenisUsahaController, didaftarkan di routes/web.php
 * dan sitemap.xml lewat slugs().
 */
final class HalamanFitur
{
    /** Aplikasi Android yang terbit di Google Play (folder android-app, applicationId com.kasirumkm.idea). */
    public const PLAY_STORE_URL = 'https://play.google.com/store/apps/details?id=com.kasirumkm.idea';

    /** @return list<string> */
    public static function slugs(): array
    {
        return array_keys(self::pages());
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return array_values(self::pages());
    }

    /** @return array<string, mixed>|null */
    public static function find(string $slug): ?array
    {
        return self::pages()[$slug] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    private static function pages(): array
    {
        $pages = [
            'aplikasi-stok-barang' => [
                'name' => 'Stok Barang',
                'crumb' => 'Aplikasi Stok Barang',
                'brand_tag' => 'Fitur',
                'eyebrow' => 'Stok & persediaan barang',
                'title' => 'Aplikasi Stok Barang Gratis untuk Toko & Gudang | Kasir UMKM',
                'description' => 'Aplikasi stok barang untuk toko: stok berkurang otomatis saat terjual, peringatan stok menipis, stok opname, kartu stok, dan pembelian supplier. Mulai gratis.',
                'h1' => 'Aplikasi Stok Barang untuk Toko & UMKM',
                'lead' => 'Catat persediaan barang tanpa buku dan tanpa rumus Excel. Stok berkurang sendiri setiap ada penjualan di kasir, barang yang menipis langsung terlihat, dan setiap barang masuk atau keluar punya riwayatnya.',
                'audience' => 'pemilik toko',
                'cocok' => [
                    'Toko yang ingin stok dan penjualan tercatat di satu aplikasi',
                    'Warung dan toko kelontong yang masih mencatat stok di buku',
                    'Toko yang stoknya dicatat di Excel dan sering tidak cocok',
                    'Usaha dengan beberapa outlet yang saling kirim barang',
                ],
                'problems_title' => 'Masalah yang sering terjadi saat mencatat stok barang',
                'problems_sub' => 'Catatan stok yang terpisah dari kasir hampir selalu tertinggal dari kondisi di rak.',
                'problems' => [
                    [
                        'problem' => 'Stok di catatan beda dengan di rak',
                        'detail' => 'Penjualan dicatat di satu tempat dan stok di tempat lain, sehingga angka stok baru diperbarui kalau sempat.',
                        'solution' => 'stok berkurang otomatis setiap transaksi di kasir, dan riwayat stok menunjukkan kapan serta kenapa angkanya berubah.',
                    ],
                    [
                        'problem' => 'Barang habis baru ketahuan saat dicari',
                        'detail' => 'Tidak ada yang mengecek rak setiap hari, jadi barang laris kosong justru ketika pembeli datang.',
                        'solution' => 'atur stok minimum per barang. Barang yang sudah menyentuh batas itu tampil di dashboard.',
                    ],
                    [
                        'problem' => 'Selisih stok tidak jelas asalnya',
                        'detail' => 'Barang rusak, hilang, atau salah hitung membuat stok selisih, tetapi tidak ada catatan siapa yang mengubah dan kapan.',
                        'solution' => 'stok opname membandingkan hitungan fisik dengan catatan, dan setiap koreksi tersimpan sebagai dokumen penyesuaian.',
                    ],
                ],
                'features_title' => 'Fitur stok barang di Kasir UMKM',
                'features_sub' => 'Semua fitur berjalan di browser HP, tablet, atau laptop, juga lewat aplikasi Android.',
                'features' => [
                    ['title' => 'Stok terpotong otomatis', 'desc' => 'Setiap penjualan di kasir langsung mengurangi stok barangnya, jadi stok dan penjualan tidak perlu dicatat dua kali.'],
                    ['title' => 'Peringatan stok menipis', 'desc' => 'Tetapkan stok minimum per barang. Barang yang stoknya sudah di batas minimum tampil di dashboard.'],
                    ['title' => 'Riwayat stok', 'desc' => 'Lihat setiap pergerakan stok: terjual, masuk dari pembelian, dikoreksi, atau dipindahkan, lengkap dengan waktunya.'],
                    ['title' => 'Scan barcode', 'desc' => 'Cari dan masukkan barang dengan kamera HP atau scanner USB, tanpa mengetik nama barang satu per satu.'],
                    ['title' => 'Impor barang dari Excel', 'desc' => 'Unduh templat Excel, isi daftar barang beserta stoknya, lalu unggah. Barang baru ditambahkan dan barang lama diperbarui.'],
                    ['title' => 'Multi satuan', 'desc' => 'Satu barang bisa punya satuan pcs, pak, dan dus dengan faktor konversi, misalnya 1 dus = 40 bungkus.'],
                    ['title' => 'Pembelian & supplier', 'desc' => 'Catat barang masuk dari supplier. Stok bertambah dan harga modal rata-rata ikut diperbarui, termasuk retur ke supplier.', 'paid' => true],
                    ['title' => 'Stok opname', 'desc' => 'Hitung stok fisik di aplikasi atau impor hasil hitungan dari Excel, lalu periksa selisihnya sebelum disimpan.', 'paid' => true],
                    ['title' => 'Penyesuaian stok', 'desc' => 'Koreksi stok lewat dokumen penyesuaian. Persetujuan atasan bisa diwajibkan sebelum stok benar-benar berubah.', 'paid' => true],
                    ['title' => 'Kartu stok & laporan selisih', 'desc' => 'Kartu stok per barang dan laporan selisih stok, bisa diekspor ke Excel atau PDF.', 'paid' => true],
                    ['title' => 'Daftar belanja', 'desc' => 'Barang di bawah stok minimum dikumpulkan menjadi daftar belanja lengkap dengan saran jumlah yang perlu dibeli.', 'paid' => true],
                    ['title' => 'Transfer antar outlet', 'desc' => 'Kirim stok dari satu outlet ke outlet lain. Penerima mencocokkan jumlah yang datang, dan surat jalan bisa dicetak.', 'paid' => true],
                ],
                'flow_title' => 'Alur stok barang dari masuk sampai dihitung ulang',
                'flow_sub' => 'Contoh satu barang di toko sembako: minyak goreng 1 liter.',
                'flow' => [
                    ['title' => 'Barang masuk', 'desc' => 'Catat pembelian 5 dus minyak goreng dari supplier. Stok bertambah 60 botol dan harga modalnya tercatat.'],
                    ['title' => 'Terjual di kasir', 'desc' => 'Setiap botol yang terjual mengurangi stok saat itu juga, tanpa perlu membuka catatan stok.'],
                    ['title' => 'Stok menipis', 'desc' => 'Stok tinggal 8 botol, di bawah batas minimum 10. Minyak goreng muncul di dashboard dan daftar belanja.'],
                    ['title' => 'Stok opname', 'desc' => 'Akhir bulan dihitung fisik: 7 botol, catatan 8. Selisih 1 botol tercatat dan stok disesuaikan.'],
                ],
                'pricing_title' => 'Harga aplikasi stok barang',
                'pricing_note' => 'Stok otomatis, stok minimum, riwayat stok, dan impor Excel bisa dipakai di paket gratis. Pembelian supplier, stok opname, penyesuaian stok, kartu stok, daftar belanja, dan transfer antar outlet ada di paket berbayar.',
                'faq_title' => 'Pertanyaan seputar aplikasi stok barang',
                'faq' => [
                    ['q' => 'Apakah aplikasi stok barang ini gratis?', 'a' => 'Ya. Paket Starter gratis selamanya dan sudah memuat stok yang berkurang otomatis saat terjual, stok minimum, dan riwayat stok, dengan batas jumlah produk. Stok opname, pembelian supplier, dan kartu stok ada di paket GrowUp, yang juga tidak membatasi jumlah produk.'],
                    ['q' => 'Apakah stok berkurang otomatis saat barang terjual?', 'a' => 'Ya. Stok dan kasir berada di satu aplikasi, jadi setiap penjualan langsung mengurangi stok barang yang dijual.'],
                    ['q' => 'Bisakah dipakai di HP Android?', 'a' => 'Bisa. Kasir UMKM berjalan di browser HP, tablet, dan laptop, dan tersedia juga sebagai aplikasi Android. Datanya sama di semua perangkat.'],
                    ['q' => 'Bisakah memindahkan data stok dari Excel?', 'a' => 'Bisa. Unduh templat Excel dari halaman produk, isi daftar barang dan stoknya, lalu unggah kembali. Hasil stok opname juga bisa diimpor dari Excel di paket GrowUp.'],
                    ['q' => 'Apakah bisa untuk gudang yang tidak berjualan langsung?', 'a' => 'Aplikasi ini dirancang untuk usaha yang juga berjualan, sehingga stok keluar terutama lewat penjualan di kasir. Barang masuk bisa dicatat lewat pembelian dan barang keluar lewat transfer antar outlet. Pengaturan lokasi rak di dalam gudang tidak tersedia.'],
                    ['q' => 'Bagaimana cara melakukan stok opname?', 'a' => 'Buat dokumen stok opname, isi jumlah hasil hitungan fisik tiap barang, lalu aplikasi menampilkan selisihnya dengan catatan. Setelah disimpan, stok disesuaikan dan selisihnya masuk ke laporan. Fitur ini tersedia di paket GrowUp.'],
                ],
                'article_keywords' => ['stok', 'opname', 'persediaan'],
            ],

            'aplikasi-kasir-android' => [
                'name' => 'Android',
                'crumb' => 'Aplikasi Kasir Android',
                'brand_tag' => 'Fitur',
                'eyebrow' => 'HP & tablet Android',
                'title' => 'Aplikasi Kasir Android Gratis untuk HP & Tablet | Kasir UMKM',
                'description' => 'Aplikasi kasir Android gratis: jualan dari HP, cetak struk ke printer Bluetooth, scan barcode pakai kamera, dan tetap jalan saat offline. Unduh di Google Play.',
                'h1' => 'Aplikasi Kasir Android untuk HP & Tablet',
                'lead' => 'Jadikan HP atau tablet Android yang sudah Anda punya sebagai mesin kasir. Catat penjualan, cetak struk ke printer Bluetooth, dan lihat laporan hari ini tanpa membeli perangkat kasir khusus.',
                'audience' => 'pengguna Android',
                // Tombol kedua di hero (menggantikan "Lihat panduan").
                'cta' => ['label' => 'Unduh di Google Play', 'url' => self::PLAY_STORE_URL],
                'cocok' => [
                    'Usaha yang ingin mulai memakai kasir cukup dari HP',
                    'Warung, kedai, dan booth yang tempat kasirnya sempit',
                    'Toko yang memakai tablet Android sebagai layar kasir',
                    'Pemilik yang ingin memantau penjualan dari HP sendiri',
                ],
                'problems_title' => 'Masalah yang sering terjadi saat mencari kasir untuk Android',
                'problems_sub' => 'Kebanyakan usaha kecil sudah punya HP Android. Yang belum ada adalah cara memakainya sebagai kasir yang rapi.',
                'problems' => [
                    [
                        'problem' => 'Mesin kasir terasa mahal',
                        'detail' => 'Mesin kasir khusus dan komputer kasir butuh modal besar, padahal usahanya baru mulai jalan.',
                        'solution' => 'pasang aplikasi di HP atau tablet Android yang sudah ada. Perangkat tambahan cukup printer struk Bluetooth, dan itu pun tidak wajib.',
                    ],
                    [
                        'problem' => 'Sinyal putus, kasir ikut berhenti',
                        'detail' => 'Di pasar, ruko, atau acara bazar, internet sering hilang justru saat pembeli sedang ramai.',
                        'solution' => 'penjualan tetap bisa dicatat saat offline dan tersinkron otomatis begitu internet tersambung lagi.',
                    ],
                    [
                        'problem' => 'Struk masih ditulis tangan',
                        'detail' => 'Nota tulis tangan lama dibuat, sulit dibaca, dan tidak pernah masuk ke catatan penjualan.',
                        'solution' => 'aplikasi Android terhubung ke printer thermal Bluetooth, dan struk bisa tercetak otomatis setiap transaksi selesai.',
                    ],
                ],
                'features_title' => 'Fitur aplikasi kasir Android Kasir UMKM',
                'features_sub' => 'Aplikasi Android memuat kasir yang sama dengan versi browser, ditambah sambungan langsung ke printer Bluetooth.',
                'features' => [
                    ['title' => 'Kasir di HP & tablet', 'desc' => 'Tampilan kasir menyesuaikan layar HP maupun tablet. Pilih barang, atur jumlah, lalu terima pembayaran.'],
                    ['title' => 'Struk ke printer Bluetooth', 'desc' => 'Sambungkan printer thermal Bluetooth (ESC/POS) dari aplikasi. Struk bisa tercetak otomatis setelah transaksi.'],
                    ['title' => 'Scan barcode pakai kamera', 'desc' => 'Arahkan kamera HP ke barcode dan barang langsung masuk ke keranjang, tanpa alat scanner tambahan.'],
                    ['title' => 'Jalan saat sinyal putus', 'desc' => 'Penjualan tetap tercatat saat offline dan tersinkron otomatis ketika internet kembali.'],
                    ['title' => 'Bayar tunai, QRIS, transfer', 'desc' => 'Catat pembayaran tunai, QRIS (gambar QRIS toko Anda), e-wallet, atau transfer, termasuk kombinasi beberapa metode.'],
                    ['title' => 'Stok ikut terpotong', 'desc' => 'Setiap penjualan langsung mengurangi stok barang, dan barang yang menipis tampil di dashboard.'],
                    ['title' => 'Data sama di semua perangkat', 'desc' => 'Akun yang sama bisa dibuka dari browser di laptop atau HP lain. Penjualan dari aplikasi Android langsung terlihat di sana.'],
                    ['title' => 'Banyak kasir & PIN', 'desc' => 'Beri akun sendiri untuk tiap karyawan dengan hak akses sesuai perannya. Kasir bisa masuk dengan PIN.'],
                    ['title' => 'Laporan penjualan', 'desc' => 'Lihat omzet harian dan barang terlaris langsung dari HP, lalu ekspor ke Excel atau PDF bila perlu.'],
                ],
                'flow_title' => 'Dari unduh sampai transaksi pertama',
                'flow_sub' => 'Langkah memulai kasir di HP Android.',
                'flow' => [
                    ['title' => 'Unduh dari Google Play', 'desc' => 'Cari "Kasir UMKM" di Google Play lalu pasang di HP atau tablet dengan Android 6.0 ke atas.'],
                    ['title' => 'Daftar dan buat toko', 'desc' => 'Buat akun gratis dan isi nama toko. Tidak perlu kartu kredit.'],
                    ['title' => 'Masukkan barang', 'desc' => 'Tambahkan barang satu per satu, atau unggah daftar barang dari Excel lewat browser di laptop.'],
                    ['title' => 'Sambungkan printer', 'desc' => 'Pasangkan printer thermal Bluetooth di pengaturan HP, lalu pilih printernya dari aplikasi. Langkah ini boleh dilewati.'],
                    ['title' => 'Transaksi pertama', 'desc' => 'Pilih barang, terima pembayaran, dan struk tercetak. Penjualan langsung masuk ke laporan.'],
                ],
                'pricing_title' => 'Harga aplikasi kasir Android',
                'pricing_note' => 'Aplikasi Android gratis diunduh dan bisa dipakai dengan paket gratis: kasir, cetak struk, scan barcode, stok dasar, dan laporan penjualan. Fitur lanjutan seperti pembelian supplier, stok opname, dan shift kasir ada di paket berbayar.',
                'faq_title' => 'Pertanyaan seputar aplikasi kasir Android',
                'faq' => [
                    ['q' => 'Apakah aplikasi kasir Android ini gratis selamanya?', 'a' => 'Ya. Aplikasinya gratis diunduh, dan paket Starter gratis selamanya dengan transaksi tanpa batas untuk 1 outlet, dengan batas jumlah produk dan pelanggan. Paket GrowUp membuka fitur lanjutan dan tidak membatasi jumlah produk.'],
                    ['q' => 'Di mana mengunduh aplikasinya? Apakah ada file APK?', 'a' => 'Unduh "Kasir UMKM" dari Google Play. Kami tidak membagikan file APK di luar Google Play, jadi hindari APK dari situs lain karena tidak bisa dijamin keasliannya.'],
                    ['q' => 'Minimal Android versi berapa?', 'a' => 'Android 6.0 ke atas. Aplikasi bisa dipasang di HP maupun tablet.'],
                    ['q' => 'Bisakah dipakai tanpa internet?', 'a' => 'Penjualan di kasir tetap bisa dicatat saat offline dan tersinkron otomatis begitu internet tersambung lagi. Internet tetap diperlukan untuk mendaftar, masuk pertama kali, dan menyinkronkan data.'],
                    ['q' => 'Printer apa yang bisa dipakai?', 'a' => 'Printer thermal Bluetooth dengan perintah ESC/POS, jenis yang umum dijual sebagai printer kasir portabel. Pasangkan dulu di pengaturan Bluetooth HP, lalu pilih dari aplikasi.'],
                    ['q' => 'Apakah perlu membeli mesin kasir Android?', 'a' => 'Tidak. HP atau tablet Android biasa sudah cukup. Mesin kasir Android pada dasarnya tablet dengan printer bawaan. Aplikasi ini bisa dipasang di sana selama memakai Android 6.0 ke atas dan punya Google Play, tetapi yang didukung adalah printer Bluetooth, jadi printer bawaan mesinnya belum tentu bisa dipakai.'],
                    ['q' => 'Bisakah dipakai di iPhone atau laptop?', 'a' => 'Bisa lewat browser. Aplikasi yang diinstal saat ini tersedia untuk Android, sedangkan di iPhone, laptop, dan PC Kasir UMKM dibuka dari browser dengan akun yang sama.'],
                ],
                'article_keywords' => ['aplikasi kasir', 'kasir manual', 'struk'],
            ],

            // Pencari "aplikasi kasir pc" sering mengharapkan program yang diinstal. Halaman ini
            // harus terus terang bahwa Kasir UMKM dibuka dari browser (lihat FAQ kedua).
            'aplikasi-kasir-pc' => [
                'name' => 'PC',
                'crumb' => 'Aplikasi Kasir PC',
                'brand_tag' => 'Fitur',
                'eyebrow' => 'PC, laptop & berbasis web',
                'title' => 'Aplikasi Kasir PC & Laptop Gratis, Tanpa Instal | Kasir UMKM',
                'description' => 'Aplikasi kasir PC dan laptop berbasis web: buka dari browser tanpa instal, pakai scanner barcode USB, cetak struk, dan layar pelanggan di monitor kedua.',
                'h1' => 'Aplikasi Kasir PC & Laptop Berbasis Web',
                'lead' => 'Pakai komputer atau laptop yang sudah ada sebagai kasir toko. Tidak ada program yang perlu diinstal: buka browser, masuk ke akun, lalu mulai jualan dengan scanner barcode dan keyboard.',
                'audience' => 'pengguna PC',
                'cocok' => [
                    'Toko yang kasirnya memakai komputer atau laptop',
                    'Minimarket dan toko grosir dengan scanner barcode USB',
                    'Usaha yang ingin kasir di PC dan laporan di HP pemilik',
                    'Toko yang ingin pindah dari program kasir lama atau Excel',
                ],
                'problems_title' => 'Masalah yang sering terjadi dengan program kasir di PC',
                'problems_sub' => 'Program kasir yang diinstal menyimpan semuanya di satu komputer. Praktis di awal, merepotkan saat komputer itu bermasalah.',
                'problems' => [
                    [
                        'problem' => 'Data hilang saat komputer rusak',
                        'detail' => 'Harddisk rusak, kena virus, atau Windows diinstal ulang, dan catatan penjualan bertahun-tahun ikut hilang.',
                        'solution' => 'data tersimpan di server, bukan di harddisk komputer kasir. Ganti komputer cukup dengan masuk lagi ke akun yang sama.',
                    ],
                    [
                        'problem' => 'Program terikat di satu komputer',
                        'detail' => 'Menambah kasir kedua berarti instal ulang, atur jaringan, dan kadang membeli lisensi lagi.',
                        'solution' => 'kasir dibuka dari browser. Komputer, laptop, atau tablet lain bisa langsung dipakai dengan akun masing-masing karyawan.',
                    ],
                    [
                        'problem' => 'Pemilik harus ke toko untuk melihat laporan',
                        'detail' => 'Laporan hanya bisa dibuka di komputer kasir, jadi omzet baru diketahui setelah toko tutup.',
                        'solution' => 'penjualan dari komputer kasir langsung terlihat di HP pemilik, lewat browser atau aplikasi Android.',
                    ],
                ],
                'features_title' => 'Fitur aplikasi kasir PC Kasir UMKM',
                'features_sub' => 'Fitur yang paling terasa saat kasir dipakai di komputer dengan keyboard, scanner, dan monitor.',
                'features' => [
                    ['title' => 'Tanpa instal', 'desc' => 'Buka dari browser seperti Chrome atau Edge di komputer maupun laptop. Tidak ada file program yang perlu diunduh atau diperbarui.'],
                    ['title' => 'Scanner barcode USB', 'desc' => 'Colok scanner USB, arahkan ke barcode, dan barang langsung masuk ke keranjang.'],
                    ['title' => 'Pintasan keyboard', 'desc' => 'F2 untuk mencari barang, F4 untuk bayar, tombol + dan − untuk jumlah, dan Delete untuk menghapus barang terakhir.'],
                    ['title' => 'Cetak struk', 'desc' => 'Cetak ke printer thermal Bluetooth dari browser yang mendukungnya, atau lewat dialog cetak browser ke printer yang terpasang di komputer.'],
                    ['title' => 'Layar pelanggan', 'desc' => 'Pasang monitor kedua yang menghadap pembeli untuk menampilkan belanjaan, total, dan kembalian selama transaksi.'],
                    ['title' => 'Banyak kasir & PIN', 'desc' => 'Peran pemilik, admin, manajer, kasir, dan gudang dengan hak akses berbeda. Kasir bisa masuk dengan PIN.'],
                    ['title' => 'Jalan saat internet putus', 'desc' => 'Penjualan tetap tercatat saat offline dan tersinkron otomatis ketika internet kembali.'],
                    ['title' => 'Laporan & ekspor', 'desc' => 'Laporan penjualan dan persediaan nyaman dibaca di layar lebar, dan bisa diekspor ke Excel atau PDF.'],
                    ['title' => 'Shift kasir & setoran', 'desc' => 'Setiap kasir membuka dan menutup shift sehingga uang di laci bisa dicocokkan dengan penjualan.', 'paid' => true],
                ],
                'flow_title' => 'Memulai kasir di komputer toko',
                'flow_sub' => 'Dari komputer kosong sampai transaksi pertama, tanpa teknisi.',
                'flow' => [
                    ['title' => 'Buka di browser', 'desc' => 'Buka Kasir UMKM dari browser di komputer toko, lalu buat akun gratis dan isi nama toko.'],
                    ['title' => 'Masukkan barang', 'desc' => 'Unduh templat Excel, isi daftar barang beserta harga dan stoknya, lalu unggah sekaligus.'],
                    ['title' => 'Siapkan perangkat', 'desc' => 'Colok scanner barcode USB dan siapkan printer struk. Keduanya boleh menyusul.'],
                    ['title' => 'Layani pembeli', 'desc' => 'Scan barang, tekan F4 untuk membuka pembayaran, lalu terima uangnya. Struk tercetak dan stok berkurang.'],
                    ['title' => 'Pantau dari HP', 'desc' => 'Pemilik membuka akun yang sama di HP untuk melihat penjualan hari itu.'],
                ],
                'pricing_title' => 'Harga aplikasi kasir PC',
                'pricing_note' => 'Kasir di browser, scan barcode, cetak struk, layar pelanggan, dan laporan penjualan bisa dipakai di paket gratis. Shift kasir, pembelian supplier, dan stok opname ada di paket berbayar. Tidak ada biaya per komputer.',
                'faq_title' => 'Pertanyaan seputar aplikasi kasir PC',
                'faq' => [
                    ['q' => 'Apakah aplikasi kasir PC ini gratis?', 'a' => 'Ya. Paket Starter gratis selamanya dengan transaksi tanpa batas untuk 1 outlet, dengan batas jumlah produk dan pelanggan. Paket GrowUp membuka fitur lanjutan dan tidak membatasi jumlah produk.'],
                    ['q' => 'Apakah ada versi yang diinstal dan berjalan offline sepenuhnya?', 'a' => 'Tidak ada. Kasir UMKM dibuka dari browser, bukan program yang diinstal di komputer. Penjualan tetap bisa dicatat saat internet putus dan tersinkron ketika tersambung lagi, tetapi internet diperlukan untuk masuk ke akun dan menyimpan data ke server. Bila Anda membutuhkan program yang tidak pernah terhubung ke internet, Kasir UMKM bukan pilihan yang tepat.'],
                    ['q' => 'Apa spesifikasi komputer yang dibutuhkan?', 'a' => 'Tidak ada spesifikasi khusus. Komputer atau laptop yang lancar menjalankan browser versi terbaru seperti Chrome atau Edge sudah cukup, baik Windows maupun sistem operasi lain.'],
                    ['q' => 'Printer struk apa yang bisa dipakai di PC?', 'a' => 'Printer thermal Bluetooth (ESC/POS) bisa dipakai langsung dari browser yang mendukung Web Bluetooth, seperti Chrome dan Edge. Printer lain yang sudah terpasang di komputer bisa dipakai lewat dialog cetak browser.'],
                    ['q' => 'Di mana data toko disimpan?', 'a' => 'Di server Kasir UMKM, bukan di komputer kasir. Karena itu data tidak ikut hilang saat komputer rusak, dan akun yang sama bisa dibuka dari komputer, tablet, atau HP lain.'],
                    ['q' => 'Bisakah dipakai di beberapa komputer sekaligus?', 'a' => 'Bisa. Beberapa pengguna bisa masuk bersamaan di perangkat berbeda dengan hak akses sesuai perannya, tanpa biaya tambahan per komputer.'],
                ],
                'article_keywords' => ['aplikasi kasir', 'kasir manual', 'laporan'],
            ],

            // "Aplikasi pencatat keuangan" juga dicari untuk keuangan pribadi. Halaman ini
            // khusus pembukuan usaha yang berjualan (lihat FAQ terakhir).
            'aplikasi-pembukuan-toko' => [
                'name' => 'Pembukuan Toko',
                'crumb' => 'Aplikasi Pembukuan Toko',
                'brand_tag' => 'Fitur',
                'eyebrow' => 'Pembukuan & keuangan toko',
                'title' => 'Aplikasi Pembukuan Toko & Pencatat Keuangan UMKM | Kasir UMKM',
                'description' => 'Aplikasi pembukuan toko dan warung: penjualan tercatat otomatis dari kasir, catat pengeluaran, lihat laba kotor, sampai laporan laba rugi. Mulai gratis.',
                'h1' => 'Aplikasi Pembukuan Toko & Warung',
                'lead' => 'Berhenti menyalin nota ke buku setiap malam. Setiap penjualan di kasir langsung menjadi catatan keuangan, pengeluaran dicatat saat itu juga, dan laporannya siap dibuka kapan saja.',
                'audience' => 'pemilik usaha',
                'cocok' => [
                    'Toko dan warung yang pembukuannya masih di buku tulis',
                    'Usaha yang ingin tahu untung sebenarnya, bukan hanya omzet',
                    'Pemilik yang uang usaha dan uang pribadinya sering tercampur',
                    'Usaha yang perlu laporan keuangan rapi untuk bank atau mitra',
                ],
                'problems_title' => 'Masalah yang sering terjadi saat mencatat keuangan toko',
                'problems_sub' => 'Pembukuan manual jarang gagal karena sulit. Biasanya gagal karena harus dikerjakan dua kali setelah seharian berjualan.',
                'problems' => [
                    [
                        'problem' => 'Omzet besar, tetapi untungnya tidak jelas',
                        'detail' => 'Yang dihitung hanya uang masuk. Harga modal barang dan biaya harian tidak pernah dikurangkan.',
                        'solution' => 'isi harga modal tiap barang, dan laporan penjualan langsung menampilkan laba kotor beserta marginnya.',
                    ],
                    [
                        'problem' => 'Pengeluaran kecil tidak tercatat',
                        'detail' => 'Bayar listrik, parkir, dan plastik diambil dari laci tanpa catatan, lalu selisih kas tidak bisa dijelaskan.',
                        'solution' => 'catat pengeluaran per kategori saat uangnya keluar, dan totalnya terlihat per periode.',
                    ],
                    [
                        'problem' => 'Pembukuan menumpuk di akhir bulan',
                        'detail' => 'Nota dikumpulkan dulu dan baru disalin saat sempat, sehingga banyak yang hilang atau terlupa.',
                        'solution' => 'penjualan tercatat otomatis saat transaksi di kasir, jadi tidak ada nota yang perlu disalin ulang.',
                    ],
                ],
                'features_title' => 'Fitur pembukuan toko di Kasir UMKM',
                'features_sub' => 'Catatan keuangan terisi dari kegiatan jualan sehari-hari, bukan dari input ulang.',
                'features' => [
                    ['title' => 'Penjualan tercatat otomatis', 'desc' => 'Setiap transaksi di kasir langsung masuk laporan, lengkap dengan cara bayarnya: tunai, QRIS, atau transfer.'],
                    ['title' => 'Laba kotor & margin', 'desc' => 'Laporan penjualan menghitung laba kotor dari harga jual dan harga modal tiap barang yang terjual.'],
                    ['title' => 'Catat pengeluaran', 'desc' => 'Catat biaya operasional per kategori seperti sewa tempat, gaji karyawan, listrik, air, internet, dan transport.'],
                    ['title' => 'Ekspor Excel & PDF', 'desc' => 'Unduh laporan ke Excel atau PDF untuk diarsipkan, dicetak, atau diserahkan ke pihak lain.'],
                    ['title' => 'Shift kasir & setoran', 'desc' => 'Kasir membuka dan menutup shift, sehingga uang di laci bisa dicocokkan dengan penjualan tunai hari itu.', 'paid' => true],
                    ['title' => 'Kas masuk & keluar', 'desc' => 'Catat uang di luar penjualan, misalnya tambah modal kembalian atau setoran ke pemilik, agar saldo laci selalu jelas.', 'paid' => true],
                    ['title' => 'Piutang pelanggan', 'desc' => 'Catat penjualan bayar belakangan per pelanggan, lengkap dengan cicilan dan tanggal jatuh temponya.', 'paid' => true],
                    ['title' => 'Utang ke supplier', 'desc' => 'Pembelian yang belum lunas tercatat per supplier, dan laporan umur utang menunjukkan mana yang harus dibayar dulu.', 'paid' => true],
                    ['title' => 'Laporan keuangan lengkap', 'desc' => 'Modul Akuntansi menjurnal penjualan, pembelian, dan pengeluaran secara otomatis, lalu menyusun laba rugi, neraca, dan arus kas.', 'paid' => true],
                ],
                'flow_title' => 'Pembukuan toko dalam satu bulan',
                'flow_sub' => 'Yang perlu Anda kerjakan sendiri hanya mencatat pengeluaran.',
                'flow' => [
                    ['title' => 'Setiap hari: jualan seperti biasa', 'desc' => 'Transaksi di kasir langsung tercatat sebagai penjualan, berikut laba kotor tiap barangnya.'],
                    ['title' => 'Saat uang keluar: catat pengeluaran', 'desc' => 'Bayar listrik Rp350.000, catat di kategori Listrik saat itu juga, selagi masih ingat.'],
                    ['title' => 'Tutup toko: cocokkan uang laci', 'desc' => 'Tutup shift dan hitung uang di laci. Selisih dengan catatan langsung terlihat.'],
                    ['title' => 'Akhir bulan: buka laporan', 'desc' => 'Lihat omzet, laba kotor, dan total pengeluaran bulan itu, lalu ekspor ke Excel bila perlu.'],
                ],
                'pricing_title' => 'Harga aplikasi pembukuan toko',
                'pricing_note' => 'Laporan penjualan, laba kotor, catatan pengeluaran, dan ekspor bisa dipakai di paket gratis. Shift kasir, kas masuk dan keluar, piutang pelanggan, utang supplier, dan modul Akuntansi ada di paket berbayar.',
                'faq_title' => 'Pertanyaan seputar aplikasi pembukuan toko',
                'faq' => [
                    ['q' => 'Apakah aplikasi pembukuan toko ini gratis?', 'a' => 'Ya. Paket Starter gratis selamanya dan sudah memuat laporan penjualan, laba kotor, serta pencatatan pengeluaran, dengan batas jumlah produk dan pelanggan. Piutang, utang supplier, shift kasir, dan laporan keuangan lengkap ada di paket GrowUp.'],
                    ['q' => 'Apakah saya harus paham akuntansi?', 'a' => 'Tidak. Anda cukup berjualan lewat kasir dan mencatat pengeluaran. Bila modul Akuntansi dinyalakan, jurnalnya dibuat otomatis oleh aplikasi.'],
                    ['q' => 'Bisakah melihat laba bersih usaha?', 'a' => 'Laporan penjualan menampilkan laba kotor, dan halaman pengeluaran menampilkan total biaya per periode. Laporan laba rugi yang menggabungkan keduanya tersedia di modul Akuntansi pada paket GrowUp.'],
                    ['q' => 'Apakah ada laporan neraca dan arus kas?', 'a' => 'Ada, di modul Akuntansi pada paket GrowUp: jurnal, neraca saldo, laba rugi, neraca, arus kas, dan perubahan ekuitas.'],
                    ['q' => 'Bisakah mencatat utang pelanggan dan utang ke supplier?', 'a' => 'Bisa, di paket GrowUp. Piutang pelanggan tercatat per pelanggan beserta cicilannya, dan utang ke supplier tercatat dari pembelian yang belum lunas.'],
                    ['q' => 'Apakah bisa dipakai untuk mencatat keuangan pribadi?', 'a' => 'Tidak dirancang untuk itu. Kasir UMKM mencatat keuangan usaha yang berjualan, dengan penjualan dari kasir sebagai sumber utamanya. Untuk keuangan rumah tangga, aplikasi pencatat keuangan pribadi lebih cocok.'],
                ],
                'article_keywords' => ['pembukuan', 'laporan keuangan', 'laba', 'utang'],
            ],

            // Mode offline = antrean transaksi di perangkat (resources/js/lib/offlineDb.ts +
            // useOfflineSync.ts), BUKAN aplikasi tanpa internet. Batasannya wajib disebut:
            // perlu internet untuk masuk & sinkron, penjualan kredit ditolak (ProcessPayment).
            'aplikasi-kasir-offline' => [
                'name' => 'Offline',
                'crumb' => 'Aplikasi Kasir Offline',
                'brand_tag' => 'Fitur',
                'eyebrow' => 'Mode offline',
                'title' => 'Aplikasi Kasir Offline Gratis, Jualan Tanpa Sinyal | Kasir UMKM',
                'description' => 'Aplikasi kasir yang tetap jalan saat offline: transaksi tersimpan di perangkat dan tersinkron otomatis saat internet kembali, tanpa data ganda. Mulai gratis.',
                'h1' => 'Aplikasi Kasir Offline: Tetap Jualan Saat Internet Putus',
                'lead' => 'Sinyal hilang tidak harus menghentikan antrean. Kasir tetap menerima transaksi saat offline, menyimpannya di perangkat, lalu mengirimnya sendiri ke server begitu internet tersambung lagi.',
                'audience' => 'usaha dengan internet tidak stabil',
                'cocok' => [
                    'Toko di pasar, ruko, atau daerah yang sinyalnya naik turun',
                    'Booth di bazar, pameran, dan acara luar ruangan',
                    'Usaha yang memakai paket data HP sebagai internet toko',
                    'Kasir yang tidak boleh berhenti saat Wi-Fi bermasalah',
                ],
                'problems_title' => 'Masalah yang terjadi saat internet toko putus',
                'problems_sub' => 'Internet jarang putus saat toko sepi. Biasanya putus ketika antrean sedang panjang.',
                'problems' => [
                    [
                        'problem' => 'Kasir berhenti di jam ramai',
                        'detail' => 'Aplikasi kasir yang sepenuhnya online tidak bisa menyimpan transaksi saat sinyal hilang, dan pembeli terpaksa menunggu.',
                        'solution' => 'kasir masuk ke mode offline. Barang tetap bisa dipilih dari daftar yang tersimpan di perangkat dan pembayaran tetap bisa diterima.',
                    ],
                    [
                        'problem' => 'Transaksi dicatat di kertas, lalu lupa diinput',
                        'detail' => 'Penjualan saat internet mati ditulis tangan untuk diketik ulang nanti. Sebagian terlewat, sebagian terketik dua kali.',
                        'solution' => 'transaksi offline terkirim otomatis saat internet kembali, dan setiap transaksi hanya bisa masuk satu kali.',
                    ],
                    [
                        'problem' => 'Program offline mengurung data di satu komputer',
                        'detail' => 'Program kasir yang sepenuhnya offline memang tidak butuh internet, tetapi datanya tidak bisa dilihat dari tempat lain.',
                        'solution' => 'Kasir UMKM menggabungkan keduanya: jualan tetap jalan saat offline, dan datanya tersimpan di server begitu tersambung.',
                    ],
                ],
                'features_title' => 'Cara kerja mode offline Kasir UMKM',
                'features_sub' => 'Mode offline berlaku untuk layar kasir, di browser maupun di aplikasi Android.',
                'features' => [
                    ['title' => 'Jualan saat offline', 'desc' => 'Daftar barang yang terakhir dimuat tersimpan di perangkat, jadi kasir tetap bisa memilih barang dan menerima pembayaran.'],
                    ['title' => 'Sinkron otomatis', 'desc' => 'Begitu internet tersambung lagi, transaksi yang menunggu langsung dikirim ke server tanpa perlu menekan apa pun.'],
                    ['title' => 'Tanpa transaksi ganda', 'desc' => 'Setiap transaksi offline punya kode unik, sehingga server menolak kiriman yang sama untuk kedua kalinya.'],
                    ['title' => 'Indikator koneksi', 'desc' => 'Kasir menampilkan tanda saat mode offline aktif dan berapa transaksi yang masih menunggu disinkronkan.'],
                    ['title' => 'Struk tetap keluar', 'desc' => 'Struk tampil dengan nomor sementara dan tetap bisa dicetak ke printer Bluetooth, karena printer tidak memerlukan internet.'],
                    ['title' => 'Stok & laporan menyusul', 'desc' => 'Setelah tersinkron, transaksi offline masuk ke laporan penjualan dan mengurangi stok seperti transaksi biasa.'],
                ],
                'flow_title' => 'Yang terjadi saat internet toko putus',
                'flow_sub' => 'Contoh: Wi-Fi toko mati selama satu jam di siang hari.',
                'flow' => [
                    ['title' => 'Internet putus', 'desc' => 'Layar kasir menampilkan tanda "Mode offline aktif". Kasir tidak perlu mengubah pengaturan apa pun.'],
                    ['title' => 'Tetap melayani', 'desc' => 'Selama satu jam ada 14 transaksi. Semuanya tersimpan di perangkat dan struknya memakai nomor sementara.'],
                    ['title' => 'Internet kembali', 'desc' => 'Kasir menampilkan "Menyinkronkan 14 transaksi offline" dan mengirimnya ke server satu per satu.'],
                    ['title' => 'Data lengkap', 'desc' => 'Keempat belas transaksi muncul di laporan penjualan dan stok barangnya berkurang.'],
                ],
                'pricing_title' => 'Harga aplikasi kasir offline',
                'pricing_note' => 'Mode offline tersedia di semua paket, termasuk paket gratis, tanpa biaya tambahan.',
                'faq_title' => 'Pertanyaan seputar aplikasi kasir offline',
                'faq' => [
                    ['q' => 'Apakah bisa dipakai tanpa internet sama sekali?', 'a' => 'Tidak. Internet diperlukan untuk mendaftar, masuk ke akun, memuat daftar barang, dan menyinkronkan transaksi. Mode offline dirancang untuk internet yang sesekali putus, bukan untuk toko yang tidak punya internet. Bila Anda membutuhkan program yang tidak pernah tersambung ke internet, Kasir UMKM bukan pilihan yang tepat.'],
                    ['q' => 'Apa saja yang tidak bisa dilakukan saat offline?', 'a' => 'Yang berjalan offline adalah penjualan di layar kasir. Penjualan bayar belakangan (utang pelanggan) tidak bisa diproses saat offline, dan menu lain seperti laporan, stok, dan pembelian memerlukan internet.'],
                    ['q' => 'Apakah transaksi offline bisa tercatat dua kali?', 'a' => 'Tidak. Setiap transaksi offline membawa kode unik. Bila kiriman yang sama sampai dua kali, server mengenalinya dan tidak membuat transaksi baru.'],
                    ['q' => 'Bagaimana jika perangkat mati sebelum sempat sinkron?', 'a' => 'Transaksi tersimpan di penyimpanan browser atau aplikasi pada perangkat itu, dan dikirim saat kasir dibuka lagi dengan internet. Jangan menghapus data browser atau data aplikasi sebelum transaksinya tersinkron, karena datanya ikut terhapus.'],
                    ['q' => 'Kapan stok dan laporan diperbarui?', 'a' => 'Setelah transaksi tersinkron. Selama masih offline, stok di server belum berkurang dan laporan belum memuat transaksi tersebut, jadi sebaiknya sambungkan internet setidaknya sekali sehari.'],
                    ['q' => 'Apakah mode offline gratis?', 'a' => 'Ya. Mode offline tersedia di paket Starter yang gratis selamanya maupun di paket GrowUp.'],
                ],
                'article_keywords' => ['aplikasi kasir', 'kasir manual'],
            ],
        ];

        foreach ($pages as $slug => &$page) {
            $page['slug'] = $slug;
        }

        return $pages;
    }
}
