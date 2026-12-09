<?php

declare(strict_types=1);

namespace App\Services\SalesBot;

/**
 * Hasil olahan jawaban AI: gelembung chat siap kirim plus sinyal untuk sistem.
 */
final class BotReply
{
    /**
     * @param  array<int, string>  $bubbles
     */
    public function __construct(
        public readonly array $bubbles = [],
        public readonly bool $handover = false,
        public readonly bool $skip = false,
        public readonly ?string $error = null,
        /** Ringkasan dari bot untuk admin: apa yang dibutuhkan orangnya. Tidak dikirim ke kontak. */
        public readonly ?string $handoverNote = null,
    ) {}

    public static function failed(string $error): self
    {
        return new self(error: $error);
    }

    public function ok(): bool
    {
        return $this->error === null;
    }

    public function isEmpty(): bool
    {
        return $this->bubbles === [];
    }

    public function text(): string
    {
        return implode("\n\n", $this->bubbles);
    }
}
