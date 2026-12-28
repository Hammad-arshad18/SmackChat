<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Someone asking for office supplies: approved, paid for by the cashier, issued, and received. */
class SupplyRequest extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const ISSUED = 'issued';

    public const RECEIVED = 'received';

    /** Someone still has to do something. */
    public const OPEN = [self::PENDING, self::APPROVED, self::ISSUED];

    public const URGENCIES = ['low', 'medium', 'high'];

    protected $fillable = [
        'workspace_id', 'number', 'status', 'user_id', 'requester_name', 'department', 'employee_number', 'requested_on',
        'decided_by', 'decider_name', 'decider_title', 'decided_at', 'decision_note', 'approval_code',
        'released_by', 'cashier_name', 'amount', 'currency', 'released_at',
        'issued_by', 'issuer_name', 'issued_at', 'receiver_name', 'received_at', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'requested_on' => 'date',
            'decided_at' => 'datetime',
            'amount' => 'integer',
            'released_at' => 'datetime',
            'issued_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplyRequestItem::class);
    }
}
