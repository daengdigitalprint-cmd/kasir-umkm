<?php

namespace App\Http\Controllers;

use App\Models\DeliveryOrder;
use App\Support\CourierCod;
use App\Support\CustomerSegments;
use App\Support\DeliveryFeatures;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tugas Antar untuk peran Kurir (/kurir): daftar pengantaran yang harus diantar,
 * tombol "Mulai antar" dan "Sampai" dengan foto bukti paket diterima.
 *
 * Kurir hanya melihat pengantaran miliknya dan pengantaran yang belum punya kurir
 * (bisa diambil). Pembayaran tetap dicatat kasir di menu Pengantaran.
 */
class CourierController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $store = $user->store;
        $active = [DeliveryOrder::STATUS_PREPARING, DeliveryOrder::STATUS_ON_THE_WAY];
        $with = [
            // payment_details wajib ikut: dipakai untuk mengenali pesanan pesan antar (CourierCod::requiresCollection).
            'transaction:id,transaction_number,total_amount,payment_status,payment_method,payment_details',
            'transaction.items:id,transaction_id,product_name,quantity,modifiers',
        ];

        $mine = DeliveryOrder::query()
            ->where('store_id', $store->id)
            ->where('courier_user_id', $user->id)
            ->whereIn('status', $active)
            ->with($with)
            // Yang sedang diantar di atas, lalu yang paling lama menunggu.
            ->orderByRaw('CASE status WHEN ? THEN 0 ELSE 1 END', [DeliveryOrder::STATUS_ON_THE_WAY])
            ->oldest()
            ->get();

        $open = DeliveryOrder::query()
            ->where('store_id', $store->id)
            ->whereNull('courier_user_id')
            ->whereNull('courier_name')
            ->whereIn('status', $active)
            ->with($with)
            ->oldest()
            ->limit(30)
            ->get();

        $doneToday = DeliveryOrder::query()
            ->where('store_id', $store->id)
            ->where('delivered_by_user_id', $user->id)
            ->where('status', DeliveryOrder::STATUS_DELIVERED)
            ->where('delivered_at', '>=', now()->startOfDay())
            ->with($with)
            ->latest('delivered_at')
            ->limit(50)
            ->get();

        return Inertia::render('Courier/Index', [
            'storeName' => $store->name,
            'courierName' => $user->name,
            'enabled' => DeliveryFeatures::enabled($store),
            'mine' => $mine->map(fn (DeliveryOrder $d) => $this->row($d))->values(),
            'open' => $open->map(fn (DeliveryOrder $d) => $this->row($d))->values(),
            'done' => $doneToday->map(fn (DeliveryOrder $d) => $this->row($d))->values(),
            // Uang tunai COD yang masih dipegang kurir ini (belum disetor ke kasir).
            'cashHeld' => CourierCod::cashHeld($store->id, $user->id),
        ]);
    }

    /** Ambil pengantaran yang belum punya kurir. */
    public function claim(Request $request, DeliveryOrder $deliveryOrder): RedirectResponse
    {
        $this->authorizeStore($request, $deliveryOrder);
        $user = $request->user();

        // Syarat "belum punya kurir" ikut di WHERE supaya dua kurir tidak mengambil pesanan yang sama.
        $claimed = DeliveryOrder::query()
            ->whereKey($deliveryOrder->id)
            ->whereNull('courier_user_id')
            ->whereNull('courier_name')
            ->whereIn('status', [DeliveryOrder::STATUS_PREPARING, DeliveryOrder::STATUS_ON_THE_WAY])
            ->update(['courier_user_id' => $user->id, 'courier_name' => DeliveryFeatures::cleanCourierName($user->name), 'updated_at' => now()]);

        return $claimed
            ? back()->with('success', 'Pengantaran diambil. Cek alamatnya lalu mulai antar.')
            : back()->with('error', 'Pengantaran ini sudah diambil kurir lain atau sudah selesai.');
    }

    /** Mulai antar: Disiapkan → Diantar. */
    public function depart(Request $request, DeliveryOrder $deliveryOrder): RedirectResponse
    {
        $this->authorizeMine($request, $deliveryOrder);

        if ($deliveryOrder->status !== DeliveryOrder::STATUS_PREPARING) {
            return back()->with('error', 'Pengantaran ini sudah '.mb_strtolower(DeliveryOrder::LABELS[$deliveryOrder->status] ?? 'diproses').'.');
        }

        $deliveryOrder->update(['status' => DeliveryOrder::STATUS_ON_THE_WAY, 'dispatched_at' => now()]);

        return back()->with('success', 'Selamat mengantar! Tekan "Sampai" setelah paket diterima.');
    }

    /** Sampai: wajib foto bukti paket diterima. Diantar → Selesai. */
    public function arrive(Request $request, DeliveryOrder $deliveryOrder): RedirectResponse
    {
        $this->authorizeMine($request, $deliveryOrder);

        if ($deliveryOrder->status !== DeliveryOrder::STATUS_ON_THE_WAY) {
            return back()->with('error', $deliveryOrder->status === DeliveryOrder::STATUS_PREPARING
                ? 'Tekan "Mulai antar" terlebih dahulu.'
                : 'Pengantaran ini sudah '.mb_strtolower(DeliveryOrder::LABELS[$deliveryOrder->status] ?? 'diproses').'.');
        }

        $mustCollect = CourierCod::requiresCollection($deliveryOrder);

        $validated = $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            // Pesanan belum lunas: kurir wajib mencatat cara bayar pelanggan.
            'cod_method' => [$mustCollect ? 'required' : 'nullable', 'in:'.CourierCod::METHOD_CASH.','.CourierCod::METHOD_TRANSFER],
        ], [
            'cod_method.required' => 'Pilih cara bayar pelanggan: tunai atau transfer/QRIS ke toko.',
            'cod_method.in' => 'Cara bayar tidak dikenal.',

            'photo.required' => 'Foto bukti paket diterima wajib diunggah.',
            'photo.image' => 'Bukti harus berupa foto.',
            'photo.mimes' => 'Format foto harus JPG, PNG, atau WebP.',
            'photo.max' => 'Ukuran foto maksimal 8 MB.',
        ]);

        $path = $request->file('photo')->store('delivery-proofs/'.$deliveryOrder->store_id, 'public');
        if ($deliveryOrder->proof_photo_path) {
            Storage::disk('public')->delete($deliveryOrder->proof_photo_path);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($deliveryOrder, $path, $request, $mustCollect, $validated) {
            $deliveryOrder->update([
                'status' => DeliveryOrder::STATUS_DELIVERED,
                'delivered_at' => now(),
                'proof_photo_path' => $path,
                'delivered_by_user_id' => $request->user()->id,
            ]);

            if ($mustCollect) {
                CourierCod::recordAtArrival($deliveryOrder, $request->user(), $validated['cod_method']);
            }
        });

        if ($mustCollect && $validated['cod_method'] === CourierCod::METHOD_CASH) {
            return back()->with('success', 'Pengantaran selesai. Tunai Rp'.number_format((float) $deliveryOrder->cod_amount, 0, ',', '.').' dicatat di tangan Anda — setorkan ke kasir.');
        }

        return back()->with('success', $mustCollect
            ? 'Pengantaran selesai. Kasir akan mencocokkan transfer pelanggan.'
            : 'Pengantaran selesai. Bukti terima tersimpan.');
    }

    /** @return array<string, mixed> */
    private function row(DeliveryOrder $d): array
    {
        $transaction = $d->transaction;
        $unpaid = $transaction !== null && $transaction->payment_status !== 'paid';

        return [
            'id' => $d->id,
            'status' => $d->status,
            'status_label' => DeliveryOrder::LABELS[$d->status] ?? $d->status,
            'recipient_name' => $d->recipient_name,
            'phone' => $d->phone,
            'whatsapp' => CustomerSegments::whatsappNumber($d->phone),
            'address' => $d->address,
            'latitude' => $d->latitude,
            'longitude' => $d->longitude,
            'notes' => $d->notes,
            'number' => $transaction?->transaction_number,
            'total' => (float) ($transaction?->total_amount ?? 0),
            // Belum lunas (pesan antar) = kurir menagih saat sampai dan mencatat cara bayarnya.
            'collect' => CourierCod::requiresCollection($d),
            'cod_status' => $d->cod_status,
            'cod_method' => $d->cod_method,
            'cod_amount' => $d->cod_amount !== null ? (float) $d->cod_amount : null,
            'paid' => ! $unpaid,
            'items' => $transaction
                ? $transaction->items->map(fn ($i) => [
                    'name' => $i->product_name,
                    'quantity' => (float) $i->quantity,
                    'note' => GuestMenuController::guestItem($i)['note'],
                ])->values()->all()
                : [],
            'created_at' => $d->created_at?->toIso8601String(),
            'dispatched_at' => $d->dispatched_at?->toIso8601String(),
            'delivered_at' => $d->delivered_at?->toIso8601String(),
            'proof_url' => $d->proofPhotoUrl(),
        ];
    }

    private function authorizeStore(Request $request, DeliveryOrder $deliveryOrder): void
    {
        abort_unless((int) $deliveryOrder->store_id === (int) $request->user()->store?->id, 404);
    }

    /** Hanya kurir yang ditugaskan yang boleh mengubah status pengantaran ini. */
    private function authorizeMine(Request $request, DeliveryOrder $deliveryOrder): void
    {
        $this->authorizeStore($request, $deliveryOrder);
        abort_unless((int) $deliveryOrder->courier_user_id === (int) $request->user()->id, 403);
    }
}
