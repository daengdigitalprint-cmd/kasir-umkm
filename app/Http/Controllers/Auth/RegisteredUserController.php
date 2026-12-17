<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AffiliateService;
use App\Support\BusinessTypePresets;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Show the registration page.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/Register', [
            // Datang lewat link afiliasi: kodenya sudah terpasang di form.
            'referralCode' => AffiliateService::codeFromCookie($request),
            // Keuntungan daftar lewat kode referal: trial Pro lebih panjang (0 = tidak ada).
            'referralTrialDays' => AffiliateService::rules()['referred_trial_days'],
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        // Nomor WhatsApp dinormalkan ke format 62xxxxxxxxxx (siap dipakai wa.me)
        // sebelum divalidasi, jadi pengguna bebas mengetik 08…, +62…, atau 62….
        $request->merge([
            'whatsapp' => self::normalizeWhatsapp($request->input('whatsapp')),
            'referral_code' => AffiliateService::normalizeCode($request->input('referral_code')) ?: null,
        ]);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:'.User::class,
            'whatsapp' => ['required', 'string', 'regex:/^628\d{7,12}$/'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // Kode referal opsional; bila diisi harus milik afiliator yang aktif.
            'referral_code' => ['nullable', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail) {
                if (! AffiliateService::findByCode($value)) {
                    $fail('Kode referal tidak ditemukan. Periksa lagi, atau kosongkan bila tidak punya.');
                }
            }],
        ], [
            'whatsapp.required' => 'Nomor WhatsApp wajib diisi.',
            'whatsapp.regex' => 'Nomor WhatsApp tidak valid. Contoh: 0812 3456 7890.',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'phone' => $request->whatsapp,
            // Jenis usaha dipilih saat membuat toko pertama; default general.
            'business_type' => in_array($request->business_type, array_keys(BusinessTypePresets::TYPES), true)
                ? $request->business_type
                : 'general',
            'password' => Hash::make($request->password),
        ]);

        event(new Registered($user));

        // Program afiliasi: kaitkan akun baru dengan afiliator (kode di form mengalahkan cookie).
        rescue(fn () => AffiliateService::attributeRegistration($user, $request, $request->input('referral_code')));

        Auth::login($user);

        // Langsung ke langkah 2 (siapkan toko) — tanpa mampir dashboard yang
        // akan melempar balik dengan pesan error "perlu membuat toko".
        // Flash analytics_event dikirim sekali ke dataLayer oleh frontend (resources/js/lib/analytics.ts),
        // supaya konversi "daftar akun" terhitung tepat saat akun dibuat, bukan tiap halaman ini dibuka.
        return to_route('stores.create')->with('analytics_event', 'sign_up');
    }

    /**
     * 0812-3456-7890 / +62 812 3456 7890 / 812… -> 6281234567890.
     */
    public static function normalizeWhatsapp(mixed $value): string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62'.$digits;
        }

        return $digits;
    }
}
