<?php

namespace App\Models;

use App\Support\OpaqueId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something the assistant suggested. Nothing on the server carries it out: once the person confirms,
 * their own app does it through the same API as its buttons, with their own access.
 */
class AssistantAction extends Model
{
    public const PENDING = 'pending';

    /** Confirmed and on its way. It stays this way when the app was closed before it could answer. */
    public const CONFIRMED = 'confirmed';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /** Never stored: a pending one past its time. */
    public const EXPIRED = 'expired';

    protected $fillable = ['assistant_message_id', 'type', 'status', 'details', 'result', 'expires_at'];

    protected function casts(): array
    {
        return [
            'details' => 'encrypted:array',
            'result' => 'encrypted',
            'expires_at' => 'datetime',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AssistantMessage::class, 'assistant_message_id');
    }

    public function currentStatus(): string
    {
        return $this->status === self::PENDING && $this->expires_at->isPast() ? self::EXPIRED : $this->status;
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'ref' => OpaqueId::encode($this->id),
            'type' => $this->type,
            'status' => $this->currentStatus(),
            // `title` and `lines` are what the card shows, `input` is what the app will send.
            ...$this->details,
            'result' => $this->result,
            'expires_at' => $this->expires_at->toIso8601String(),
        ];
    }
}
