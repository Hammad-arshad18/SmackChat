<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\KeepsAvatars;
use App\Http\Controllers\Api\Concerns\ReceivesUploads;
use App\Models\EmployeeDocument;
use App\Models\EmployeeRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\AuditLogger;
use App\Services\FileStore;
use App\Services\Hr\People;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** Employee details, photo and documents, for the people the owner lets handle them. Everyone keeps part of their own. */
class EmployeeController extends ApiController
{
    use KeepsAvatars;
    use ReceivesUploads;

    /** Kilobytes (10 MB). */
    private const MAX_KILOBYTES = 10240;

    /** The work columns of the directory. ID numbers and private details stay on the person's own page. */
    public function index(Request $request)
    {
        $this->requirePermission($request, Permissions::EMPLOYEES_VIEW);
        $workspace = $this->workspace($request);
        $memberIds = WorkspaceMember::query()->where('workspace_id', $workspace->id)->pluck('user_id');
        $records = EmployeeRecord::query()->where('workspace_id', $workspace->id)->get()->keyBy('user_id');
        $documents = $this->membership($request)->allows(Permissions::EMPLOYEES_DOCUMENTS)
            ? EmployeeDocument::query()->where('workspace_id', $workspace->id)->get()->groupBy('user_id')
            : null;

        return response()->json([
            'employees' => $memberIds->map(function (int $id) use ($records, $documents, $memberIds) {
                $record = $records->get($id);

                return [
                    'user_id' => $id,
                    'employee_number' => $record?->employee_number,
                    'department' => $record?->department,
                    'employment_type' => $record?->employment_type,
                    'manager_id' => $memberIds->contains($record?->manager_id) ? $record->manager_id : null,
                    'phone' => $record?->phone,
                    'hired_on' => $record?->hired_on?->toDateString(),
                    'next_expiry' => $this->nextExpiry($record, $documents?->get($id)),
                    'documents' => $documents ? ($documents->get($id)?->count() ?? 0) : null,
                ];
            })->values(),
        ]);
    }

    public function show(Request $request, string $workspace, User $user)
    {
        // Everyone may read their own details. Documents need the permission.
        if ($user->id !== $request->user()->id) {
            $this->requirePermission($request, Permissions::EMPLOYEES_VIEW);
        }

        $this->employee($request, $user);

        return $this->present($request, $user);
    }

    public function update(Request $request, string $workspace, User $user, AuditLogger $audit, AblyPublisher $ably)
    {
        $this->requireEditor($request, $user);
        $this->employee($request, $user);
        $locked = array_diff(EmployeeRecord::FIELDS, $this->editableFields($request, $user));
        abort_if($request->hasAny($locked), 403, 'Only the people who look after employee details can change that.');
        $model = $this->workspace($request);
        $record = $this->record($model, $user);
        $data = $request->validate($this->rules($model, $user, $record), [
            'employee_number.unique' => 'Someone else has that employee number.',
            'manager_id.not_in' => 'Someone cannot be their own manager.',
        ]);

        $account = array_intersect_key($data, array_flip(['name', 'title']));
        $user->fill($account);

        if ($user->isDirty()) {
            $this->requireOwnAccount($request, $user);
        }

        $record->fill(array_diff_key($data, $account));
        // Which fields, never what was in them: the audit log is read by more people than this.
        $changed = [...array_keys($user->getDirty()), ...array_values(array_intersect(EmployeeRecord::FIELDS, array_keys($record->getDirty())))];

        if ($changed !== []) {
            if ($user->isDirty()) {
                $ably->announce($model->id, 'member.changed');
            }
            $user->save();
            $record->save();
            $audit->record('employee.updated', $model, $request->user(), ['member_id' => $user->id, 'fields' => $changed], $user, $request);
        }

        return $this->present($request, $user);
    }

    public function updatePhoto(Request $request, string $workspace, User $user, AuditLogger $audit, AblyPublisher $ably)
    {
        $this->requireEditor($request, $user);
        $this->employee($request, $user);
        $this->requireOwnAccount($request, $user);
        $this->storeAvatar($request, $user, $this->workspace($request));
        $audit->record('employee.photo_changed', $this->workspace($request), $request->user(), ['member_id' => $user->id], $user, $request);
        $ably->announce($this->workspace($request)->id, 'member.changed');

        return $this->present($request, $user);
    }

    public function destroyPhoto(Request $request, string $workspace, User $user, AuditLogger $audit, AblyPublisher $ably)
    {
        $this->requireEditor($request, $user);
        $this->employee($request, $user);
        $this->requireOwnAccount($request, $user);
        $this->clearAvatar($user);
        $audit->record('employee.photo_removed', $this->workspace($request), $request->user(), ['member_id' => $user->id], $user, $request);
        $ably->announce($this->workspace($request)->id, 'member.changed');

        return $this->present($request, $user);
    }

    public function storeDocument(Request $request, string $workspace, User $user, AuditLogger $audit, FileStore $files)
    {
        // Handing in their own is all it is: opening and deleting need the permission.
        $categories = $this->addableCategories($request, $user);
        abort_if($categories === [], 403, 'You can only add your own ID, passport or visa.');
        $this->employee($request, $user);
        $this->requireUpload($request);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_KILOBYTES, 'extensions:'.implode(',', array_keys(EmployeeDocument::TYPES))],
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', Rule::in($categories)],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'file.extensions' => 'Use a PDF, photo, Word or Excel file.',
            'file.max' => 'Documents can be up to 10 MB.',
        ]);

        $model = $this->workspace($request);
        $file = $data['file'];
        $extension = strtolower($file->getClientOriginalExtension());
        $document = new EmployeeDocument([
            'workspace_id' => $model->id,
            'user_id' => $user->id,
            'uploaded_by' => $request->user()->id,
            'name' => $data['name'],
            'category' => $data['category'],
            'expires_on' => $data['expires_on'] ?? null,
            'original_name' => mb_substr($file->getClientOriginalName(), -180),
            'extension' => $extension,
            'size' => $file->getSize(),
        ]);
        $document->disk = $files->diskFor($model);
        $document->path = FileStore::newPath($document->folder(), $extension);
        $files->keep($document->disk, $document->path, $file, $document->mime(), fn () => $document->save());
        $this->recordDocument($request, $audit, 'employee.document_added', $document);

        return response()->json(['document' => $document->present()], 201);
    }

    public function showDocument(Request $request, string $workspace, User $user, EmployeeDocument $document, AuditLogger $audit, FileStore $files)
    {
        $this->ownDocument($request, $user, $document);

        // Not kept by the browser, so it cannot be opened again once access is taken away.
        $response = $files->response($document->disk, $document->path, $document->original_name, [
            'Content-Type' => $document->mime(),
            'Cache-Control' => 'private, no-store',
        ], $document->opensInBrowser() ? 'inline' : 'attachment');

        // Before anything is sent: nobody reads a document without it being written down.
        $this->recordDocument($request, $audit, 'employee.document_opened', $document);

        return $response;
    }

    public function destroyDocument(Request $request, string $workspace, User $user, EmployeeDocument $document, AuditLogger $audit, FileStore $files)
    {
        $this->ownDocument($request, $user, $document);

        // The file first: without its row nobody would know that a passport is still stored.
        // The loop runs again only when it was moved to another bucket at the same moment.
        for ($copy = $document; $copy; $copy = $copy->fresh()) {
            abort_unless($files->erase($copy->disk, $copy->path), 503, 'That document could not be deleted. Try again in a moment.');
            EmployeeDocument::query()->whereKey($copy->id)->where('path', $copy->path)->delete();
        }

        $this->recordDocument($request, $audit, 'employee.document_removed', $document);

        return response()->json(['ok' => true]);
    }

    private function present(Request $request, User $user)
    {
        $workspace = $this->workspace($request);
        $viewer = $this->membership($request);
        $details = $this->record($workspace, $user)->details();

        // Someone who left the workspace is nobody's manager here.
        if ($details['manager_id'] && ! WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $details['manager_id'])->exists()) {
            $details['manager_id'] = null;
        }

        $seesDocuments = $viewer->allows(Permissions::EMPLOYEES_DOCUMENTS);

        return response()->json([
            'employee' => [
                'user_id' => $user->id,
                'name' => $user->name,
                'title' => $user->title,
                'email' => $user->email,
                'avatar_url' => $user->avatarUrl(),
                'avatar_color' => $user->avatar_color,
                ...$details,
            ],
            // Null while they work here.
            'former' => app(People::class)->isMember($workspace, $user->id) ? null : ['left_on' => $this->record($workspace, $user)->left_on?->toDateString()],
            'documents' => $seesDocuments
                ? EmployeeDocument::query()->with('uploader:id,name')->where('workspace_id', $workspace->id)->where('user_id', $user->id)->latest('id')->get()->map->present()
                : [],
            'can' => [
                'edit' => $viewer->allows(Permissions::EMPLOYEES_EDIT),
                // Name, title and photo belong to the account.
                'edit_account' => $this->mayEdit($request, $user) && $this->accountIsOurs($request, $user),
                // Which of the details: all of them, or for their own only some.
                'fields' => $this->editableFields($request, $user),
                'documents' => $seesDocuments,
                // Which kinds of document they may add, also when they cannot see any.
                'add_documents' => $this->addableCategories($request, $user),
            ],
        ]);
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(Workspace $workspace, User $user, EmployeeRecord $record): array
    {
        $text = fn (int $max) => ['sometimes', 'nullable', 'string', 'max:'.$max];

        return [
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'title' => $text(80),
            'employee_number' => [...$text(40), Rule::unique('employee_records', 'employee_number')->where('workspace_id', $workspace->id)->ignore($record->id)],
            'department' => $text(80),
            'employment_type' => ['sometimes', 'nullable', Rule::in(EmployeeRecord::EMPLOYMENT_TYPES)],
            'manager_id' => ['sometimes', 'nullable', 'integer', Rule::notIn([$user->id]), Rule::exists('workspace_members', 'user_id')->where('workspace_id', $workspace->id)],
            'legal_name' => $text(160),
            'gender' => ['sometimes', 'nullable', Rule::in(EmployeeRecord::GENDERS)],
            'marital_status' => ['sometimes', 'nullable', Rule::in(EmployeeRecord::MARITAL_STATUSES)],
            'nationality' => $text(80),
            'phone' => $text(40),
            'personal_email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'address' => $text(500),
            'emergency_name' => $text(120),
            'emergency_relation' => $text(60),
            'emergency_phone' => $text(40),
            'national_id' => $text(60),
            'passport_number' => $text(60),
            'visa_number' => $text(60),
            ...array_fill_keys(EmployeeRecord::DATES, ['sometimes', 'nullable', 'date_format:Y-m-d']),
            'date_of_birth' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before:today'],
        ];
    }

    private function record(Workspace $workspace, User $user): EmployeeRecord
    {
        return EmployeeRecord::query()->firstOrNew(['workspace_id' => $workspace->id, 'user_id' => $user->id]);
    }

    private function employee(Request $request, User $user): void
    {
        $workspace = $this->workspace($request);
        $people = app(People::class);
        // The file of someone who left opens again for whoever may see details, while the company uses offboarding.
        abort_unless($people->isMember($workspace, $user->id) || $people->opensFormer($workspace, $user->id), 404);
    }

    private function ownDocument(Request $request, User $user, EmployeeDocument $document): void
    {
        $this->requirePermission($request, Permissions::EMPLOYEES_DOCUMENTS);
        $this->employee($request, $user);
        abort_unless($document->workspace_id === $this->workspace($request)->id && $document->user_id === $user->id, 404);
    }

    /** Whoever looks after employee details, and everyone for themselves. */
    private function mayEdit(Request $request, User $user): bool
    {
        return $user->id === $request->user()->id || $this->membership($request)->allows(Permissions::EMPLOYEES_EDIT);
    }

    private function requireEditor(Request $request, User $user): void
    {
        abort_unless($this->mayEdit($request, $user), 403, 'You can only change your own details.');
    }

    /** @return list<string> */
    private function editableFields(Request $request, User $user): array
    {
        return match (true) {
            $this->membership($request)->allows(Permissions::EMPLOYEES_EDIT) => EmployeeRecord::FIELDS,
            $this->mayEdit($request, $user) => EmployeeRecord::OWN_FIELDS,
            default => [],
        };
    }

    /** @return list<string> */
    private function addableCategories(Request $request, User $user): array
    {
        return match (true) {
            $this->membership($request)->allows(Permissions::EMPLOYEES_DOCUMENTS) => EmployeeDocument::CATEGORIES,
            $user->id === $request->user()->id => EmployeeDocument::OWN_CATEGORIES,
            default => [],
        };
    }

    /** One account serves every workspace, so no single one may rename someone who is also in another. */
    private function accountIsOurs(Request $request, User $user): bool
    {
        return $user->id === $request->user()->id
            || ($user->allWorkspaces()->count() === 1 && app(People::class)->isMember($this->workspace($request), $user->id));
    }

    private function requireOwnAccount(Request $request, User $user): void
    {
        abort_unless($this->accountIsOurs($request, $user), 403, 'This person is also in another workspace, or has left, so only they can change their name, title, and photo.');
    }

    private function recordDocument(Request $request, AuditLogger $audit, string $action, EmployeeDocument $document): void
    {
        $audit->record($action, $this->workspace($request), $request->user(), [
            'member_id' => $document->user_id,
            'document' => $document->name,
            'category' => $document->category,
        ], $document, $request);
    }

    /** @return array{label: string, date: string}|null */
    private function nextExpiry(?EmployeeRecord $record, ?Collection $documents): ?array
    {
        return collect(EmployeeRecord::EXPIRIES)
            ->map(fn (string $label, string $field) => ['label' => $label, 'date' => $record?->{$field}?->toDateString()])
            ->values()
            ->concat(($documents ?? collect())->map(fn (EmployeeDocument $document) => ['label' => $document->name, 'date' => $document->expires_on?->toDateString()]))
            ->filter(fn (array $expiry) => $expiry['date'] !== null)
            ->sortBy('date')
            ->first();
    }
}
