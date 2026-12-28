<?php

namespace App\Models;

use App\Casts\EncryptedInteger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something a person paid for the company. Approved, it is paid back with their next payslip. */
class ExpenseClaim extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    /** What a receipt may be, and the type it is served as. */
    public const TYPES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    protected $fillable = [
        'workspace_id', 'user_id', 'category', 'spent_on', 'status', 'currency', 'amount', 'description', 'note',
        'disk', 'path', 'extension', 'size', 'payslip_id', 'decided_by', 'decided_at',
    ];

    protected $hidden = ['disk', 'path'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'spent_on' => 'date',
            'amount' => EncryptedInteger::class,
            'description' => 'encrypted',
            'note' => 'encrypted',
            'size' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(Payslip::class);
    }

    public function mime(): string
    {
        return self::TYPES[$this->extension] ?? 'application/octet-stream';
    }

    public function folder(): string
    {
        return 'receipts/'.$this->workspace_id.'/'.$this->user_id;
    }
}
