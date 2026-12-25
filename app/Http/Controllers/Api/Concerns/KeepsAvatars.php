<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User;
use App\Services\ChatFiles;
use Illuminate\Http\Request;

/** One way to change a profile photo, whoever is changing it. */
trait KeepsAvatars
{
    protected function storeAvatar(Request $request, User $user): void
    {
        $data = $request->validate([
            'avatar' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
        ]);

        app(ChatFiles::class)->keepAvatar($user, $data['avatar']);
    }

    protected function clearAvatar(User $user): void
    {
        app(ChatFiles::class)->clearAvatar($user);
    }
}
