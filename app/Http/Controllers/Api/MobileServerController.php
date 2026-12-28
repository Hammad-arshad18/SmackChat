<?php

namespace App\Http\Controllers\Api;

use App\Services\NativePushNotifier;

/**
 * What the mobile app asks an address before anyone signs in there: is this
 * SmackChat, can this app talk to it, and how does it reach a phone.
 *
 * Anyone can read it, so it never names a workspace, a person or a count.
 */
class MobileServerController extends ApiController
{
    /** Goes up only when an app made for the former number would stop working. */
    public const API = 1;

    public function __invoke(NativePushNotifier $push)
    {
        $name = trim((string) config('smackchat.server_name'));

        return response()->json([
            'app' => 'smackchat',
            'api' => self::API,
            'name' => $name !== '' ? $name : null,
            // The Firebase project this server sends with. A phone whose app belongs to
            // another one cannot be reached by it, and registers an Expo token instead.
            // The name is no secret: it is inside every Android app of that project.
            'push' => ['fcm_project' => $push->fcmProject()],
        ]);
    }
}
