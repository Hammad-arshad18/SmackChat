<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeedReaction extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['feed_post_id', 'user_id', 'emoji'];
}
