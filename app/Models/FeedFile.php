<?php

namespace App\Models;

use App\Support\OpaqueId;
use App\Support\UploadRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A picture or a document of the feed. FileStore keeps it, and the small copy of a picture beside it. */
class FeedFile extends Model
{
    protected $fillable = ['workspace_id', 'feed_post_id', 'user_id', 'position', 'disk', 'path', 'thumb_disk', 'thumb_path', 'original_name', 'extension', 'size', 'width', 'height'];

    protected $hidden = ['disk', 'path', 'thumb_disk', 'thumb_path'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'size' => 'integer', 'width' => 'integer', 'height' => 'integer'];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(FeedPost::class, 'feed_post_id');
    }

    /** From our own list, never from what the upload said it was. */
    public function mime(): string
    {
        return UploadRules::mime($this->extension, UploadRules::FEED);
    }

    public function isImage(): bool
    {
        return UploadRules::kind($this->extension, UploadRules::FEED) === 'image';
    }

    /** What a small copy is served as: it is a JPEG or a WebP, and its name says which. */
    public function thumbMime(): string
    {
        return str_ends_with((string) $this->thumb_path, '.webp') ? 'image/webp' : 'image/jpeg';
    }

    public static function folder(int $workspaceId): string
    {
        return 'feed/'.$workspaceId;
    }

    public static function thumbFolder(int $workspaceId): string
    {
        return self::folder($workspaceId).'/thumbs';
    }

    public function ref(): string
    {
        return OpaqueId::encode($this->id);
    }
}
