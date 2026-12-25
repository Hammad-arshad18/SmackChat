<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReceivesUploads;
use App\Models\Attachment;
use App\Models\WorkspaceMember;
use App\Services\ChannelAccess;
use App\Support\OpaqueId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AttachmentController extends ApiController
{
    use ReceivesUploads;

    /** Laravel `max` rule for files is kilobytes (20 MB). */
    private const MAX_KILOBYTES = 20480;

    private const EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp',
        'mp4', 'webm', 'mov',
        'pdf', 'txt', 'md', 'csv', 'log',
        'doc', 'docx', 'xls', 'xlsx', 'zip',
    ];

    public function store(Request $request, string $workspace, string $channel, ChannelAccess $access)
    {
        $workspaceModel = $this->workspace($request);
        $channelModel = $access->find($workspaceModel, $channel);
        $access->assertCanView($channelModel, $request->user());

        $this->requireUpload($request);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_KILOBYTES],
        ]);

        $file = $data['file'];
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin');

        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                'file' => 'Images, videos, PDFs, documents, and ZIP files are supported.',
            ]);
        }

        $path = $file->storeAs(
            'attachments/'.$workspaceModel->id.'/'.$channelModel->id,
            Str::uuid()->toString().'.'.$extension,
            'local'
        );

        $dimensions = str_starts_with($file->getMimeType(), 'image/')
            ? @getimagesize($file->getRealPath())
            : null;

        $attachment = Attachment::query()->create([
            'channel_id' => $channelModel->id,
            'user_id' => $request->user()->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 180),
            'extension' => $extension,
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize(),
            'width' => $dimensions[0] ?? null,
            'height' => $dimensions[1] ?? null,
        ]);

        return response()->json(['attachment' => $attachment->present()], 201);
    }

    public function show(Request $request, string $attachment, ChannelAccess $access)
    {
        $id = OpaqueId::decode($attachment);
        abort_unless($id !== null, 404);

        $model = Attachment::query()->with('channel')->find($id);
        abort_unless($model && $model->channel, 404);

        // An attachment only exists for people inside the workspace that owns it.
        // Without this, a member of any other workspace could enumerate files on
        // public channels because `assertCanView` short-circuits for open channels.
        $member = WorkspaceMember::query()
            ->where('workspace_id', $model->channel->workspace_id)
            ->where('user_id', $request->user()->id)
            ->exists();
        abort_unless($member, 404);

        $access->assertCanView($model->channel, $request->user());

        abort_unless(Storage::disk($model->disk)->exists($model->path), 404);

        $inline = $model->kind() !== 'file' || $model->mime_type === 'application/pdf';
        $etag = '"'.sha1($model->id.'|'.$model->path.'|'.$model->updated_at).'"';

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => 'private, max-age=604800, immutable',
            ]);
        }

        return Storage::disk($model->disk)->response(
            $model->path,
            $model->original_name,
            [
                'Content-Type' => $model->mime_type,
                'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.addslashes($model->original_name).'"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, max-age=604800, immutable',
                'ETag' => $etag,
            ]
        );
    }
}
