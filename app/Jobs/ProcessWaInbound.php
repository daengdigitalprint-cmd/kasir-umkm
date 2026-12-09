<?php

namespace App\Jobs;

use App\Models\WaContact;
use App\Services\SalesBot\SalesBotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Membalas chat WhatsApp masuk dengan bot CS/Sales.
 *
 * Dijalankan beberapa detik setelah chat tiba. Bila orangnya mengirim chat
 * lagi dalam jeda itu, job ini mundur dan job chat terbaru yang menjawab
 * semuanya sekaligus, seperti orang yang menunggu lawan bicaranya selesai mengetik.
 */
class ProcessWaInbound implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(
        public readonly int $contactId,
        public readonly int $messageId,
    ) {}

    public function handle(SalesBotService $bot): void
    {
        $contact = WaContact::find($this->contactId);

        if (! $contact) {
            return;
        }

        $latestInbound = $contact->messages()->where('direction', 'in')->max('id');

        if ((int) $latestInbound !== $this->messageId) {
            return;
        }

        // Sudah ada balasan setelah chat ini (mis. admin membalas dari HP): tidak perlu dijawab lagi.
        if ($contact->messages()->where('direction', 'out')->where('id', '>', $this->messageId)->exists()) {
            return;
        }

        $bot->replyTo($contact);
    }
}
