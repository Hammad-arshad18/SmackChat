<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Asset;
use App\Models\AssetSetting;
use App\Models\Office;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Support\Money;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** What the asset and gate pass controllers share. */
trait HandlesAssets
{
    protected function may(Request $request, string $permission): bool
    {
        return $this->membership($request)->allows($permission);
    }

    /** Nothing about assets is reachable while they are off, apart from the settings. */
    protected function requireOn(Request $request): void
    {
        abort_unless(AssetSetting::for($this->workspace($request))->enabled, 404, 'Assets are not turned on.');
    }

    protected function allowed(Request $request, string $permission): void
    {
        $this->requireOn($request);
        $this->requirePermission($request, $permission);
    }

    /** Someone who cannot see an amount cannot write one either: it would replace what they do not see. */
    protected function requirePricesFor(Request $request, bool $sent): void
    {
        abort_if($sent && ! $this->may($request, Permissions::ASSETS_PRICES), 403, 'You do not have access to prices.');
    }

    protected function asset(Request $request, string $ref): Asset
    {
        return Asset::query()->where('workspace_id', $this->workspace($request)->id)->findOrFail(OpaqueId::decode($ref) ?? 0);
    }

    protected function memberOrNull(?int $id): ?User
    {
        return $id ? User::query()->findOrFail($id) : null;
    }

    protected function officeOrNull(?int $id): ?Office
    {
        return $id ? Office::query()->findOrFail($id) : null;
    }

    protected function today(Request $request): string
    {
        return now()->timezone($this->workspace($request)->timezone)->toDateString();
    }

    /**
     * Any of the columns has these words in it. `!` escapes: SQLite has no escape of its own and MySQL's is a backslash.
     *
     * @param  list<string>  $columns
     */
    protected function orContains(Builder $query, array $columns, string $words): Builder
    {
        foreach ($columns as $column) {
            $query->orWhereRaw($column." like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $words).'%']);
        }

        return $query;
    }

    /** @return list<mixed> */
    protected function memberRule(Request $request): array
    {
        return ['integer', Rule::exists(WorkspaceMember::class, 'user_id')->where('workspace_id', $this->workspace($request)->id)];
    }

    /** @return list<mixed> */
    protected function officeRule(Request $request): array
    {
        return ['integer', Rule::exists(Office::class, 'id')->where('workspace_id', $this->workspace($request)->id)];
    }

    /** @return list<mixed> when something happened: today, or earlier and written down now */
    protected function pastDay(Request $request): array
    {
        return ['date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:'.$this->today($request)];
    }

    /** @return list<mixed> an amount in the smallest unit of its currency */
    protected function amountRule(): array
    {
        return ['nullable', 'integer', 'min:0', 'max:'.Money::MAX];
    }

    /** @return list<mixed> */
    protected function currencyRule(string $amount): array
    {
        return ['nullable', 'required_with:'.$amount, 'string', 'regex:/^[A-Z]{3}$/'];
    }
}
