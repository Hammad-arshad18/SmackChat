<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobApplication;
use App\Models\Workspace;
use App\Services\Recruitment\Offers;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The page behind the buttons of an offer email. Whoever opens it has no account: the link is what says who
 * they are. So it shows no more than the email did, without the amount, and a link that does not answer any
 * more says the same whatever the reason.
 */
class OfferAnswerController extends Controller
{
    public function __construct(private Offers $offers) {}

    public function show(string $token)
    {
        [$workspace, $application] = $this->offer($token);

        return response()->json(['offer' => [
            'company' => $workspace->name,
            'title' => $application->offer_title ?: $application->opening->title,
            'start_on' => $application->offer_start_on?->toDateString(),
            'answer_by' => $application->offer_answer_by?->toDateString(),
        ]], 200, ['Cache-Control' => 'no-store, private']);
    }

    /** Only this answers, never opening the page: mail programs open links to look at them. */
    public function store(Request $request, string $token)
    {
        $this->offer($token);
        $data = $request->validate(['answer' => ['required', Rule::in(['accept', 'decline'])]]);
        $this->offers->answer($token, $data['answer'] === 'accept');

        return response()->json(['answer' => $data['answer']]);
    }

    /** @return array{0: Workspace, 1: JobApplication} */
    private function offer(string $token): array
    {
        $application = $this->offers->behind($token);
        abort_unless($application, 404, 'This link no longer answers an offer.');
        $workspace = Workspace::query()->findOrFail($application->workspace_id);
        abort_if($this->offers->late($workspace, $application), 410, 'The time to answer this offer is over.');

        return [$workspace, $application];
    }
}
