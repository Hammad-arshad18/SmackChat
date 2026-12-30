<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Someone the company considers hiring: one profile for each person, with an application for each opening. */
class Candidate extends Model
{
    public const SOURCES = ['linkedin', 'indeed', 'referral', 'website', 'agency', 'walk_in', 'internal', 'other'];

    protected $fillable = ['workspace_id', 'name', 'email', 'phone', 'location', 'headline', 'link', 'source', 'notes', 'user_id', 'added_by', 'touched_at'];

    protected function casts(): array
    {
        return ['phone' => 'encrypted', 'notes' => 'encrypted', 'user_id' => 'integer', 'touched_at' => 'datetime'];
    }

    public function applications(): HasMany
    {
        return $this->hasMany(JobApplication::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(CandidateFile::class);
    }

    /**
     * Nobody finds themself here: not the account they were hired into, and not a colleague who applied
     * with the address they sign in with.
     */
    public function scopeNotAbout(Builder $query, User $viewer): Builder
    {
        return $query
            ->where(fn (Builder $other) => $other->whereNull('candidates.user_id')->orWhere('candidates.user_id', '!=', $viewer->id))
            ->where(fn (Builder $other) => $other->whereNull('candidates.email')->orWhere('candidates.email', '!=', strtolower($viewer->email)));
    }

    /** The profiles that are this person's own. */
    public function scopeAbout(Builder $query, User $viewer): Builder
    {
        return $query->where(fn (Builder $own) => $own->where('candidates.user_id', $viewer->id)->orWhere('candidates.email', strtolower($viewer->email)));
    }

    public function isAbout(User $viewer): bool
    {
        return $this->user_id === $viewer->id || ($this->email !== null && $this->email === strtolower($viewer->email));
    }
}
