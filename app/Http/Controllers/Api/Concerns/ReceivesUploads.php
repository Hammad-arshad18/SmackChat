<?php

namespace App\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Says why an upload did not arrive, instead of "the file field is required". */
trait ReceivesUploads
{
    protected function requireUpload(Request $request): void
    {
        $uploaded = $request->file('file');

        if (! $uploaded) {
            throw ValidationException::withMessages([
                'file' => $this->missingUploadMessage($request),
            ]);
        }

        if (! $uploaded->isValid()) {
            throw ValidationException::withMessages([
                'file' => $this->uploadErrorMessage($uploaded),
            ]);
        }
    }

    private function missingUploadMessage(Request $request): string
    {
        if ($request->header('Content-Type') && ! str_contains((string) $request->header('Content-Type'), 'boundary=')) {
            return 'The upload request was malformed. Refresh the page and try again.';
        }

        $uploadMax = ini_get('upload_max_filesize');
        $postMax = ini_get('post_max_size');

        return 'No file reached the server. If the image is large, the limit may be '.$uploadMax.' (post max '.$postMax.').';
    }

    private function uploadErrorMessage(UploadedFile $file): string
    {
        return match ($file->getError()) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'That file is larger than the server allows ('.ini_get('upload_max_filesize').').',
            UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Try again.',
            UPLOAD_ERR_NO_FILE => 'Choose a file before uploading.',
            default => 'The upload failed. Try a smaller file or another format.',
        };
    }
}
