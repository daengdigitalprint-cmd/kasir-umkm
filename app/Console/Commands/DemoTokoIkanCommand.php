<?php

namespace App\Console\Commands;

use Database\Seeders\DemoTokoIkanSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Buat / perbarui akun demo toko ikan "Ikan Segar Bahari" (kasir timbang, jasa olah, kesegaran).
 *
 *   php artisan demo:toko-ikan                 (local, kata sandi "password")
 *   php artisan demo:toko-ikan --production    (server, kata sandi acak kuat)
 *
 * Hanya menyentuh toko "demo-ikan-segar-bahari" dan akun demo.ikan@kasirumkm.test.
 * Transaksi demo yang sudah ada tidak dihapus; stok, harga, dan kata sandi dikembalikan.
 */
class DemoTokoIkanCommand extends Command
{
    protected $signature = 'demo:toko-ikan
        {--production : Izinkan berjalan di lingkungan production}
        {--password= : Kata sandi akun demo (minimal 12 karakter). Kosong = dibuat acak di production}';

    protected $description = 'Buat / perbarui akun demo toko ikan (Penjual Ikan / Seafood) dengan data dummy';

    public function handle(): int
    {
        $isLocal = app()->environment(['local', 'testing']);
        if (! $isLocal && ! $this->option('production')) {
            $this->error('Ini lingkungan '.app()->environment().'. Tambahkan --production bila memang ingin membuat akun demo di sini.');

            return self::FAILURE;
        }

        $password = $this->option('password');
        if ($password !== null && mb_strlen($password) < 12) {
            $this->error('Kata sandi minimal 12 karakter.');

            return self::FAILURE;
        }
        if ($password === null && ! $isLocal) {
            // Di server publik jangan pakai "password": buat acak & tampilkan sekali.
            $password = 'Demo-'.Str::password(14, symbols: false);
        }

        $seeder = app(DemoTokoIkanSeeder::class);
        $seeder->password = $password;
        $seeder->allowProduction = ! $isLocal;
        $seeder->setContainer(app())->setCommand($this)->__invoke();

        if (! $isLocal) {
            $this->warn('Simpan kata sandi di atas. Jalankan ulang perintah ini untuk mengembalikan data demo (kata sandi baru).');
        }

        return self::SUCCESS;
    }
}
