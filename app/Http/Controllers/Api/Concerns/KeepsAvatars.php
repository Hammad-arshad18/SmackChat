<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** One way to change a profile photo, whoever is changing it. */
trait KeepsAvatars
{
    protected function storeAvatar(Request $request, User $user): void
    {
        $data = $request->validate([
            'avatar' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
        ]);

        $this->deleteAvatar($user);
        $file = $data['avatar'];
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'jpg');
        $path = $file->storeAs('avatars/'.$user->id, Str::uuid()->toString().'.'.$extension, 'local');
        $user->forceFill(['avatar_path' => $path])->save();
    }

    protected function clearAvatar(User $user): void
    {
        $this->deleteAvatar($user);
        $user->forceFill(['avatar_path' => null])->save();
    }

    private function deleteAvatar(User $user): void
    {
        if ($user->avatar_path) {
            Storage::disk('local')->delete($user->avatar_path);
        }
    }
}
