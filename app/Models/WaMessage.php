<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu gelembung chat WhatsApp antara nomor pusat dan sebuah kontak.
 */
class WaMessage extends Model
{
    public const SENDER_CONTACT = 'contact';

    public const SENDER_BOT = 'bot';

    public const SENDER_ADMIN = 'admin';

    protected $fillable = [
        'wa_contact_id',
        'direction',
        'sender',
        'kind',
        'body',
        'wa_message_id',
        'status',
        'error',
    ];

    public function contact(): BelongsTo
    {
        return $this->belongsTo(WaContact::class, 'wa_contact_id');
    }

    public function isInbound(): bool
    {
        return $this->direction === 'in';
    }
}
