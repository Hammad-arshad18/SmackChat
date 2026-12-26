<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A stored file no record points at any more. With `now_path` it is the original of a file that
 * was moved, kept until someone deletes the old copies or the file itself. Without it the file is
 * gone and this one is only waiting to be deleted.
 */
class StaleFile extends Model
{
    protected $fillable = [
        'workspace_id',
        'disk',
        'path',
        'now_disk',
        'now_path',
    ];
}
