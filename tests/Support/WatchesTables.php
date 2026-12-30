<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Every row of the company, to see that something changed nothing. */
trait WatchesTables
{
    /** All tables but the assistant's own and the framework's. */
    private function everythingElse(): string
    {
        $skip = ['assistant_', 'cache', 'sessions', 'migrations', 'jobs', 'job_batches', 'failed_jobs'];

        return collect(Schema::getTables(Schema::getCurrentSchemaName()))
            ->pluck('name')
            ->reject(fn (string $table) => collect($skip)->contains(fn (string $start) => str_starts_with($table, $start)))
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->get()])
            ->toJson();
    }
}
