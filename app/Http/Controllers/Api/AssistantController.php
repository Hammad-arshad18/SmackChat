<?php

namespace App\Http\Controllers\Api;

use App\Models\AssistantAction;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\AssistantSetting;
use App\Models\AssistantUsage;
use App\Services\Assistant\AnswerStopped;
use App\Services\Assistant\AnswerWriter;
use App\Services\Assistant\Asker;
use App\Services\AuditLogger;
use App\Support\OpaqueId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** The Assistant page. Every conversation, answer and suggestion belongs to one person, whoever else asks. */
class AssistantController extends ApiController
{
    public function index(Request $request)
    {
        $setting = $this->setting($request);

        return response()->json([
            'conversations' => $this->mine($request)->latest('updated_at')->latest('id')->limit(100)->get()->map->present(),
            'left_today' => max(0, $setting->daily_messages - $this->usage($request)->messages),
        ]);
    }

    public function show(Request $request, string $workspace, string $conversation)
    {
        $this->setting($request);
        $found = $this->conversation($request, $conversation);

        return response()->json([
            'conversation' => $found->present(),
            'messages' => $found->messages()->with('actions')->get()->map->present(),
        ]);
    }

    public function destroy(Request $request, string $workspace, string $conversation)
    {
        // Also while the assistant is off: it is theirs to delete.
        $this->conversation($request, $conversation)->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Asks something. The answer comes as lines of JSON while it is written: `start`, then `text`,
     * `step` and `action`, then `done` or `error`. A `ping` means nothing.
     */
    public function store(Request $request, AnswerWriter $writer)
    {
        $setting = $this->setting($request);
        $data = $request->validate([
            'text' => ['required', 'string', 'max:8000'],
            'conversation' => ['nullable', 'string', 'max:100'],
        ]);
        $workspace = $this->workspace($request);
        $user = $request->user();
        $conversation = empty($data['conversation']) ? null : $this->conversation($request, $data['conversation']);

        // One at a time for each person. It lets go by itself should the server stop halfway.
        $lock = Cache::lock("assistant:{$workspace->id}:{$user->id}", config('smackchat.assistant.max_seconds') + 45);
        abort_unless($lock->get(), 409, config('smackchat.assistant.name').' is still answering your last question.');

        $usage = $this->usage($request);
        $counted = AssistantUsage::query()->whereKey($usage->id)->where('messages', '<', $setting->daily_messages)->increment('messages');
        if (! $counted) {
            $lock->release();
            abort(429, "You have used your {$setting->daily_messages} messages for today. You can go on tomorrow.");
        }

        $conversation ??= AssistantConversation::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'title' => Str::limit((string) Str::of($data['text'])->squish(), 60, '…'),
        ]);
        $question = $conversation->messages()->create(['role' => AssistantMessage::PERSON, 'status' => AssistantMessage::DONE, 'body' => $data['text']]);
        $answer = $conversation->messages()->create(['role' => AssistantMessage::ASSISTANT, 'status' => AssistantMessage::WRITING, 'body' => '', 'model' => $setting->model]);
        $conversation->touch();
        $asker = new Asker($user, $workspace, $this->membership($request), $request->ip());
        $left = max(0, $setting->daily_messages - $usage->messages - 1);

        return response()->stream(function () use ($writer, $asker, $setting, $conversation, $question, $answer, $usage, $lock, $left) {
            // Closing the page must not end this halfway: what was written is saved first.
            ignore_user_abort(true);
            set_time_limit(config('smackchat.assistant.max_seconds') + 60);

            $emit = function (array $event) {
                echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
                if (connection_aborted()) {
                    throw new AnswerStopped;
                }
            };

            try {
                $emit([
                    'type' => 'start',
                    'conversation' => $conversation->present(),
                    'question' => $question->present(),
                    'answer' => $answer->id,
                    'left_today' => $left,
                ]);
                $writer->write($asker, $setting, $conversation, $answer, $usage, $emit);
            } catch (AnswerStopped) {
                AssistantMessage::query()->whereKey($answer->id)->where('status', AssistantMessage::WRITING)->update(['status' => AssistantMessage::STOPPED]);
            } finally {
                $lock->release();
            }
        }, 200, [
            'Content-Type' => 'application/x-ndjson; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, no-transform',
            // Asks a web server in front to pass each line on at once.
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** Takes the suggestion, once. The app that gets a 200 is the one that carries it out. */
    public function confirm(Request $request, string $workspace, string $action, AuditLogger $audit)
    {
        $this->setting($request);
        $found = $this->action($request, $action);
        $taken = AssistantAction::query()
            ->whereKey($found->id)
            ->where('status', AssistantAction::PENDING)
            ->where('expires_at', '>', now())
            ->update(['status' => AssistantAction::CONFIRMED]);
        abort_unless($taken, 409, 'This suggestion was already used or is out of date. Ask again.');

        // What it was about stays between the person and the assistant.
        $audit->record('assistant.action_confirmed', $this->workspace($request), $request->user(), ['type' => $found->type], $found, $request);

        return response()->json(['action' => $found->fresh()->present()]);
    }

    public function cancel(Request $request, string $workspace, string $action)
    {
        $found = $this->action($request, $action);
        AssistantAction::query()->whereKey($found->id)->where('status', AssistantAction::PENDING)->update(['status' => AssistantAction::CANCELLED]);

        return response()->json(['action' => $found->fresh()->present()]);
    }

    /** How it went, from the app that carried it out. Only for the card and the next answer: nothing depends on it. */
    public function result(Request $request, string $workspace, string $action)
    {
        $data = $request->validate([
            'ok' => ['required', 'boolean'],
            'message' => ['nullable', 'string', 'max:300'],
        ]);
        $found = $this->action($request, $action);
        abort_unless($found->status === AssistantAction::CONFIRMED, 409, 'This suggestion was not confirmed.');
        $found->update(['status' => $data['ok'] ? AssistantAction::DONE : AssistantAction::FAILED, 'result' => $data['message'] ?? null]);

        return response()->json(['action' => $found->present()]);
    }

    private function setting(Request $request): AssistantSetting
    {
        $setting = AssistantSetting::for($this->workspace($request));
        abort_unless($setting->works(), 403, config('smackchat.assistant.name').' is turned off in this workspace.');

        return $setting;
    }

    private function mine(Request $request)
    {
        return AssistantConversation::query()
            ->where('workspace_id', $this->workspace($request)->id)
            ->where('user_id', $request->user()->id);
    }

    private function conversation(Request $request, string $ref): AssistantConversation
    {
        return $this->mine($request)->findOrFail(OpaqueId::decode($ref) ?? 0);
    }

    private function action(Request $request, string $ref): AssistantAction
    {
        return AssistantAction::query()
            ->whereHas('message', fn ($message) => $message->whereIn('assistant_conversation_id', $this->mine($request)->select('id')))
            ->findOrFail(OpaqueId::decode($ref) ?? 0);
    }

    private function usage(Request $request): AssistantUsage
    {
        $workspace = $this->workspace($request);

        return AssistantUsage::query()->createOrFirst([
            'workspace_id' => $workspace->id,
            'user_id' => $request->user()->id,
            'day' => now()->timezone($workspace->timezone)->toDateString(),
        ])->refresh();
    }
}
