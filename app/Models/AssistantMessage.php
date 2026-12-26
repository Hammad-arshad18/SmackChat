<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssistantMessage extends Model
{
    public const PERSON = 'user';

    public const ASSISTANT = 'assistant';

    /** The answer is being written, or the server stopped before it was finished. */
    public const WRITING = 'writing';

    public const DONE = 'done';

    /** The person pressed Stop or closed the page. What was written until then is kept. */
    public const STOPPED = 'stopped';

    public const FAILED = 'failed';

    protected $fillable = ['assistant_conversation_id', 'role', 'status', 'body', 'steps', 'model'];

    protected function casts(): array
    {
        return [
            'body' => 'encrypted',
            'steps' => 'encrypted:array',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'assistant_conversation_id');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(AssistantAction::class)->orderBy('id');
    }

    /** The server stopped in the middle of it. Nobody is going to finish it. */
    private function isAbandoned(): bool
    {
        return $this->status === self::WRITING && $this->created_at?->lt(now()->subSeconds(config('smackchat.assistant.max_seconds') + 60));
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'status' => $this->isAbandoned() ? self::FAILED : $this->status,
            'text' => $this->body,
            'steps' => $this->steps ?? [],
            'actions' => $this->actions->map->present()->all(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
