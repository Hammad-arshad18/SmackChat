<?php

namespace App\Models;

use App\Support\FeedDocument;
use App\Support\OpaqueId;
use App\Support\RichText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What someone told or showed the company: words, pictures and documents, or any of them.
 * The words are a document (FeedDocument), kept encrypted here and the server can read it: the feed is not end to end.
 */
class FeedPost extends Model
{
    protected $fillable = ['workspace_id', 'user_id', 'author_name', 'body', 'mentions', 'client_id', 'comments_count', 'pinned_at', 'edited_at', 'deleted_at', 'publish_at'];

    protected $hidden = ['body'];

    protected function casts(): array
    {
        return [
            'body' => 'encrypted',
            'mentions' => 'array',
            'comments_count' => 'integer',
            'pinned_at' => 'datetime',
            'edited_at' => 'datetime',
            'deleted_at' => 'datetime',
            'publish_at' => 'datetime',
        ];
    }

    public function files(): HasMany
    {
        return $this->hasMany(FeedFile::class)->orderBy('position')->orderBy('id');
    }

    /**
     * What a post is left with when it is deleted: a mark that it is gone, and none of its words.
     * Without its `client_id`, so that the same post can be made again.
     *
     * @return array<string, mixed>
     */
    public static function goneValues(): array
    {
        return ['deleted_at' => now(), 'updated_at' => now(), 'body' => null, 'mentions' => null, 'pinned_at' => null, 'comments_count' => 0, 'client_id' => null, 'publish_at' => null];
    }

    /** What it says, as the editor made it, or null for a post that is only pictures and documents. */
    public function document(): ?array
    {
        return FeedDocument::read($this->body);
    }

    /** The same as words alone, for an app that shows no more, and for the person's own export. */
    public function text(): ?string
    {
        $document = $this->document();

        return $document ? trim(RichText::plain($document)) : null;
    }

    /**
     * A deleted post stays for a while, as a mark for open pages. Nobody is shown it, and nobody
     * but its author one that still waits for its time.
     */
    public function scopeShown(Builder $query): void
    {
        $query->whereNull('deleted_at')->whereNull('publish_at');
    }

    /** Written, and not on the feed before its time. */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull('deleted_at')->whereNotNull('publish_at');
    }

    /** Its time went by and it could not go out then. It waits for its author, not for the clock. */
    public function missed(): bool
    {
        return $this->publish_at !== null && $this->publish_at->lt(now()->subMinutes((int) config('smackchat.feed.schedule_grace_minutes')));
    }

    public function ref(): string
    {
        return OpaqueId::encode($this->id);
    }
}
