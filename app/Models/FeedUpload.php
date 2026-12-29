<?php

namespace App\Models;

use App\Support\OpaqueId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An upload link that was handed out for the feed. It is not a file of the feed until it was checked. */
class FeedUpload extends Model
{
    protected $fillable = ['workspace_id', 'user_id', 'feed_file_id', 'disk', 'path', 'original_name', 'extension', 'size', 'expires_at'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'expires_at' => 'datetime'];
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(FeedFile::class, 'feed_file_id');
    }

    public function ref(): string
    {
        return OpaqueId::encode($this->id);
    }
}
