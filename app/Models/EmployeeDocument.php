<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A file kept with an employee's record, where FileStore keeps it. Like chat attachments, the server can read it. */
class EmployeeDocument extends Model
{
    public const CATEGORIES = ['contract', 'national_id', 'passport', 'visa', 'certificate', 'medical', 'resignation', 'termination', 'visa_cancellation', 'settlement', 'cv', 'other'];

    /** Not part of the record yet: someone who may approve documents has to look at it first. */
    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    /** The papers people hold and renew themselves, so they are reminded of these when one runs out. */
    public const OWN_CATEGORIES = ['national_id', 'passport', 'visa'];

    /** What may be uploaded, and the type it is served as. The upload's own claim is never used. */
    public const TYPES = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** A row made without a status was not asked about. */
    protected $attributes = ['status' => self::APPROVED];

    protected $fillable = [
        'workspace_id',
        'user_id',
        'uploaded_by',
        'name',
        'category',
        'expires_on',
        'disk',
        'path',
        'original_name',
        'extension',
        'size',
        'status',
        'decided_by',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_on' => 'date',
            'size' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    /** Whose record it is in. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** What belongs to the record. Every list, count and reminder asks this. */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', self::APPROVED);
    }

    public function isWaiting(): bool
    {
        return $this->status === self::WAITING;
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function mime(): string
    {
        return self::TYPES[$this->extension] ?? 'application/octet-stream';
    }

    public function folder(): string
    {
        return 'employees/'.$this->workspace_id.'/'.$this->user_id;
    }

    /** Photos and PDFs open in the browser. The rest is downloaded. */
    public function opensInBrowser(): bool
    {
        return in_array($this->extension, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true);
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'category' => $this->category,
            'expires_on' => $this->expires_on?->toDateString(),
            'file_name' => $this->original_name,
            'extension' => $this->extension,
            'size' => $this->size,
            'opens_in_browser' => $this->opensInBrowser(),
            'uploaded_by' => $this->uploader?->name,
            'uploaded_at' => $this->created_at?->toIso8601String(),
            'status' => $this->status,
        ];
    }
}
