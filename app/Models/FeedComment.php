<?php

namespace App\Models;

use App\Support\OpaqueId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What someone wrote under a post. Encrypted here, and readable by the server like the caption. */
class FeedComment extends Model
{
    protected $fillable = ['feed_post_id', 'user_id', 'author_name', 'body', 'mentions', 'client_id'];

    protected $hidden = ['body'];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'mentions' => 'array'];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(FeedPost::class, 'feed_post_id');
    }

    public function ref(): string
    {
        return OpaqueId::encode($this->id);
    }
}
