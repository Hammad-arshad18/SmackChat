<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A company's AI assistant. Its API keys are secrets: they never leave the server in readable form. */
class AssistantSetting extends Model
{
    protected $fillable = [
        'workspace_id',
        'enabled',
        'provider',
        'model',
        'daily_messages',
        'api_keys',
    ];

    protected $hidden = [
        'api_keys',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'daily_messages' => 'integer',
            'api_keys' => 'encrypted:array',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** What a company has before anyone saved anything: off. */
    public static function for(Workspace $workspace): self
    {
        $provider = array_key_first(config('smackchat.assistant.providers'));

        return self::query()->where('workspace_id', $workspace->id)->first() ?? new self([
            'workspace_id' => $workspace->id,
            'enabled' => false,
            'provider' => $provider,
            'model' => array_key_first(config("smackchat.assistant.providers.{$provider}.models")),
            'daily_messages' => config('smackchat.assistant.daily_messages'),
        ]);
    }

    /** @return array<string, string> */
    public function keys(): array
    {
        try {
            return $this->api_keys ?? [];
        } catch (DecryptException) {
            // APP_KEY changed. The keys have to be entered again.
            return [];
        }
    }

    public function key(?string $provider = null): ?string
    {
        return $this->keys()[$provider ?? $this->provider] ?? null;
    }

    /** On, with a key, and a model SmackChat still offers. */
    public function works(): bool
    {
        return $this->enabled && $this->key() !== null && $this->modelInfo() !== null;
    }

    /** @return array<string, mixed>|null */
    public function modelInfo(): ?array
    {
        return config("smackchat.assistant.providers.{$this->provider}.models")[$this->model] ?? null;
    }

    /**
     * What everyone in the company may know.
     *
     * @return array{enabled: bool, provider: string|null, model: string|null, company: string|null}
     */
    public function status(): array
    {
        $on = $this->works();

        return [
            'enabled' => $on,
            'provider' => $on ? config("smackchat.assistant.providers.{$this->provider}.name") : null,
            'company' => $on ? config("smackchat.assistant.providers.{$this->provider}.company") : null,
            'model' => $on ? $this->modelInfo()['name'] : null,
        ];
    }
}
