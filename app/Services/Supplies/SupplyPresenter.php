<?php

namespace App\Services\Supplies;

use App\Models\SupplyRequest;
use App\Models\SupplyRequestItem;
use App\Models\SupplySetting;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\AmountInWords;
use App\Support\OpaqueId;

/** What the pages get of a supplies request. */
class SupplyPresenter
{
    public function __construct(private SupplyRequests $requests) {}

    /** @return array<string, mixed> one line of a list; `items` has to be loaded */
    public function row(SupplyRequest $request): array
    {
        return [
            'ref' => OpaqueId::encode($request->id),
            'number' => $request->number,
            'status' => $request->status,
            'requested_by' => $request->requester_name,
            'department' => $request->department,
            'requested_on' => $request->requested_on->toDateString(),
            'items' => $request->items->map(fn (SupplyRequestItem $item) => ['id' => $item->id, 'name' => $item->name, 'quantity' => $item->quantity, 'urgency' => $item->urgency, 'remarks' => $item->remarks]),
        ];
    }

    /** @return array<string, mixed> */
    public function full(Workspace $workspace, SupplySetting $settings, WorkspaceMember $member, SupplyRequest $request): array
    {
        $decided = $request->decided_at === null ? null : [
            'approved' => $request->approval_code !== null,
            'by' => $request->decider_name,
            'title' => $request->decider_title,
            'at' => $request->decided_at->toIso8601String(),
            'note' => $request->decision_note,
            'code' => $request->approval_code,
        ];

        return [
            ...$this->row($request),
            'employee_number' => $request->employee_number,
            'mine' => $request->user_id === (int) $member->user_id,
            // Who is asked, while nobody has decided.
            'approver' => $request->status === SupplyRequest::PENDING ? User::query()->whereKey($this->requests->approverId($workspace, $settings, $request->user_id))->value('name') : null,
            'decision' => $decided,
            'cashier' => $settings->cashier || $request->amount !== null,
            'money' => $request->amount === null ? null : [
                'by' => $request->cashier_name,
                'at' => $request->released_at?->toIso8601String(),
                'amount' => $request->amount,
                'currency' => $request->currency,
                'words' => AmountInWords::write($request->amount, $request->currency),
            ],
            'issued' => $request->issued_at ? ['by' => $request->issuer_name, 'at' => $request->issued_at->toIso8601String()] : null,
            'received' => $request->received_at ? ['by' => $request->receiver_name, 'at' => $request->received_at->toIso8601String()] : null,
            'cancelled_at' => $request->cancelled_at?->toIso8601String(),
            'currency' => $settings->currency,
            'can' => [
                'decide' => $this->requests->canDecide($workspace, $settings, $member, $request),
                'cancel' => $this->requests->canCancel($workspace, $settings, $member, $request),
                'release' => $this->requests->canRelease($settings, $member, $request),
                'correct' => $this->requests->canCorrect($member, $request),
                'issue' => $this->requests->canIssue($member, $request),
                'receive' => $this->requests->canReceive($workspace, $member, $request),
            ],
        ];
    }
}
