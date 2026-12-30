<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What happened to an application, in order. Rows are added and never changed. */
class JobApplicationEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['job_application_id', 'type', 'stage', 'note', 'user_id', 'actor_name'];

    protected function casts(): array
    {
        return ['note' => 'encrypted'];
    }
}
