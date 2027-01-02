<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\FindsMessages;
use App\Http\Controllers\Api\Concerns\ReceivesUploads;
use App\Models\Attachment;
use App\Models\AttachmentUpload;
use App\Models\Channel;
use App\Models\Message;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Services\ChannelAccess;
use App\Services\ChatFiles;
use App\Services\FileStore;
use App\Services\MessageWriter;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Http\Request;

class AttachmentController extends ApiController
{
    use FindsMessages, ReceivesUploads;

    public function __construct(private ChannelAccess $access, private ChatFiles $files) {}

    /** The whole file through this server: the mobile app, and the browser when it cannot reach a bucket itself. */
    public function store(Request $request, string $workspace, string $channel)
    {
        $channelModel = $this->channel($request, $channel);
        $this->requireUpload($request);
        $attachment = $this->files->keep($channelModel, $request->user(), $request->file('file'));

        return response()->json(['attachment' => $attachment->present()], 201);
    }

    /**
     * The files of a message that is being forwarded to this channel. They become uploads of the person
     * who forwards it, and the message they send next takes them along like any others.
     */
    public function copy(Request $request, string $workspace, string $channel)
    {
        $channelModel = $this->channel($request, $channel);
        $data = $request->validate(['message_id' => ['required', 'integer']]);
        $message = Message::query()->findOrFail($data['message_id']);
        $this->guardMessage($request, $message, $this->access);
        abort_if($message->deleted_at !== null, 422, 'That message was deleted.');

        $copies = $this->files->copyFrom($message, $channelModel, $request->user());

        return response()->json(['attachments' => array_map(fn (Attachment $copy) => $copy->present(), $copies)], 201);
    }

    /** A link to upload one file straight to the company's bucket. */
    public function issue(Request $request, string $workspace, string $channel)
    {
        $channelModel = $this->channel($request, $channel);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:0'],
            'sealed' => ['sometimes', 'boolean'],
        ]);

        return response()->json($this->files->issue($channelModel, $request->user(), $data['name'], (int) $data['size'], $request->boolean('sealed')), 201, ['Cache-Control' => 'private, no-store']);
    }

    /** The app says the upload is done. The file is checked before anyone can use it. */
    public function confirm(Request $request, string $workspace, string $channel, string $upload)
    {
        $model = $this->upload($request, $this->channel($request, $channel), $upload);

        return response()->json(['attachment' => $this->files->confirm($model)->present()], 201);
    }

    /** The person removed the file before sending it. Someone who can no longer send here may still take theirs back. */
    public function cancel(Request $request, string $workspace, string $channel, string $upload)
    {
        $channelModel = $this->access->find($this->workspace($request), $channel);
        $this->access->assertCanView($channelModel, $request->user());
        $this->files->cancel($this->upload($request, $channelModel, $upload));

        return response()->json(['ok' => true]);
    }

    /** A link to download the file straight from the company's bucket. */
    public function link(Request $request, string $attachment)
    {
        [$model] = $this->attachment($request, $attachment);

        return response()->json($this->files->downloadLink($model, $request->boolean('sealed')), 200, ['Cache-Control' => 'private, no-store']);
    }

    /** The uploader, or someone who may delete other people's messages. */
    public function destroy(Request $request, string $attachment, MessageWriter $writer, AuditLogger $audit)
    {
        [$model, $member] = $this->attachment($request, $attachment);
        $owns = $model->user_id === $request->user()->id;
        abort_unless($owns || $member->allows(Permissions::CHAT_MODERATE), 403, 'Only the sender or an admin can delete this file.');

        $message = $model->message;
        $this->files->delete($model);

        if (! $owns) {
            $audit->record('attachment.deleted_by_manager', $model->channel->workspace, $request->user(), [
                'author_id' => $model->user_id,
                'message_ref' => $message ? OpaqueId::encode($message->id) : null,
            ], $model, $request);
        }

        return response()->json($message ? $writer->attachmentRemoved($message, $request->user()) : ['ok' => true]);
    }

    public function show(Request $request, string $attachment, FileStore $store)
    {
        [$model] = $this->attachment($request, $attachment);

        $etag = '"'.sha1($model->id.'|'.$model->path.'|'.$model->updated_at).'"';

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => 'private, max-age=604800, immutable',
            ]);
        }

        return $store->response(
            $model->disk,
            $model->path,
            $model->original_name,
            [
                'Content-Type' => $model->mime_type,
                'Content-Disposition' => ($model->opensInBrowser() ? 'inline' : 'attachment').'; filename="'.addslashes($model->original_name).'"',
                'Cache-Control' => 'private, max-age=604800, immutable',
                'ETag' => $etag,
            ]
        );
    }

    /** The channel a file is being added to. */
    private function channel(Request $request, string $slug): Channel
    {
        $channel = $this->access->find($this->workspace($request), $slug);
        $this->access->assertCanView($channel, $request->user());
        $this->access->assertCanPost($channel, $request->user());

        return $channel;
    }

    /** An upload only exists for the person who started it. */
    private function upload(Request $request, Channel $channel, string $token): AttachmentUpload
    {
        $model = AttachmentUpload::query()
            ->where('channel_id', $channel->id)
            ->where('user_id', $request->user()->id)
            ->find(OpaqueId::decode($token));
        abort_unless($model, 404, 'That upload is no longer waiting. Upload the file again.');

        return $model;
    }

    /**
     * An attachment only exists for people inside the workspace that owns it.
     * Without this, a member of any other workspace could enumerate files on
     * public channels because `assertCanView` short-circuits for open channels.
     *
     * @return array{Attachment, WorkspaceMember}
     */
    private function attachment(Request $request, string $token): array
    {
        $id = OpaqueId::decode($token);
        abort_unless($id !== null, 404);

        $model = Attachment::query()->with('channel')->find($id);
        abort_unless($model && $model->channel, 404);

        $member = WorkspaceMember::query()
            ->where('workspace_id', $model->channel->workspace_id)
            ->where('user_id', $request->user()->id)
            ->withAccess()
            ->first();
        abort_unless($member, 404);

        $this->access->assertCanView($model->channel, $request->user());

        return [$model, $member];
    }
}
