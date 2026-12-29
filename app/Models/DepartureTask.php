<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One thing to do before someone leaves. */
class DepartureTask extends Model
{
    public $timestamps = false;

    protected $fillable = ['title', 'done_at', 'done_by', 'done_name'];

    protected function casts(): array
    {
        return ['done_at' => 'datetime'];
    }
}
