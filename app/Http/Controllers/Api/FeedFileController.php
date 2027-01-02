<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesFeed;
use App\Http\Controllers\Api\Concerns\ReceivesUploads;
use App\Models\FeedFile;
use App\Models\FeedUpload;
use App\Services\Feed\Feed;
use App\Services\Feed\FeedFiles;
use App\Services\Feed\FeedPresenter;
use App\Support\OpaqueId;
use Illuminate\Http\Request;

/**
 * The pictures and documents of the feed. A file is uploaded first, by someone who may post, and
 * posted afterwards. The answers say `attachment`, as chat's do, so the apps upload both the same way.
 */
class FeedFileController extends ApiController
{
    use HandlesFeed, ReceivesUploads;

    public function __construct(private FeedFiles $files, private FeedPresenter $presenter) {}

    /** The whole file through this server: when the browser cannot reach the company's bucket itself. */
    public function store(Request $request)
    {
        $this->requirePoster($request);
        $this->requireUpload($request);

        return $this->made($this->files->keep($this->workspace($request), $request->user(), $request->file('file')));
    }

    /** A link to upload one file straight to the company's bucket. */
    public function issue(Request $request)
    {
        $this->requirePoster($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:0'],
            'sealed' => ['sometimes', 'boolean'],
        ]);

        return response()->json($this->files->issue($this->workspace($request), $request->user(), $data['name'], (int) $data['size'], $request->boolean('sealed')), 201, ['Cache-Control' => 'private, no-store']);
    }

    /** The app says the upload is done. The file is checked before anyone can post it. */
    public function confirm(Request $request, string $workspace, string $upload)
    {
        $this->requirePoster($request);

        return $this->made($this->files->confirm($this->upload($request, $upload)));
    }

    /** The person removed the file before posting. Someone who can no longer post may still take theirs back. */
    public function cancel(Request $request, string $workspace, string $upload)
    {
        $this->feed($request);
        $this->files->cancel($this->upload($request, $upload));

        return response()->json(['ok' => true]);
    }

    /** The small copy of a picture, from the app that uploaded it, before it is posted. */
    public function thumb(Request $request, string $workspace, string $file)
    {
        $this->requirePoster($request);
        $this->requireUpload($request);

        return $this->made($this->files->thumb($this->workspace($request), $this->unsent($request, $file), $request->file('file')));
    }

    /** Takes back a file that was not posted. One that was is deleted with its post. */
    public function destroy(Request $request, string $workspace, string $file)
    {
        $this->feed($request);
        $this->files->takeBack($this->unsent($request, $file));

        return response()->json(['ok' => true]);
    }

    public function show(Request $request, string $workspace, string $file)
    {
        return $this->files->response($request, $this->file($request, $file), $request->query('size') === 'thumb');
    }

    /** A link to load the file straight from the company's bucket; `url` is null when it has to come from here. */
    public function link(Request $request, string $workspace, string $file)
    {
        return response()->json($this->files->link($this->file($request, $file), $request->query('size') === 'thumb', $request->boolean('sealed')), 200, ['Cache-Control' => 'private, no-store']);
    }

    private function made(FeedFile $file)
    {
        return response()->json(['attachment' => $this->presenter->file($file)], 201);
    }

    /** A posted file is for everyone here. One that was not posted yet, or whose post waits for its time, is only there for whoever uploaded it. */
    private function file(Request $request, string $ref): FeedFile
    {
        $this->feed($request);
        $model = FeedFile::query()->with('post')->where('workspace_id', $this->workspace($request)->id)->find(OpaqueId::decode($ref) ?? 0);
        $post = $model?->post;
        $shown = $post && $post->publish_at === null ? $post->deleted_at === null : ($post?->deleted_at === null && $model?->user_id === $request->user()->id);
        abort_unless($model && $shown, 404);

        return $model;
    }

    private function mine(Request $request, string $ref): FeedFile
    {
        return FeedFile::query()
            ->where('workspace_id', $this->workspace($request)->id)
            ->where('user_id', $request->user()->id)
            ->find(OpaqueId::decode($ref) ?? 0) ?? abort(404);
    }

    private function unsent(Request $request, string $ref): FeedFile
    {
        $model = $this->mine($request, $ref);
        abort_if($model->feed_post_id !== null, 409, 'That file was already posted.');

        return $model;
    }

    /** An upload only exists for the person who started it. */
    private function upload(Request $request, string $ref): FeedUpload
    {
        return FeedUpload::query()
            ->where('workspace_id', $this->workspace($request)->id)
            ->where('user_id', $request->user()->id)
            ->find(OpaqueId::decode($ref) ?? 0) ?? abort(404, 'That upload is no longer waiting. Upload the file again.');
    }
}
