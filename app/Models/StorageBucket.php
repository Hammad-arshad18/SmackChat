<?php

namespace App\Models;

use App\Services\FileStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A company's own private R2 bucket. Its keys are secrets: they never leave the server in readable form. */
class StorageBucket extends Model
{
    public const DISK_PREFIX = 'bucket:';

    protected $fillable = [
        'workspace_id',
        'account_id',
        'jurisdiction',
        'bucket',
        'access_key_id',
        'secret_access_key',
        'active',
        'direct',
        'last_move',
    ];

    protected $hidden = [
        'access_key_id',
        'secret_access_key',
    ];

    protected function casts(): array
    {
        return [
            'access_key_id' => 'encrypted',
            'secret_access_key' => 'encrypted',
            'active' => 'boolean',
            'direct' => 'boolean',
            'last_move' => 'array',
        ];
    }

    protected static function booted(): void
    {
        $forget = fn () => app(FileStore::class)->forgetBuckets();
        static::saved($forget);
        static::deleted($forget);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** What a file's `disk` column says when it is kept here. */
    public function disk(): string
    {
        return self::DISK_PREFIX.$this->id;
    }

    public static function idFromDisk(string $disk): ?int
    {
        return str_starts_with($disk, self::DISK_PREFIX) ? (int) substr($disk, strlen(self::DISK_PREFIX)) : null;
    }

    /**
     * The account out of what Cloudflare shows: the account ID, or the S3 API address of the bucket.
     *
     * @return array{account_id: string, jurisdiction: string|null}|null
     */
    public static function parseAccount(string $value): ?array
    {
        $address = '#^(?:https://)?([a-f0-9]{32})(?:(?:\.(eu|fedramp))?\.r2\.cloudflarestorage\.com(?:/[a-z0-9-]*/?)?)?$#i';

        return preg_match($address, trim($value), $parts)
            ? ['account_id' => strtolower($parts[1]), 'jurisdiction' => strtolower($parts[2] ?? '') ?: null]
            : null;
    }

    /**
     * The address is built here, never taken from what someone typed: this server calls it.
     *
     * @return array<string, mixed>
     */
    public function diskConfig(): array
    {
        $account = $this->account_id.($this->jurisdiction ? '.'.$this->jurisdiction : '');

        return [
            ...config('filesystems.disks.'.FileStore::SHARED),
            'key' => $this->access_key_id,
            'secret' => $this->secret_access_key,
            'region' => 'auto',
            'bucket' => $this->bucket,
            'endpoint' => str_replace('{account}', $account, (string) config('smackchat.r2_endpoint')),
        ];
    }

    public function maskedKey(): string
    {
        return '••••'.substr($this->access_key_id, -4);
    }
}
