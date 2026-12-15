<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Support\CustomerDisplay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Layar Pelanggan: halaman pengaturan (kasir/pemilik), kiriman keadaan keranjang dari POS,
 * dan halaman layar publik yang dibuka di monitor kedua atau tablet (tanpa login, lewat token).
 */
class CustomerDisplayController extends Controller
{
    /**
     * Halaman "Layar Pelanggan": cara pakai, tautan, dan pengaturan tampilan.
     * Selama fitur belum dinyalakan di Pengaturan → Fitur, halaman hanya menunjukkan caranya.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $store = $user->store;

        return Inertia::render('CustomerDisplay/Settings', [
            'display' => CustomerDisplay::settingsPayload($store),
            'registerId' => $user->id,
            'canManage' => $user->canManageStoreSettings(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canManageStoreSettings(), 403);
        // Dinyalakan dulu di Pengaturan → Fitur.
        abort_unless(CustomerDisplay::enabled($request->user()->store), 404);

        CustomerDisplay::save($request->user()->store, $request);

        return back()->with('success', 'Pengaturan layar pelanggan disimpan.');
    }

    /** Buat tautan baru; tautan lama langsung tidak berlaku. */
    public function regenerate(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canManageStoreSettings(), 403);
        abort_unless(CustomerDisplay::enabled($request->user()->store), 404);

        CustomerDisplay::regenerateToken($request->user()->store);

        return back()->with('success', 'Tautan layar pelanggan diganti. Buka ulang layar dengan tautan yang baru.');
    }

    /** POS mengirim keadaan keranjang terbaru untuk layar di perangkat lain. */
    public function push(Request $request): JsonResponse
    {
        $user = $request->user();
        $store = $user->store;

        if (! CustomerDisplay::enabled($store)) {
            return response()->json(['ok' => false, 'enabled' => false]);
        }

        $state = CustomerDisplay::sanitizeState((array) $request->input('state', []));
        CustomerDisplay::putState($store, (int) $user->id, $state);

        return response()->json(['ok' => true, 'enabled' => true, 'remote' => CustomerDisplay::remoteSeen($store->id)]);
    }

    /** Halaman layar yang dilihat pembeli (publik, lewat token). */
    public function screen(Request $request, string $token): Response
    {
        $hit = CustomerDisplay::resolveToken($token);
        $store = $hit ? Store::query()->find($hit['store_id']) : null;

        if (! $store) {
            return Inertia::render('CustomerDisplay/Screen', ['config' => null, 'token' => $token]);
        }

        return Inertia::render('CustomerDisplay/Screen', [
            'config' => CustomerDisplay::screenConfig($store),
            'token' => $token,
            'channel' => CustomerDisplay::channelName($token),
            'initialState' => CustomerDisplay::getState($store->id, $this->register($request)),
        ]);
    }

    /**
     * Keadaan keranjang untuk layar. Dipanggil berkala; bila tidak ada yang berubah
     * sejak `since`, hanya versi yang dikirim supaya responsnya kecil.
     */
    public function state(Request $request, string $token): JsonResponse
    {
        $hit = CustomerDisplay::resolveToken($token);
        if (! $hit) {
            return response()->json(['gone' => true], 404);
        }

        if ($request->boolean('ping')) {
            CustomerDisplay::markSeen($hit['store_id']);
        }

        $state = CustomerDisplay::getState($hit['store_id'], $this->register($request));
        $ver = (int) ($state['ver'] ?? 0);
        $same = $state !== null && $request->filled('since') && (int) $request->input('since') === $ver;

        return response()
            ->json(['config' => $hit['version'], 'ver' => $ver, 'state' => $same ? null : $state, 'same' => $same])
            ->header('Cache-Control', 'no-store');
    }

    /** Kode kasir pada tautan (?k=): hanya angka; kosong = kasir yang terakhir aktif. */
    private function register(Request $request): ?string
    {
        $k = (string) $request->query('k', '');

        return preg_match('/^\d{1,12}$/', $k) ? $k : null;
    }
}
