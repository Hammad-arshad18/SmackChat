<?php

namespace App\Http\Controllers\Api;

use App\Services\Approvals;
use Illuminate\Http\Request;

/** The Approvals page: every kind of request in one list. Each is decided through its own address. */
class ApprovalController extends ApiController
{
    public function index(Request $request, Approvals $approvals)
    {
        $list = $request->validate(['show' => ['nullable', 'in:waiting,decided']])['show'] ?? 'waiting';

        return response()->json([
            'items' => $list === 'decided'
                ? $approvals->decided($this->workspace($request), $this->membership($request), $request->user())
                : $approvals->waiting($this->workspace($request), $this->membership($request), $request->user()),
        ]);
    }
}
