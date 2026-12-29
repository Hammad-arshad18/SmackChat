<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A letter to or about an employee. Its words are kept as they were issued; the PDF is made each time. */
class Letter extends Model
{
    public const PENDING = 'pending';

    public const ISSUED = 'issued';

    public const DECLINED = 'declined';

    /** Taken back before it was decided, or withdrawn after. */
    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'workspace_id', 'user_id', 'letter_template_id', 'status', 'number', 'name', 'addressed_to', 'purpose', 'body', 'page', 'decision_note',
        'has_pay', 'shared', 'requested_by', 'decided_by', 'signer_name', 'signer_title', 'code', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer', 'requested_by' => 'integer', 'purpose' => 'encrypted', 'body' => 'encrypted', 'page' => 'encrypted:array', 'decision_note' => 'encrypted',
            'has_pay' => 'boolean', 'shared' => 'boolean', 'decided_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(LetterTemplate::class, 'letter_template_id');
    }
}
