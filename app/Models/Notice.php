<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Something one person was told: a request to decide on, an answer to theirs. */
class Notice extends Model
{
    protected $fillable = ['workspace_id', 'user_id', 'type', 'body', 'url', 'tag', 'read_at'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'read_at' => 'datetime'];
    }

    /** @return array<string, mixed> for the bell and for the live event */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'body' => $this->body,
            'url' => $this->url,
            'tag' => $this->tag,
            'read' => $this->read_at !== null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
