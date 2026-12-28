<?php

namespace App\Http\Controllers\Api;

use App\Models\Notice;
use App\Services\Notices;
use Illuminate\Http\Request;

/** The bell. Always one's own. */
class NoticeController extends ApiController
{
    public function index(Request $request, Notices $notices)
    {
        return response()->json([
            'notices' => $this->mine($request)->orderByDesc('id')->limit(Notices::SHOWN)->get()->map(fn (Notice $notice) => $notice->present()),
            ...$notices->status($this->workspace($request), $request->user()->id),
        ]);
    }

    /** Those that were looked at, or all of them. */
    public function read(Request $request, Notices $notices)
    {
        $data = $request->validate(['ids' => ['sometimes', 'array', 'max:100'], 'ids.*' => ['integer']]);
        $this->mine($request)->whereNull('read_at')->when(isset($data['ids']), fn ($query) => $query->whereKey($data['ids']))->update(['read_at' => now()]);

        return response()->json($notices->status($this->workspace($request), $request->user()->id));
    }

    private function mine(Request $request)
    {
        return Notice::query()->where('workspace_id', $this->workspace($request)->id)->where('user_id', $request->user()->id);
    }
}
