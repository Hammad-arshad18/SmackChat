<?php

namespace App\Models;

use App\Support\OpaqueId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A candidate's CV, or another paper they sent. FileStore keeps it. */
class CandidateFile extends Model
{
    public const CV = 'cv';

    public const OTHER = 'other';

    /** The offer letter of one application. It says what someone will earn, so it is for people who see offer amounts. */
    public const OFFER = 'offer';

    /** What may be uploaded, and the type it is served as. */
    public const TYPES = [
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];

    /** As much of a CV as is kept as text: more than any CV says about a person's work. */
    public const TEXT_MOST = 60000;

    protected $fillable = ['workspace_id', 'candidate_id', 'job_application_id', 'uploaded_by', 'kind', 'disk', 'path', 'original_name', 'extension', 'size', 'text'];

    protected $hidden = ['disk', 'path', 'text'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'text' => 'encrypted'];
    }

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    public function mime(): string
    {
        return self::TYPES[$this->extension] ?? 'application/octet-stream';
    }

    public function folder(): string
    {
        return 'candidates/'.$this->workspace_id.'/'.$this->candidate_id;
    }

    public function opensInBrowser(): bool
    {
        return in_array($this->extension, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true);
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'ref' => OpaqueId::encode($this->id),
            'kind' => $this->kind,
            'name' => $this->original_name,
            'extension' => $this->extension,
            'size' => $this->size,
            // Whether Tock has anything to read.
            'readable' => filled($this->text),
            'added_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
