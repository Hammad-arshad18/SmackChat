<?php

namespace App\Services;

use App\Support\UploadRules;
use Closure;
use Throwable;

/**
 * The last step of an upload that went straight to a bucket, for chat and for the feed: nothing
 * about the file is believed until it was looked at here.
 */
class DirectUploads
{
    public function __construct(private FileStore $store, private Pictures $pictures) {}

    /**
     * Checks what was uploaded to `$staged` and keeps it at `$final`. The upload link still works
     * for a few minutes, so the file is moved out of its reach first and checked there: it cannot
     * be swapped afterwards.
     *
     * @template T
     *
     * @param  string  $list  which files are taken: UploadRules::CHAT or FEED
     * @param  Closure(int $size, string $head): T  $record  writes the row that points at `$final`
     * @return T
     */
    public function settle(string $disk, string $staged, string $final, int $size, string $extension, string $list, Closure $record): mixed
    {
        if (! $this->store->exists($disk, $staged)) {
            UploadRules::refuse('The file did not arrive. Try the upload again.');
        }

        if ($this->store->size($disk, $staged) !== $size) {
            $this->reject($disk, $staged, 'The file that arrived is not the size it should be. Try the upload again.');
        }

        try {
            $this->store->duplicate($disk, $staged, $final);
            $arrived = $this->store->size($disk, $final);
            $head = $this->store->head($disk, $final);

            if ($arrived !== $size || ! UploadRules::matches($extension, $head, $list)) {
                $this->reject($disk, $staged, UploadRules::wrongType($extension));
            }

            // Only now, when it is known to be what it says: a picture is made smaller where it lies.
            [$arrived, $head] = $this->pictures->shrinkStored($disk, $final, UploadRules::mime($extension, $list), $arrived, $head);

            $made = $record($arrived, $head);
        } catch (Throwable $exception) {
            $this->store->eraseOrRemember($disk, $final);

            throw $exception;
        }

        // Left to the sweep of whoever handed out the link when this fails.
        $this->store->erase($disk, $staged);

        return $made;
    }

    /** The row of the link stays for its sweep: the link can still put something there. */
    private function reject(string $disk, string $staged, string $message): never
    {
        $this->store->erase($disk, $staged);
        UploadRules::refuse($message);
    }
}
