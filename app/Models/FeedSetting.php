<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Whether the company has a feed, who posts on it, and whether people comment and react. */
class FeedSetting extends Model
{
    public const EVERYONE = 'everyone';

    /** Only people the owner gave feed.post. */
    public const CHOSEN = 'chosen';

    public const MOST_FILES = 10;

    protected $fillable = ['workspace_id', 'enabled', 'posting', 'comments', 'reactions', 'max_files'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'comments' => 'boolean', 'reactions' => 'boolean', 'max_files' => 'integer'];
    }

    /** What a company has before anyone saved anything: off. */
    public static function for(Workspace $workspace): self
    {
        return self::query()->where('workspace_id', $workspace->id)->first() ?? new self([
            'workspace_id' => $workspace->id,
            'enabled' => false,
            'posting' => self::EVERYONE,
            'comments' => true,
            'reactions' => true,
            'max_files' => self::MOST_FILES,
        ]);
    }
}
