<?php

namespace App\Models;

use App\Support\OpaqueId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One person's conversation with the assistant. Always look it up together with that person. */
class AssistantConversation extends Model
{
    protected $fillable = ['workspace_id', 'user_id', 'title'];

    protected function casts(): array
    {
        return ['title' => 'encrypted'];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AssistantMessage::class)->orderBy('id');
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'ref' => OpaqueId::encode($this->id),
            'title' => $this->title,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
