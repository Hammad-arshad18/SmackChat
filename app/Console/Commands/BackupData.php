<?php

namespace App\Console\Commands;

use App\Services\FileStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Portable logical backup that does not shell out. Hostinger disables
 * proc_open, so mysqldump is not an option there.
 *
 *   php artisan smackchat:backup
 *
 * Writes gzip SQL plus (when ZipArchive is available and not skipped) the
 * files on this server. With the R2_* keys set both go to `backups/` in the
 * server's own bucket, and the local ones are deleted once those were checked.
 * Without them, or when R2 does not answer, they stay in storage/app/backups.
 * Only the newest is kept, so the one before it goes only after the new one
 * is known to be complete.
 * Never in a company's bucket: a dump holds every company.
 */
class BackupData extends Command
{
    protected $signature = 'smackchat:backup {--keep=1 : Copies to keep} {--skip-files : Only dump the database}';

    protected $description = 'Back up the database (and files on this server) to R2, or to storage/app/backups without it';

    private const FOLDER = 'backups';

    public function handle(FileStore $store): int
    {
        $directory = storage_path('app/backups');

        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            $this->error('Could not create '.$directory);

            return self::FAILURE;
        }

        $stamp = now()->format('Ymd-His');

        try {
            $sql = $this->dumpDatabase($directory, $stamp);
            $this->info('Database: '.$sql);
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Database backup failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (! $this->option('skip-files')) {
            try {
                $files = $this->archiveFiles($directory, $stamp);

                if ($files) {
                    $this->info('Files: '.$files);
                } else {
                    $this->warn('File archive skipped (ZipArchive not available).');
                }
            } catch (Throwable $exception) {
                report($exception);
                $this->warn('File archive failed: '.$exception->getMessage());
            }
        }

        $keep = max(1, (int) $this->option('keep'));

        if ($store->sharedReady()) {
            $this->sendAway($store, $directory, $keep);
        }

        $this->prune($directory, $keep);

        return self::SUCCESS;
    }

    /** Everything that is still here, so what R2 did not take yesterday goes today. */
    private function sendAway(FileStore $store, string $directory, int $keep): void
    {
        try {
            foreach ([...$this->copies($directory, 'smackchat-'), ...$this->copies($directory, 'files-')] as $file) {
                $store->keepShared($file, self::FOLDER.'/'.basename($file), str_ends_with($file, '.zip') ? 'application/zip' : 'application/gzip');
                @unlink($file);
                $this->info('In R2: '.basename($file));
            }

            foreach (['smackchat-', 'files-'] as $prefix) {
                $stored = array_filter($store->sharedFiles(self::FOLDER), fn (string $path) => str_starts_with(basename($path), $prefix));
                rsort($stored);

                foreach (array_slice($stored, $keep) as $old) {
                    $store->erase(FileStore::SHARED, $old);
                }
            }
        } catch (Throwable) {
            // FileStore logged what kind of failure it was, without the keys an S3 message can quote.
            $this->warn('R2 did not take the backup. It stays in '.$directory.' and is sent with the next one.');
        }
    }

    /** @return list<string> */
    private function copies(string $directory, string $prefix): array
    {
        return [...(glob($directory.'/'.$prefix.'*.gz') ?: []), ...(glob($directory.'/'.$prefix.'*.zip') ?: [])];
    }

    private function dumpDatabase(string $directory, string $stamp): string
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        $tables = match ($driver) {
            'mysql', 'mariadb' => $this->mysqlTables(),
            'sqlite' => $this->sqliteTables(),
            default => throw new RuntimeException('Unsupported database driver: '.$driver),
        };

        $temporary = $directory.'/.dump-'.$stamp.'.sql';
        $target = $directory.'/smackchat-'.$stamp.'.sql.gz';
        $handle = fopen($temporary, 'wb');

        if ($handle === false) {
            throw new RuntimeException('Could not open '.$temporary);
        }

        try {
            $this->write($handle, "SET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\n");

            foreach ($tables as $table) {
                $this->write($handle, "\n-- {$table}\n");
                $this->write($handle, $this->createStatement($driver, $table).";\n");
                $this->writeRows($handle, $connection, $table);
            }

            $this->write($handle, "\nSET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n");
            fclose($handle);
            $this->gzip($temporary, $target);
        } finally {
            @unlink($temporary);
        }

        return $target;
    }

    /**
     * A full disk makes fwrite come up short without an error.
     *
     * @param  resource  $handle
     */
    private function write($handle, string $text): void
    {
        if (fwrite($handle, $text) !== strlen($text)) {
            throw new RuntimeException('Could not write the dump. Is the disk full?');
        }
    }

    /** @return list<string> */
    private function mysqlTables(): array
    {
        $database = DB::connection()->getDatabaseName();
        $rows = DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        $key = 'Tables_in_'.$database;

        return array_map(fn ($row) => (string) (is_array($row) ? $row[$key] : $row->{$key}), $rows);
    }

    /** @return list<string> */
    private function sqliteTables(): array
    {
        return array_map(
            fn ($row) => (string) $row->name,
            DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name")
        );
    }

    private function createStatement(string $driver, string $table): string
    {
        if ($driver === 'sqlite') {
            $row = DB::selectOne('select sql from sqlite_master where name = ?', [$table]);
            $sql = (string) ($row->sql ?? '');

            return "DROP TABLE IF EXISTS \"{$table}\";\n".$sql;
        }

        $row = (array) DB::selectOne('SHOW CREATE TABLE `'.$table.'`');
        $sql = (string) ($row['Create Table'] ?? array_values($row)[1] ?? '');

        return "DROP TABLE IF EXISTS `{$table}`;\n".$sql;
    }

    /**
     * @param  resource  $handle
     */
    private function writeRows($handle, $connection, string $table): void
    {
        $columns = $connection->getSchemaBuilder()->getColumnListing($table);
        if ($columns === []) {
            return;
        }

        $quoted = implode(', ', array_map(fn ($column) => '`'.$column.'`', $columns));
        $pdo = $connection->getPdo();

        $write = function (iterable $rows) use ($handle, $table, $quoted, $pdo): void {
            $batch = [];

            foreach ($rows as $row) {
                $values = array_map(function ($value) use ($pdo) {
                    if ($value === null) {
                        return 'NULL';
                    }

                    if (is_bool($value)) {
                        return $value ? '1' : '0';
                    }

                    if (is_int($value) || is_float($value)) {
                        return (string) $value;
                    }

                    if (is_array($value) || is_object($value)) {
                        $value = json_encode($value);
                    }

                    return $pdo->quote((string) $value);
                }, (array) $row);

                $batch[] = '('.implode(', ', $values).')';

                if (count($batch) >= 200) {
                    $this->write($handle, "INSERT INTO `{$table}` ({$quoted}) VALUES\n".implode(",\n", $batch).";\n");
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $this->write($handle, "INSERT INTO `{$table}` ({$quoted}) VALUES\n".implode(",\n", $batch).";\n");
            }
        };

        if (in_array('id', $columns, true)) {
            $connection->table($table)->orderBy('id')->chunkById(500, fn ($rows) => $write($rows), 'id');

            return;
        }

        $write($connection->table($table)->limit(5000)->get());
    }

    private function gzip(string $source, string $target): void
    {
        $in = fopen($source, 'rb');
        // Under its real name only once it is complete: another run may be sending backups away.
        $partial = dirname($target).'/.'.basename($target);
        $out = gzopen($partial, 'wb9');

        if ($in === false || $out === false) {
            throw new RuntimeException('Could not compress the dump.');
        }

        while (! feof($in)) {
            gzwrite($out, (string) fread($in, 1024 * 512));
        }

        fclose($in);
        gzclose($out);

        if ($this->unpackedSize($partial) !== filesize($source)) {
            @unlink($partial);

            throw new RuntimeException('The compressed dump is not complete. Is the disk full?');
        }

        rename($partial, $target);
    }

    private function unpackedSize(string $file): int
    {
        $size = 0;
        $handle = gzopen($file, 'rb');

        while ($handle && ! gzeof($handle)) {
            $part = gzread($handle, 1024 * 512);

            if ($part === false || $part === '') {
                break;
            }

            $size += strlen($part);
        }

        if ($handle) {
            gzclose($handle);
        }

        return $size;
    }

    private function archiveFiles(string $directory, string $stamp): ?string
    {
        if (! class_exists(\ZipArchive::class)) {
            return null;
        }

        $root = storage_path('app/private');
        $target = $directory.'/files-'.$stamp.'.zip';
        $zip = new \ZipArchive;

        if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the file archive.');
        }

        $added = 0;

        foreach (['attachments', 'avatars', 'employees', 'feed', 'logos'] as $folder) {
            $base = $root.'/'.$folder;

            if (! is_dir($base)) {
                continue;
            }

            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $zip->addFile($file->getPathname(), $relative);
                $added++;
            }
        }

        if (! $zip->close()) {
            throw new RuntimeException('Could not write the file archive.');
        }

        if ($added === 0) {
            @unlink($target);

            return null;
        }

        return $target;
    }

    private function prune(string $directory, int $keep): void
    {
        foreach (['smackchat-', 'files-'] as $prefix) {
            $files = $this->copies($directory, $prefix);
            rsort($files);

            foreach (array_slice($files, $keep) as $old) {
                @unlink($old);
            }
        }
    }
}
