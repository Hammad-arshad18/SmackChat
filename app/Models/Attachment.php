<?php

namespace App\Models;

use App\Services\FileStore;
use App\Support\OpaqueId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Attachment extends Model
{
    protected $fillable = [
        'channel_id',
        'message_id',
        'user_id',
        'disk',
        'path',
        'original_name',
        'extension',
        'mime_type',
        'size',
        'width',
        'height',
    ];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function kind(): string
    {
        if (str_starts_with($this->mime_type, 'image/')) {
            return 'image';
        }

        if (str_starts_with($this->mime_type, 'video/')) {
            return 'video';
        }

        return 'file';
    }

    public function ref(): string
    {
        return OpaqueId::encode($this->id);
    }

    public function url(): string
    {
        return url('/api/attachments/'.$this->ref());
    }

    /** Pictures, videos and PDFs open in the browser. The rest is downloaded. */
    public function opensInBrowser(): bool
    {
        return $this->kind() !== 'file' || $this->mime_type === 'application/pdf';
    }

    public function present(): array
    {
        $direct = app(FileStore::class)->direct($this->disk);
        $sealed = FileStore::sealed($this->path);

        return [
            'id' => $this->id,
            'ref' => $this->ref(),
            'name' => $this->original_name,
            'mime' => $this->mime_type,
            'extension' => $this->extension,
            'size' => (int) $this->size,
            'width' => $this->width ? (int) $this->width : null,
            'height' => $this->height ? (int) $this->height : null,
            'kind' => $this->kind(),
            'url' => $this->url(),
            // In a bucket the app can reach: ask `{url}/link` for a short-lived link instead of loading it through this server.
            'direct' => $direct && ! $sealed,
            // The same for an app that opens encrypted files: `{url}/link?sealed=1` has the key as well.
            'sealed' => $direct && $sealed,
        ];
    }
}
