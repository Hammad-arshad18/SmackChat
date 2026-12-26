<?php

namespace App\Http\Controllers\Api;

use App\Models\AssistantSetting;
use App\Models\AssistantUsage;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\Assistant\ProviderFailure;
use App\Services\Assistant\Providers;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Turning the assistant on, and whose model answers. For the owner and admins only. It is not one of
 * App\Support\Permissions on purpose: it decides where the company's data goes and what it pays.
 *
 * API keys are tried before they are saved and never leave the API in readable form.
 */
class AssistantSettingsController extends ApiController
{
    public function show(Request $request)
    {
        $this->requireManager($request);

        return $this->payload($this->workspace($request));
    }

    public function update(Request $request, Providers $providers, AuditLogger $audit, AblyPublisher $ably)
    {
        $this->requireManager($request);
        $known = config('smackchat.assistant.providers');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'provider' => ['required', Rule::in(array_keys($known))],
            'model' => ['required', 'string', Rule::in(array_keys($known[$request->input('provider')]['models'] ?? []))],
            'daily_messages' => ['required', 'integer', 'between:1,1000'],
            'api_key' => ['nullable', 'string', 'min:12', 'max:255', 'regex:/^[A-Za-z0-9._-]+$/'],
        ], [
            'model.in' => 'Choose one of the models of this provider.',
            'api_key.regex' => 'That is not an API key. Copy it again, without spaces.',
        ]);

        $workspace = $this->workspace($request);
        $before = AssistantSetting::for($workspace);
        $key = $data['api_key'] ?? $before->key($data['provider']);

        if ($data['enabled'] && ! $key) {
            throw ValidationException::withMessages(['api_key' => 'Enter an API key for '.$known[$data['provider']]['name'].' to turn '.config('smackchat.assistant.name').' on.']);
        }

        // Tried outside the transaction: the provider can take its time.
        $changed = isset($data['api_key']) || ! $before->enabled || $before->provider !== $data['provider'] || $before->model !== $data['model'];
        if ($key && $changed && (isset($data['api_key']) || $data['enabled'])) {
            try {
                $providers->get($data['provider'])->check($key, $data['model']);
            } catch (ProviderFailure $failure) {
                throw ValidationException::withMessages(['api_key' => $failure->getMessage()]);
            }
        }

        $setting = DB::transaction(function () use ($workspace, $data) {
            Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $setting = AssistantSetting::for($workspace);
            $setting->fill(collect($data)->except('api_key')->all());
            if (isset($data['api_key'])) {
                $setting->api_keys = [...$setting->keys(), $data['provider'] => $data['api_key']];
            }
            $setting->save();

            return $setting;
        });

        $facts = ['provider' => $setting->provider, 'model' => $setting->model, 'daily_messages' => $setting->daily_messages];
        $record = fn (string $action, array $about) => $audit->record($action, $workspace, $request->user(), $about, $workspace, $request);
        if (isset($data['api_key'])) {
            $record('assistant.key_changed', ['provider' => $setting->provider]);
        }
        if ($setting->enabled !== $before->enabled) {
            $record($setting->enabled ? 'assistant.enabled' : 'assistant.disabled', $facts);
        } elseif ($facts !== ['provider' => $before->provider, 'model' => $before->model, 'daily_messages' => $before->daily_messages]) {
            $record('assistant.changed', $facts);
        }

        $ably->announce($workspace->id, 'assistant.changed');

        return $this->payload($workspace);
    }

    /** Forgets a key. Without the one it uses the assistant is off. */
    public function destroyKey(Request $request, string $workspace, string $provider, AuditLogger $audit, AblyPublisher $ably)
    {
        $this->requireManager($request);
        abort_unless(array_key_exists($provider, config('smackchat.assistant.providers')), 404);
        $model = $this->workspace($request);

        DB::transaction(function () use ($model, $provider) {
            Workspace::query()->lockForUpdate()->findOrFail($model->id);
            $setting = AssistantSetting::for($model);
            $setting->api_keys = collect($setting->keys())->except($provider)->all();
            $setting->enabled = $setting->enabled && $setting->provider !== $provider;
            $setting->save();
        });

        $audit->record('assistant.key_removed', $model, $request->user(), ['provider' => $provider], $model, $request);
        $ably->announce($model->id, 'assistant.changed');

        return $this->payload($model);
    }

    private function payload(Workspace $workspace)
    {
        $setting = AssistantSetting::for($workspace);
        $keys = $setting->keys();
        $month = AssistantUsage::query()
            ->where('workspace_id', $workspace->id)
            // Opening the page makes a row as well.
            ->where('messages', '>', 0)
            ->where('day', '>=', now()->timezone($workspace->timezone)->startOfMonth()->toDateString())
            ->selectRaw('coalesce(sum(messages), 0) as messages, coalesce(sum(input_tokens), 0) as input_tokens, coalesce(sum(output_tokens), 0) as output_tokens, count(distinct user_id) as people')
            ->first();

        return response()->json([
            'assistant' => [
                'enabled' => $setting->enabled && isset($keys[$setting->provider]),
                'provider' => $setting->provider,
                'model' => $setting->model,
                'daily_messages' => $setting->daily_messages,
                'providers' => collect(config('smackchat.assistant.providers'))->map(fn (array $provider, string $id) => [
                    'id' => $id,
                    'name' => $provider['name'],
                    'company' => $provider['company'],
                    'key_url' => $provider['key_url'],
                    'key' => isset($keys[$id]) ? '••••'.substr($keys[$id], -4) : null,
                    'models' => collect($provider['models'])->map(fn (array $model, string $modelId) => [
                        'id' => $modelId,
                        'name' => $model['name'],
                        'note' => $model['note'],
                    ])->values(),
                ])->values(),
                'this_month' => [
                    'messages' => (int) $month->messages,
                    'people' => (int) $month->people,
                    'tokens' => (int) $month->input_tokens + (int) $month->output_tokens,
                ],
            ],
            // The same as in GET /workspaces/{slug}, for the menu of the person who saved it.
            'status' => $setting->status(),
        ]);
    }
}
