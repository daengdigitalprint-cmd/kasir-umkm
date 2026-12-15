<?php

namespace App\Services\Pos;

use App\Models\Transaction;
use App\Models\TransactionPayment;
use Illuminate\Http\Request;

/**
 * Baris pembayaran penjualan kasir: memecah nominal per metode (tunai, QRIS, transfer, ...),
 * menentukan metode dominan, porsi tunai, dan menyimpannya ke transaction_payments.
 */
class PaymentLines
{
    /**
     * Batas nominal bayar per transaksi (Rp 999 miliar). Kolom uang di tabel
     * `transactions` bertipe decimal(15,2); tanpa batas ini, nominal yang
     * kepanjangan (mis. barcode ter-scan ke kolom uang diterima) lolos validasi
     * lalu ditolak MySQL dengan galat SQL mentah.
     */
    public const MAX_PAYMENT_AMOUNT = 999999999999;

    public const PAYMENT_AMOUNT_MESSAGES = [
        'amount_paid.max' => 'Nominal bayar terlalu besar. Periksa lagi uang yang diterima.',
        'payments.*.amount.max' => 'Nominal bayar terlalu besar. Periksa lagi uang yang diterima.',
        'tip_amount.max' => 'Nominal tip terlalu besar.',
    ];

    /**
     * Baris pembayaran split tender dari request, sudah divalidasi.
     *
     * Mengembalikan array kosong bila kasir memakai satu metode seperti biasa,
     * sehingga seluruh jalur lama tidak berubah perilakunya.
     *
     * @return list<array{method: string, amount: float, reference: ?string}>
     */
    public function resolvePaymentLines(Request $request, float $balanceDue, bool $isCredit): array
    {
        $raw = $request->input('payments');

        if (! is_array($raw) || $raw === []) {
            return [];
        }

        if ($isCredit) {
            throw new \Exception('Penjualan kredit tidak dapat dibagi ke beberapa metode pembayaran.');
        }

        $lines = [];
        $cashCount = 0;

        foreach ($raw as $index => $row) {
            $method = is_array($row) ? (string) ($row['method'] ?? '') : '';
            $amount = is_array($row) ? round((float) ($row['amount'] ?? 0), 2) : 0.0;

            if (! in_array($method, TransactionPayment::METHODS, true)) {
                throw new \Exception("Metode pembayaran «{$method}» tidak dikenal.");
            }
            if ($amount <= 0) {
                throw new \Exception('Setiap baris pembayaran harus bernilai lebih dari nol.');
            }
            if ($method === 'cash') {
                $cashCount++;
            }

            $reference = is_array($row) && isset($row['reference']) ? trim((string) $row['reference']) : null;

            $lines[] = [
                'method' => $method,
                'amount' => $amount,
                'reference' => $reference === '' ? null : mb_substr((string) $reference, 0, 100),
                'sort_order' => $index,
            ];
        }

        if (count($lines) > 5) {
            throw new \Exception('Maksimal 5 metode pembayaran dalam satu transaksi.');
        }
        if ($cashCount > 1) {
            throw new \Exception('Pembayaran tunai cukup satu baris; gabungkan nominalnya.');
        }

        $total = round(array_sum(array_column($lines, 'amount')), 2);

        if ($total + 0.009 < $balanceDue) {
            throw new \Exception('Total pembayaran kurang dari tagihan.');
        }

        // Kembalian hanya masuk akal untuk uang tunai. Metode non-tunai yang
        // melebihi tagihan hampir pasti salah ketik, jadi ditolak lebih awal.
        if ($cashCount === 0 && $total - $balanceDue > 0.009) {
            throw new \Exception('Pembayaran non-tunai tidak boleh melebihi tagihan.');
        }

        return $lines;
    }

    /**
     * Metode yang dipakai sebagai label transaksi: nominal terbesar.
     *
     * @param  list<array{method: string, amount: float}>  $lines
     */
    public function dominantPaymentMethod(array $lines, ?string $fallback): string
    {
        if ($lines === []) {
            return $fallback ?: 'cash';
        }

        $byMethod = [];
        foreach ($lines as $line) {
            $byMethod[$line['method']] = ($byMethod[$line['method']] ?? 0) + $line['amount'];
        }
        arsort($byMethod);

        return (string) array_key_first($byMethod);
    }

    /**
     * Uang tunai yang benar-benar tinggal di laci (sudah dikurangi kembalian).
     *
     * @param  list<array{method: string, amount: float}>  $lines
     */
    public function cashPortion(array $lines, ?string $fallbackMethod, float $amountPaid, float $balanceDue, bool $isCredit): float
    {
        if ($isCredit) {
            return 0.0;
        }

        if ($lines === []) {
            return ($fallbackMethod ?? 'cash') === 'cash'
                ? round(min($amountPaid, $balanceDue), 2)
                : 0.0;
        }

        $cash = 0.0;
        $nonCash = 0.0;
        foreach ($lines as $line) {
            if ($line['method'] === 'cash') {
                $cash += $line['amount'];
            } else {
                $nonCash += $line['amount'];
            }
        }

        // Kembalian diambil dari uang tunai, jadi porsi tunai dibatasi sisa tagihan
        // setelah dikurangi bagian non-tunai.
        return round(max(0, min($cash, $balanceDue - $nonCash)), 2);
    }

    /**
     * Simpan rincian pembayaran. Transaksi satu metode tetap menulis satu baris
     * supaya laporan rincian metode punya satu sumber data saja.
     *
     * @param  list<array{method: string, amount: float, reference: ?string, sort_order: int}>  $lines
     */
    public function storePaymentLines(Transaction $transaction, array $lines, float $amountPaid, float $balanceDue): void
    {
        if ($lines === []) {
            $lines = [[
                'method' => $transaction->payment_method ?: 'cash',
                'amount' => round(min($amountPaid, $balanceDue), 2),
                'reference' => null,
                'sort_order' => 0,
            ]];
        } else {
            // Kembalian diambil dari baris tunai agar rincian = uang yang benar-benar diterima.
            $change = round(max(0, $amountPaid - $balanceDue), 2);
            foreach ($lines as $index => $line) {
                if ($change > 0 && $line['method'] === 'cash') {
                    $lines[$index]['amount'] = round($line['amount'] - $change, 2);
                    $change = 0;
                }
            }
        }

        foreach ($lines as $line) {
            if ($line['amount'] <= 0) {
                continue;
            }

            TransactionPayment::create([
                'transaction_id' => $transaction->id,
                'store_id' => $transaction->store_id,
                'method' => $line['method'],
                'amount' => $line['amount'],
                'reference' => $line['reference'] ?? null,
                'sort_order' => $line['sort_order'] ?? 0,
            ]);
        }
    }

    /**
     * Bagi total (rupiah) ke N bagian bilangan bulat sen, jumlah tepat sama dengan total.
     *
     * @return list<float>
     */
    public function splitTotalIntoRupiahShares(float $total, int $parts): array
    {
        if ($parts < 2) {
            return [round($total, 2)];
        }

        $cents = (int) round($total * 100);
        $base = intdiv($cents, $parts);
        $rem = $cents % $parts;
        $out = [];
        for ($i = 0; $i < $parts; $i++) {
            $out[] = round(($base + ($i < $rem ? 1 : 0)) / 100, 2);
        }

        return $out;
    }
}
