<?php

namespace App\Services;

use App\Models\StorageBucket;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** Tries a bucket before it is saved: writes a small file, reads it back and deletes it. */
class BucketCheck
{
    public const FOLDER = 'smackchat-check';

    /** What is wrong, in words for the owner, or null when the bucket works. */
    public function problem(StorageBucket $bucket): ?string
    {
        $path = FileStore::plainPath(self::FOLDER, 'txt');
        $contents = Str::random(32);

        try {
            $disk = Storage::build([
                ...$bucket->diskConfig(),
                'http' => ['connect_timeout' => 5, 'timeout' => 10],
                'retries' => 1,
            ]);
            $disk->put($path, $contents, ['ContentType' => 'text/plain']);
            $same = $disk->get($path) === $contents;
            $disk->delete($path);

            return $same ? null : 'The bucket did not return the test file. Try again in a moment.';
        } catch (Throwable $exception) {
            $error = FileStore::awsError($exception);
            // The code alone: the message can quote the key.
            Log::info('A storage bucket was refused.', ['code' => $error?->getAwsErrorCode(), 'status' => $error?->getStatusCode()]);

            return match (true) {
                $error?->getAwsErrorCode() === 'NoSuchBucket' => 'There is no bucket with that name in this Cloudflare account.',
                in_array($error?->getAwsErrorCode(), ['InvalidAccessKeyId', 'SignatureDoesNotMatch', 'Unauthorized', 'InvalidArgument'], true),
                $error?->getStatusCode() === 401 => 'Cloudflare did not accept those keys. Copy the Access Key ID and the Secret Access Key again.',
                $error?->getStatusCode() === 403 => 'These keys may not read and write this bucket. Give the token "Object Read & Write" for it.',
                default => 'Could not reach that bucket. Check the account ID and try again.',
            };
        }
    }
}
