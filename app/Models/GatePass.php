<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The paper that lets assets leave the office. It is open until each of them is back or accounted for. */
class GatePass extends Model
{
    public const REPAIR = 'repair';

    public const TRANSFER = 'transfer';

    public const HOME = 'home';

    public const OTHER = 'other';

    public const REASONS = [self::REPAIR, self::TRANSFER, self::HOME, 'sold', 'scrapped', self::OTHER];

    /** Whether it comes back. Null: whoever makes the pass says so. */
    private const COMES_BACK = [self::REPAIR => true, self::TRANSFER => true, self::HOME => true, 'sold' => false, 'scrapped' => false, self::OTHER => null];

    protected $fillable = [
        'workspace_id', 'number', 'reason', 'destination', 'to_office_id', 'contact', 'phone', 'carried_by', 'note', 'issued_on', 'issued_by', 'issuer_name',
        'comes_back', 'expected_on', 'reminded_at', 'closed_at', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'to_office_id' => 'integer',
            'issued_on' => 'date',
            'expected_on' => 'date',
            'comes_back' => 'boolean',
            'reminded_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(GatePassItem::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AssetEvent::class);
    }

    public static function comesBack(string $reason, ?bool $chosen): bool
    {
        return self::COMES_BACK[$reason] ?? $chosen ?? true;
    }

    public static function label(int $number): string
    {
        return 'GP-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null && $this->cancelled_at === null;
    }

    public function status(): string
    {
        return match (true) {
            $this->cancelled_at !== null => 'cancelled',
            $this->closed_at !== null => 'closed',
            default => 'out',
        };
    }

    /** @param  string  $today  where the company is */
    public function isLate(string $today): bool
    {
        return $this->isOpen() && $this->expected_on !== null && $this->expected_on->toDateString() < $today;
    }
}
