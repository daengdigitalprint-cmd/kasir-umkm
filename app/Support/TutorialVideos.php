<?php

namespace App\Support;

/**
 * Daftar video tutorial YouTube untuk halaman landing /tutorial, dikelompokkan per playlist.
 *
 * Datanya ada di resources/data/tutorial-videos.json, dibuat oleh
 * video-konten/_tools/tutorial-ke-landing.py dari catatan upload YouTube.
 */
class TutorialVideos
{
    public static function path(): string
    {
        return resource_path('data/tutorial-videos.json');
    }

    /**
     * @return array{channel: string, utama: array{id: string, judul: string}|null, playlist: list<array<string, mixed>>}
     */
    public static function payload(): array
    {
        $data = is_file(self::path()) ? json_decode((string) file_get_contents(self::path()), true) : null;

        return [
            'channel' => $data['channel'] ?? 'https://www.youtube.com/@kasir_UMKM',
            'utama' => $data['utama'] ?? null,
            'playlist' => array_values($data['playlist'] ?? []),
        ];
    }

    /** Tanggal upload terbaru (untuk lastmod sitemap). */
    public static function lastUpdated(): ?string
    {
        $dates = [];
        foreach (self::payload()['playlist'] as $playlist) {
            foreach ($playlist['video'] ?? [] as $video) {
                if (! empty($video['diupload'])) {
                    $dates[] = $video['diupload'];
                }
            }
        }

        return $dates ? max($dates) : null;
    }
}
