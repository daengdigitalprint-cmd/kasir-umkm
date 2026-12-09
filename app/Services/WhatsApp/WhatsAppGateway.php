<?php

declare(strict_types=1);

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Penghubung ke gateway WhatsApp pusat (services/whatsapp-gateway, atau gateway
 * lain yang menerima POST {base_url}/api/send { to, message }): kirim pesan,
 * baca status sambungan, tautkan nomor lewat QR, dan putuskan tautan.
 * Konfigurasi di config/whatsapp.php.
 */
class WhatsAppGateway
{
    public function configured(): bool
    {
        return $this->sendUrl() !== null;
    }

    /**
     * Status sambungan nomor di gateway.
     *
     * @return array{reachable: bool, status: string, qr: string|null, phone: string|null, name: string|null, connected_at: string|null, last_error: string|null, webhook_set: bool, error: string|null}
     */
    public function state(): array
    {
        return $this->control('get', '/api/state');
    }

    /**
     * Mulai menautkan nomor: gateway membuat QR dan mencatat alamat webhook bot.
     *
     * @return array<string, mixed>
     */
    public function connect(string $webhookUrl): array
    {
        return $this->control('post', '/api/connect', ['webhook_url' => $webhookUrl], 20);
    }

    /**
     * Putuskan tautan nomor dan hapus kredensialnya di gateway.
     *
     * @return array<string, mixed>
     */
    public function logout(): array
    {
        return $this->control('post', '/api/logout', [], 20);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{reachable: bool, status: string, qr: string|null, phone: string|null, name: string|null, connected_at: string|null, last_error: string|null, webhook_set: bool, error: string|null}
     */
    private function control(string $method, string $path, array $body = [], int $timeout = 8): array
    {
        $blank = [
            'reachable' => false,
            'status' => 'unknown',
            'qr' => null,
            'phone' => null,
            'name' => null,
            'connected_at' => null,
            'last_error' => null,
            'webhook_set' => false,
            'error' => null,
        ];

        $root = $this->rootUrl();

        if ($root === null) {
            return ['error' => 'Gateway WhatsApp belum diatur (WHATSAPP_GATEWAY_URL di .env).'] + $blank;
        }

        try {
            $request = Http::timeout($timeout)->acceptJson()->asJson();
            $token = trim((string) config('whatsapp.token', ''));

            if ($token !== '') {
                $request = $request->withToken($token);
            }

            $response = $method === 'get' ? $request->get($root.$path) : $request->post($root.$path, $body);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp gateway tidak terjangkau', ['path' => $path, 'error' => $e->getMessage()]);

            return ['error' => 'Gateway tidak terjangkau. Pastikan layanan gateway berjalan.'] + $blank;
        }

        if ($response->status() === 401) {
            return ['error' => 'Kunci gateway ditolak. Samakan WHATSAPP_TOKEN dengan GATEWAY_API_KEY.'] + $blank;
        }

        $data = $response->json();

        if ($response->failed() || ! is_array($data) || ! isset($data['status'])) {
            return ['error' => 'Gateway ini tidak mendukung penautan lewat QR (status '.$response->status().').'] + $blank;
        }

        return [
            'reachable' => true,
            'status' => (string) $data['status'],
            'qr' => is_string($data['qr'] ?? null) && str_starts_with($data['qr'], 'data:image/') ? $data['qr'] : null,
            'phone' => filled($data['phone'] ?? null) ? (string) $data['phone'] : null,
            'name' => filled($data['name'] ?? null) ? (string) $data['name'] : null,
            'connected_at' => filled($data['connected_at'] ?? null) ? (string) $data['connected_at'] : null,
            'last_error' => filled($data['last_error'] ?? null) ? (string) $data['last_error'] : null,
            'webhook_set' => (bool) ($data['webhook_set'] ?? false),
            'error' => null,
        ];
    }

    /** Akar gateway tanpa akhiran /api/send atau /send. */
    private function rootUrl(): ?string
    {
        $base = rtrim(trim((string) config('whatsapp.base_url', '')), '/');

        if ($base === '') {
            return null;
        }

        return preg_replace('#(/api)?/send$#', '', $base) ?: null;
    }

    /**
     * @return array{ok: bool, error: string|null}
     */
    public function send(string $to, string $message): array
    {
        $url = $this->sendUrl();

        if ($url === null) {
            return ['ok' => false, 'error' => 'Gateway WhatsApp belum diatur (WHATSAPP_GATEWAY_URL).'];
        }

        $jid = $this->toJid($to);

        if ($jid === '') {
            return ['ok' => false, 'error' => 'Nomor tujuan kosong.'];
        }

        try {
            $request = Http::timeout((int) config('whatsapp.timeout', 10))->asJson();
            $token = trim((string) config('whatsapp.token', ''));

            if ($token !== '') {
                $request = $request->withToken($token);
            }

            $response = $request->post($url, ['to' => $jid, 'message' => $message]);

            if ($response->failed()) {
                Log::warning('WhatsApp gateway menolak kiriman', ['to' => $jid, 'status' => $response->status(), 'body' => $response->body()]);

                $reason = $response->json('error');

                return ['ok' => false, 'error' => is_string($reason) && $reason !== '' ? $reason : 'Gateway membalas status '.$response->status().'.'];
            }

            return ['ok' => true, 'error' => null];
        } catch (\Throwable $e) {
            Log::warning('WhatsApp gateway tidak terjangkau', ['to' => $jid, 'error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'Gateway tidak terjangkau.'];
        }
    }

    /** Alamat kirim: base URL boleh berupa akar gateway atau sudah berakhiran /send. */
    private function sendUrl(): ?string
    {
        $base = rtrim(trim((string) config('whatsapp.base_url', '')), '/');

        if ($base === '') {
            return null;
        }

        return str_ends_with($base, '/send') ? $base : $base.'/api/send';
    }

    private function toJid(string $to): string
    {
        $to = trim($to);

        if ($to === '' || str_contains($to, '@')) {
            return $to;
        }

        $digits = preg_replace('/\D+/', '', $to) ?? '';

        return $digits === '' ? '' : $digits.'@s.whatsapp.net';
    }
}
