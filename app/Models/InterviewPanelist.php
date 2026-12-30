<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A colleague who takes part in an interview, and what they thought of the candidate. */
class InterviewPanelist extends Model
{
    protected $fillable = ['interview_id', 'user_id', 'rating', 'feedback', 'given_at'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'rating' => 'integer', 'feedback' => 'encrypted', 'given_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function interview(): BelongsTo
    {
        return $this->belongsTo(Interview::class);
    }
}
