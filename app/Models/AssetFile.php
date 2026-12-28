<?php

namespace App\Models;

use App\Support\OpaqueId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A photo of an asset, or a paper such as its invoice. FileStore keeps it. */
class AssetFile extends Model
{
    public const PHOTO = 'photo';

    /** Has prices on it, so only for people who see prices. */
    public const PAPER = 'paper';

    /** What may be uploaded, and the type it is served as. */
    public const TYPES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    protected $fillable = ['workspace_id', 'asset_id', 'uploaded_by', 'kind', 'disk', 'path', 'original_name', 'extension', 'size'];

    protected $hidden = ['disk', 'path'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function mime(): string
    {
        return self::TYPES[$this->extension] ?? 'application/octet-stream';
    }

    public function folder(): string
    {
        return 'assets/'.$this->workspace_id.'/'.$this->asset_id;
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
            'added_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
