<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A letterhead and the few choices that lay a payslip out on it. Nobody, a model included, writes any of the page itself. */
class PayslipDesign extends Model
{
    /** Width and height in millimetres. */
    public const PAPERS = ['a4' => [210.0, 297.0], 'letter' => [215.9, 279.4]];

    public const FONTS = ['sans', 'serif'];

    /** How the name and the net pay stand out: on colour, between lines, or as plain text. */
    public const LOOKS = ['filled', 'lined', 'plain'];

    public const TITLES = ['left', 'center', 'right'];

    /** The margins in millimetres: the least and the most of each. */
    public const MARGINS = ['top' => [8, 150], 'bottom' => [8, 90], 'left' => [8, 45], 'right' => [8, 45]];

    /** What has to be left of the height for a payslip. */
    public const ROOM = 130;

    protected $fillable = ['workspace_id', 'active', 'disk', 'path', 'paper', 'measured', 'design', 'created_by'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'measured' => 'array', 'design' => 'array'];
    }

    public static function inUse(int $workspaceId): ?self
    {
        return self::query()->where('workspace_id', $workspaceId)->where('active', true)->latest('id')->first();
    }

    public function folder(): string
    {
        return 'letterheads/'.$this->workspace_id;
    }

    /**
     * Only what is allowed, whoever it is from. What is missing or makes no sense stays as it was.
     *
     * @param  array<string, mixed>  $wanted
     * @return array<string, mixed>
     */
    public function changed(array $wanted): array
    {
        $design = $this->design;
        foreach (self::MARGINS as $side => [$least, $most]) {
            if (is_numeric($wanted[$side] ?? null)) {
                $design[$side] = (int) round(min($most, max($least, (float) $wanted[$side])));
            }
        }
        $over = $design['top'] + $design['bottom'] + self::ROOM - (int) self::PAPERS[$this->paper][1];
        if ($over > 0) {
            $design['bottom'] -= $fromBottom = min($over, $design['bottom'] - self::MARGINS['bottom'][0]);
            $design['top'] -= $over - $fromBottom;
        }

        foreach (['font' => self::FONTS, 'look' => self::LOOKS, 'title' => self::TITLES] as $key => $choices) {
            if (in_array($wanted[$key] ?? null, $choices, true)) {
                $design[$key] = $wanted[$key];
            }
        }
        if (preg_match('/^#[0-9a-f]{6}$/i', (string) (is_string($wanted['accent'] ?? null) ? $wanted['accent'] : ''))) {
            $design['accent'] = strtolower($wanted['accent']);
        }
        if (is_bool($wanted['company'] ?? null)) {
            $design['company'] = $wanted['company'];
        }

        return $design;
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return ['id' => $this->id, 'active' => $this->active, 'paper' => $this->paper, 'design' => $this->design, 'updated_at' => $this->updated_at?->toIso8601String()];
    }
}
