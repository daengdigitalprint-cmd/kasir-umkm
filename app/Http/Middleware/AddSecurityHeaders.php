<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan dasar untuk semua respons aplikasi.
 *
 * - nosniff: browser tidak menebak tipe file (mencegah unggahan dijalankan sebagai skrip).
 * - SAMEORIGIN: halaman tidak bisa dibingkai situs lain (clickjacking); iframe milik
 *   sendiri (pratinjau Layar Pelanggan) tetap jalan.
 * - Referrer-Policy: URL lengkap (bisa berisi token/kode) tidak dikirim ke situs lain.
 *
 * Header yang sudah diset oleh route/respons lain tidak ditimpa.
 */
class AddSecurityHeaders
{
    private const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
