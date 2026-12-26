<?php

namespace App\Models;

use App\Support\OpaqueId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An upload link that was handed out. It is not an attachment until the file was checked. */
class AttachmentUpload extends Model
{
    protected $fillable = [
        'channel_id',
        'user_id',
        'attachment_id',
        'disk',
        'path',
        'original_name',
        'extension',
        'size',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class);
    }

    public function ref(): string
    {
        return OpaqueId::encode($this->id);
    }
}
