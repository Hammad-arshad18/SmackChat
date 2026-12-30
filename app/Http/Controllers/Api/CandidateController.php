<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesRecruitment;
use App\Http\Controllers\Api\Concerns\ReceivesUploads;
use App\Models\Candidate;
use App\Models\CandidateFile;
use App\Services\AuditLogger;
use App\Services\FileStore;
use App\Services\Recruitment\Applications;
use App\Services\Recruitment\Recruitment;
use App\Services\Recruitment\RecruitmentPresenter;
use App\Support\CvText;
use App\Support\OpaqueId;
use App\Support\Permissions;
use App\Support\UploadRules;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The company's pool of candidates, and their CVs. */
class CandidateController extends ApiController
{
    use HandlesRecruitment, ReceivesUploads;

    private const PER_PAGE = 25;

    private const MAX_KILOBYTES = 10240;

    private const FILES_EACH = 10;

    public function __construct(private Recruitment $recruitment, private Applications $applications, private RecruitmentPresenter $presenter) {}

    public function index(Request $request)
    {
        $this->allowed($request, Permissions::RECRUITMENT_VIEW);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'source' => ['nullable', Rule::in(Candidate::SOURCES)],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $page = $this->candidates($request)->with(['applications.opening', 'files'])
            ->when($data['q'] ?? null, fn ($query, string $words) => $this->contains($query, ['name', 'email', 'headline', 'location'], $words))
            ->when($data['source'] ?? null, fn ($query, string $source) => $query->where('source', $source))
            ->orderByDesc('id')->paginate(self::PER_PAGE);

        return response()->json([
            'candidates' => collect($page->items())->map($this->presenter->candidate(...)),
            'total' => $page->total(),
            'per_page' => self::PER_PAGE,
            'can' => ['add' => $this->membership($request)->allows(Permissions::RECRUITMENT_MANAGE)],
        ]);
    }

    /** A new candidate, or the one with that email, and their application for an opening when one is named. */
    public function store(Request $request)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $data = $request->validate([...$this->rules(true), 'opening' => ['nullable', 'string']]);
        $opening = isset($data['opening']) ? $this->opening($request, $data['opening']) : null;
        unset($data['opening']);
        // Before anyone is added: a candidate for an opening that takes none would be left in the pool with an error.
        abort_if($opening && ! $opening->takesCandidates(), 409, 'This opening is closed or filled. Open it again to add candidates.');
        [$candidate, $new] = $this->recruitment->addCandidate($this->workspace($request), $request->user(), $data);
        // Someone who is considered for it already stays as they are: adding them again, with a newer CV, is no mistake.
        if ($opening && ! $candidate->applications()->where('job_opening_id', $opening->id)->exists()) {
            $this->applications->add($this->workspace($request), $opening, $candidate, $request->user(), $data['source'] ?? null);
        }

        return $this->present($request, $candidate, $new ? 201 : 200, ['known' => ! $new]);
    }

    public function show(Request $request, string $workspace, string $candidate)
    {
        $this->allowed($request, Permissions::RECRUITMENT_VIEW);

        return $this->present($request, $this->candidate($request, $candidate));
    }

    public function update(Request $request, string $workspace, string $candidate)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->candidate($request, $candidate);

        return $this->present($request, $this->recruitment->editCandidate($this->workspace($request), $row, $request->user(), $request->validate($this->rules(false))));
    }

    public function destroy(Request $request, string $workspace, string $candidate)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $this->recruitment->deleteCandidate($this->workspace($request), $this->candidate($request, $candidate), $request->user());

        return response()->json(['ok' => true]);
    }

    public function storeFile(Request $request, string $workspace, string $candidate, FileStore $store)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->candidate($request, $candidate);
        $this->requireUpload($request);
        $data = $request->validate([
            'file' => ['file', 'max:'.self::MAX_KILOBYTES],
            'kind' => ['nullable', Rule::in([CandidateFile::CV, CandidateFile::OTHER])],
            // What the browser read in a PDF or a picture. A Word file is read here.
            'text' => ['nullable', 'string', 'max:'.CandidateFile::TEXT_MOST],
        ], ['file.max' => 'A file can be up to 10 MB.']);
        /** @var UploadedFile $upload */
        $upload = $request->file('file');
        $extension = strtolower($upload->getClientOriginalExtension());
        $head = (string) file_get_contents($upload->getRealPath(), length: UploadRules::HEAD_BYTES);
        if (! isset(CandidateFile::TYPES[$extension]) || ! UploadRules::matches($extension, $head)) {
            throw ValidationException::withMessages(['file' => 'Use a PDF, a Word file or a picture.']);
        }
        if ($row->files()->count() >= self::FILES_EACH) {
            throw ValidationException::withMessages(['file' => 'A candidate can have '.self::FILES_EACH.' files. Delete one first.']);
        }
        // Only what was sent as the CV is one: interviewers open it, the AI reads it, and it goes into the record of whoever is hired.
        $file = new CandidateFile([
            'workspace_id' => $row->workspace_id, 'candidate_id' => $row->id, 'uploaded_by' => $request->user()->id, 'kind' => $data['kind'] ?? CandidateFile::OTHER,
            'disk' => $store->diskFor($this->workspace($request)), 'original_name' => mb_substr($upload->getClientOriginalName(), -180), 'extension' => $extension, 'size' => $upload->getSize(),
            'text' => CvText::clean($extension === 'docx' ? CvText::ofWord($upload->getRealPath()) : ($data['text'] ?? null)),
        ]);
        $file->path = FileStore::newPath($file->folder(), $extension);
        $store->keep($file->disk, $file->path, $upload, $file->mime(), fn () => $file->save());
        $this->recruitment->touched($row);
        $this->recruitment->done($this->workspace($request), 'recruitment.file_added', $request->user(), $row);

        return $this->present($request, $row, 201);
    }

    /** A recruiter opens any file. An interviewer opens the CV of someone they interview. */
    public function file(Request $request, string $workspace, string $candidate, string $file, FileStore $store, AuditLogger $audit)
    {
        $this->on($request);
        $row = $this->candidate($request, $candidate);
        $found = $row->files()->findOrFail(OpaqueId::decode($file) ?? 0);
        abort_unless($this->recruitment->sees($this->membership($request))
            || ($found->kind === CandidateFile::CV && $this->recruitment->interviewsCandidate($this->workspace($request), $request->user(), $row)), 404);
        // An offer letter says what someone will earn. Without access to amounts it is not there.
        abort_if($found->kind === CandidateFile::OFFER && ! $this->membership($request)->allows(Permissions::RECRUITMENT_OFFERS), 404);

        $response = $store->response($found->disk, $found->path, $found->original_name, ['Content-Type' => $found->mime(), 'Cache-Control' => 'private, no-store'], $found->opensInBrowser() ? 'inline' : 'attachment');
        $audit->record('recruitment.file_opened', $this->workspace($request), $request->user(), [], $found, $request);

        return $response;
    }

    public function destroyFile(Request $request, string $workspace, string $candidate, string $file, FileStore $store)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->candidate($request, $candidate);
        $found = $row->files()->findOrFail(OpaqueId::decode($file) ?? 0);
        abort_if($found->kind === CandidateFile::OFFER && ! $this->membership($request)->allows(Permissions::RECRUITMENT_OFFERS), 404);
        // The file first. Again only when it was moved to another bucket at the same moment.
        for ($copy = $found; $copy; $copy = $copy->fresh()) {
            abort_unless($store->erase($copy->disk, $copy->path), 503, 'That file could not be deleted. Try again in a moment.');
            CandidateFile::query()->whereKey($copy->id)->where('path', $copy->path)->delete();
        }
        $this->recruitment->done($this->workspace($request), 'recruitment.file_deleted', $request->user(), $row);

        return $this->present($request, $row);
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $new): array
    {
        return [
            'name' => [$new ? 'required' : 'sometimes', 'string', 'max:120'],
            'email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'location' => ['sometimes', 'nullable', 'string', 'max:120'],
            'headline' => ['sometimes', 'nullable', 'string', 'max:160'],
            'link' => ['sometimes', 'nullable', 'url:http,https', 'max:300'],
            'source' => ['sometimes', 'nullable', Rule::in(Candidate::SOURCES)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:4000'],
        ];
    }

    /** @param  array<string, mixed>  $also */
    private function present(Request $request, Candidate $candidate, int $status = 200, array $also = [])
    {
        $candidate = $candidate->fresh(['files', 'applications.opening']);

        return response()->json([...$also, 'candidate' => $this->presenter->candidateFull($this->workspace($request), $this->membership($request), $candidate)], $status);
    }
}
