<?php

namespace App\Providers;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use App\Observers\CustomerObserver;
use App\Observers\ProductObserver;
use App\Observers\TransactionObserver;
use App\Services\AI\AiPeriod;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->muteIdleJumpBridge();
    }

    /**
     * NativePHP Mobile mengirim dua panggilan ke "Jump bridge" (TCP 127.0.0.1:3002)
     * saat boot di setiap request: setelan overlay FPS dan tema UI. Tanpa sesi
     * `native:jump`, tidak ada yang mendengarkan di port itu, dan di Windows tiap
     * percobaan sambung baru gagal setelah ±2 detik, sehingga semua halaman
     * bertambah ±4 detik. Di luar sesi Jump, bridge dibungkam supaya kedua
     * panggilan itu langsung selesai. JUMP_BRIDGE_PORT adalah penanda sesi Jump
     * yang dipakai paketnya sendiri; di perangkat, bridge ini tidak dipakai.
     */
    private function muteIdleJumpBridge(): void
    {
        if (getenv('JUMP_BRIDGE_PORT') !== false || $this->app->runningUnitTests()) {
            return;
        }

        if (class_exists(\Native\Mobile\JumpBridge::class)) {
            \Native\Mobile\JumpBridge::instance()->mute();
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Link aset Vite ditulis relatif (/build/assets/...), sama persis dengan yang dicari pemuat
        // Vite (link[href="/build/..."]). Dengan URL absolut, Vite tidak mengenali CSS yang sudah
        // dipasang server dan menambahkan salinannya di akhir <head>; urutan cascade berubah dan
        // beranda sempat bergeser (CLS ±0,1 di desktop: menu tab dashboard kehilangan padding).
        Vite::createAssetPathsUsing(fn (string $path, ?bool $secure = null): string => '/'.ltrim($path, '/'));

        // Observer untuk invalidasi cache otomatis saat data master/laporan berubah
        Transaction::observe(TransactionObserver::class);
        Product::observe(ProductObserver::class);
        Customer::observe(CustomerObserver::class);

        $this->guardAgainstLazyLoading();

        // Email bawaan Laravel (reset & verifikasi) memakai tampilan email Kasir UMKM.
        ResetPassword::toMailUsing(function (object $notifiable, string $token): MailMessage {
            $broker = (string) config('auth.defaults.passwords');

            return (new MailMessage)
                ->subject('Atur ulang kata sandi Kasir UMKM')
                ->view('emails.reset-password', [
                    'name' => $notifiable->name ?? null,
                    'email' => $notifiable->getEmailForPasswordReset(),
                    'url' => route('password.reset', [
                        'token' => $token,
                        'email' => $notifiable->getEmailForPasswordReset(),
                    ]),
                    'time' => self::emailTime($notifiable),
                    'expireMinutes' => (int) config("auth.passwords.{$broker}.expire", 60),
                ]);
        });

        VerifyEmail::toMailUsing(fn (object $notifiable, string $url): MailMessage => (new MailMessage)
            ->subject('Verifikasi alamat email Kasir UMKM')
            ->view('emails.verify-email', [
                'name' => $notifiable->name ?? null,
                'email' => $notifiable->getEmailForVerification(),
                'url' => $url,
                'time' => self::emailTime($notifiable),
            ]));

        // Force HTTPS in production
        if (app()->environment('production')) {
            URL::forceScheme('https');
            // URL yang dibuat (canonical, og:url, sitemap, link email) selalu memakai APP_URL,
            // bukan host yang sedang diakses (mis. www.).
            URL::forceRootUrl((string) config('app.url'));
        }
    }

    /**
     * Pengaman N+1: relasi yang dimuat malas dari model hasil koleksi (>1 baris) ditolak.
     * Di tes → exception, supaya N+1 baru ketahuan sebelum rilis. Di lokal → dicatat ke log
     * sebagai peringatan agar pekerjaan tidak terhenti. Di produksi dimatikan (tanpa risiko).
     */
    private function guardAgainstLazyLoading(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        if ($this->app->runningUnitTests()) {
            return;
        }

        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
            Log::warning('Lazy loading (calon N+1): '.$model::class.'::'.$relation.' — muat dengan with()/load().');
        });
    }

    /** Waktu sekarang menurut jam toko pengguna (default WIB) untuk isi email. */
    private static function emailTime(object $notifiable): string
    {
        $store = $notifiable instanceof User ? $notifiable->store : null;
        $store ??= new Store(['timezone' => 'Asia/Jakarta']);

        return AiPeriod::now($store)->locale('id')->translatedFormat('d F Y, H:i').' '.AiPeriod::timezoneLabel($store);
    }
}
