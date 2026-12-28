<?php

namespace App\Services;

use App\Models\Call;
use App\Models\Channel;
use App\Models\DevicePushToken;
use App\Models\Message;
use App\Models\User;
use App\Support\PushPayloads;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Push for the native app, beside `WebPushNotifier`, with the same payloads
 * (`PushPayloads`).
 *
 * - Messages go through the Expo Push API to `expo` tokens (iOS) and as FCM
 *   data messages to `fcm` tokens (Android), which need no Expo project.
 * - Rings go to iOS as an APNs VoIP push (PushKit → CallKit) and to Android
 *   as a high-priority FCM data message (full-screen call notification), so
 *   the phone rings while the app is closed. Someone with only an Expo token
 *   gets an ordinary Expo notification instead.
 * - Firebase lets only the app's own project send to it. The app from the Play
 *   Store belongs to one project and serves every company, so on a server with
 *   another one (or none) an Android phone registers an Expo token, and gets
 *   messages and rings through Expo.
 *
 * Every provider is optional. Without its keys that kind of push is skipped
 * quietly, the way a missing Ably key means polling.
 */
class NativePushNotifier
{
    public const EXPO_URL = 'https://exp.host/--/api/v2/push/send';

    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** Android notification channels and the call category the app creates. */
    public const CHANNEL_MESSAGES = 'messages';

    public const CHANNEL_CALLS = 'calls';

    public const CATEGORY_CALL = 'incoming-call';

    private ?ClientInterface $http = null;

    /** Why the last FCM access token could not be had, for the test push. */
    private ?string $fcmProblem = null;

    public function useClient(ClientInterface $client): void
    {
        $this->http = $client;
    }

    /** The Firebase project this server can send with, or null when its key is missing. */
    public function fcmProject(): ?string
    {
        $path = $this->fcmCredentialsPath();

        return $path !== null && is_readable($path) ? $this->fcmProjectId() : null;
    }

    public function notify(Channel $channel, User $author, Message $message, string $excerpt): void
    {
        $tokens = DevicePushToken::query()
            ->whereIn('kind', [DevicePushToken::EXPO, DevicePushToken::FCM])
            ->whereIn('user_id', PushPayloads::channelAudience($channel))
            ->where('user_id', '!=', $author->id)
            ->get();

        if ($tokens->isEmpty()) {
            return;
        }

        $this->deliver($tokens, PushPayloads::message($channel, $author, $message, $excerpt));
    }

    /** @param  array<string, mixed>  $payload  from PushPayloads */
    public function tell(int $userId, array $payload): void
    {
        $this->deliver(DevicePushToken::query()
            ->whereIn('kind', [DevicePushToken::EXPO, DevicePushToken::FCM])
            ->where('user_id', $userId)
            ->get(), $payload);
    }

    /**
     * @param  Collection<int, DevicePushToken>  $tokens
     * @param  array<string, mixed>  $payload
     */
    private function deliver(Collection $tokens, array $payload): void
    {
        $this->sendExpo($tokens->where('kind', DevicePushToken::EXPO), $payload, [
            'sound' => 'default',
            'priority' => 'high',
            'channelId' => self::CHANNEL_MESSAGES,
        ]);

        // Android phones take FCM straight from Firebase, so they need no
        // Expo project: the app's notification module draws it natively.
        $this->sendFcm($tokens->where('kind', DevicePushToken::FCM), $payload, null, null, [
            'channelId' => self::CHANNEL_MESSAGES,
        ]);
    }

    /**
     * Ring the callees' phones. Caller excluded.
     */
    public function ring(Call $call, User $caller): void
    {
        $tokens = $this->callTokens($call, [$caller->id]);

        if ($tokens === null || $tokens->isEmpty()) {
            return;
        }

        $payload = PushPayloads::ring($call, $caller);
        $expiresAt = intdiv((int) $payload['expires_at'], 1000);
        $ringFor = PushPayloads::ringSeconds();
        $ringable = $this->ringableUserIds($tokens);

        $this->sendVoip($tokens->where('kind', DevicePushToken::VOIP), $payload, $expiresAt, 'call-'.$call->id);
        $fcm = $tokens->where('kind', DevicePushToken::FCM);
        $outcomes = $this->sendFcm($fcm, $payload, $ringFor, 'call-'.$call->id, [
            'channelId' => self::CHANNEL_CALLS,
            'categoryId' => self::CATEGORY_CALL,
        ]);
        // One line per ring in laravel.log: the way to tell "never sent" from
        // "Firebase refused" from "delivered but not shown" on a live server.
        Log::info('Call ring sent.', [
            'call_id' => $call->id,
            'android_phones' => $fcm->count(),
            'accepted' => collect($outcomes)->where('ok', true)->count(),
            'refused' => collect($outcomes)->where('ok', false)->map(fn ($outcome) => implode(',', $outcome['codes']))->values()->all(),
            'fcm_problem' => $fcm->isNotEmpty() && $outcomes === [] ? $this->fcmProblem : null,
        ]);

        // No PushKit/FCM token on file (older build, or permission refused):
        // fall back to a plain notification so the call is not silent.
        $this->sendExpo(
            $this->expoWithout($tokens, $ringable),
            $payload,
            [
                'sound' => 'default',
                'priority' => 'high',
                'ttl' => $ringFor,
                'channelId' => self::CHANNEL_CALLS,
                'categoryId' => self::CATEGORY_CALL,
            ],
        );
    }

    /**
     * Stop the ringing on phones of people who never picked up.
     */
    public function cancelRing(Call $call): void
    {
        $joined = PushPayloads::joinedUserIds($call);
        $tokens = $this->callTokens($call, $joined);

        if ($tokens === null || $tokens->isEmpty()) {
            return;
        }

        $answered = count($joined) > 1;
        $payload = PushPayloads::callEnded($call, $answered);
        $ringable = $this->ringableUserIds($tokens);

        // A VoIP push must be reported to CallKit, so the app ends the call
        // it is showing (or reports and ends one at once if it has none).
        $this->sendVoip($tokens->where('kind', DevicePushToken::VOIP), $payload, now()->addMinute()->getTimestamp(), 'call-'.$call->id);
        // Android: the same `tag` replaces the ring in the tray. Unanswered,
        // it becomes "Missed call"; answered elsewhere, it is a silent data
        // message and the app takes the ring away.
        $this->sendFcm($tokens->where('kind', DevicePushToken::FCM), $payload, 60, 'call-'.$call->id, [
            'channelId' => self::CHANNEL_MESSAGES,
            'silent' => $answered,
        ]);

        // A visible note: "Missed call" for anyone not answered, and the
        // fallback ring's replacement for people who got the Expo ring.
        // Phones on FCM already got theirs above.
        $fcmUsers = $tokens->where('kind', DevicePushToken::FCM)->pluck('user_id')->unique()->all();
        $expo = $this->expoWithout($tokens, $answered ? $ringable : $fcmUsers);

        $this->sendExpo($expo, $payload, ['sound' => 'default', 'priority' => 'high', 'channelId' => self::CHANNEL_MESSAGES]);
    }

    /**
     * Send a test notice to every phone this person signed in on, and say what
     * happened to each: the one way to check push on a live server.
     *
     * @return array{fcm: array{configured: bool, problem: ?string}, devices: list<array{platform: string, kind: string, ok: ?bool, error: ?string}>}
     */
    public function test(User $user): array
    {
        $tokens = DevicePushToken::query()->where('user_id', $user->id)->get();
        $payload = [
            'type' => 'test',
            'title' => 'SmackChat',
            'body' => 'Push works on this phone.',
            'tag' => 'smack-test',
        ];

        $fcmTokens = $tokens->where('kind', DevicePushToken::FCM);
        $outcomes = $this->sendFcm($fcmTokens, $payload, 300, null, ['channelId' => self::CHANNEL_MESSAGES]);
        $configured = $fcmTokens->isEmpty() ? $this->fcmAccessToken() !== null : $outcomes !== [];

        $outcomes += $this->sendExpo($tokens->where('kind', DevicePushToken::EXPO), $payload, [
            'sound' => 'default',
            'priority' => 'high',
            'channelId' => self::CHANNEL_MESSAGES,
        ]);

        return [
            'fcm' => ['configured' => $configured, 'problem' => $configured ? null : $this->fcmProblem],
            'devices' => $tokens->map(function (DevicePushToken $token) use ($outcomes, $configured) {
                $outcome = $outcomes[$token->id] ?? null;

                return [
                    'platform' => $token->platform,
                    'kind' => $token->kind,
                    'ok' => match (true) {
                        $token->kind === DevicePushToken::VOIP => null,
                        $outcome !== null => $outcome['ok'],
                        default => false,
                    },
                    'error' => match (true) {
                        $token->kind === DevicePushToken::VOIP => null,
                        $token->kind === DevicePushToken::FCM && ! $configured => 'FCM is not set up on the server.',
                        $outcome === null || $outcome['ok'] => null,
                        default => implode(', ', $outcome['codes']),
                    },
                ];
            })->values()->all(),
        ];
    }

    /**
     * @param  array<int, int>  $exceptUserIds
     * @return Collection<int, DevicePushToken>|null
     */
    private function callTokens(Call $call, array $exceptUserIds): ?Collection
    {
        $call->loadMissing(['channel.workspace']);
        $channel = $call->channel;

        if (! $channel || ! $channel->workspace) {
            return null;
        }

        return DevicePushToken::query()
            ->whereIn('user_id', PushPayloads::channelAudience($channel))
            ->whereNotIn('user_id', $exceptUserIds)
            ->get();
    }

    /**
     * People who have a phone that can ring natively.
     *
     * @param  Collection<int, DevicePushToken>  $tokens
     * @return array<int, int>
     */
    private function ringableUserIds(Collection $tokens): array
    {
        return $tokens
            ->whereIn('kind', [DevicePushToken::VOIP, DevicePushToken::FCM])
            ->pluck('user_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Expo tokens, without the iPhones of people who have another way to ring. An
     * Android phone on Expo has no other token, whatever else its owner carries.
     *
     * @param  Collection<int, DevicePushToken>  $tokens
     * @param  array<int, int>  $userIds
     * @return Collection<int, DevicePushToken>
     */
    private function expoWithout(Collection $tokens, array $userIds): Collection
    {
        return $tokens
            ->where('kind', DevicePushToken::EXPO)
            ->filter(fn (DevicePushToken $token) => $token->platform === DevicePushToken::ANDROID || ! in_array($token->user_id, $userIds, true));
    }

    // ---------------------------------------------------------------- Expo

    /**
     * @param  Collection<int, DevicePushToken>  $tokens
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     * @return array<int, array{ok: bool, codes: list<string>}> per token id
     */
    private function sendExpo(Collection $tokens, array $payload, array $options): array
    {
        $outcomes = [];

        if ($tokens->isEmpty()) {
            return $outcomes;
        }

        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];
        $accessToken = config('services.expo.access_token');

        if (is_string($accessToken) && $accessToken !== '') {
            $headers['Authorization'] = 'Bearer '.$accessToken;
        }

        // Expo takes up to 100 messages per request and answers with one
        // ticket per message, in order.
        foreach ($tokens->values()->chunk(100) as $chunk) {
            $chunk = $chunk->values();
            $messages = $chunk->map(fn (DevicePushToken $token) => array_merge([
                'to' => $token->token,
                'title' => $payload['title'],
                'body' => $payload['body'],
                'data' => $payload,
            ], $options, $token->platform === DevicePushToken::ANDROID && isset($payload['tag'])
                // Android draws this one itself while the app is closed. The same tag
                // lets "Missed call" take the place of the ring in the tray.
                ? ['tag' => $payload['tag']]
                : []))->all();

            $response = $this->send(new Request('POST', self::EXPO_URL, $headers, json_encode($messages, JSON_UNESCAPED_UNICODE)));

            if (! $response || $response->getStatusCode() >= 300) {
                if ($response) {
                    Log::warning('Expo push failed.', ['status' => $response->getStatusCode()]);
                }

                foreach ($chunk as $token) {
                    $outcomes[$token->id] = ['ok' => false, 'codes' => [$response ? 'HTTP_'.$response->getStatusCode() : 'UNREACHABLE']];
                }

                continue;
            }

            $tickets = json_decode((string) $response->getBody(), true)['data'] ?? [];

            foreach ($chunk as $index => $token) {
                $ticket = $tickets[$index] ?? null;

                if (! is_array($ticket) || ($ticket['status'] ?? null) !== 'error') {
                    $outcomes[$token->id] = ['ok' => true, 'codes' => []];

                    continue;
                }

                $error = $ticket['details']['error'] ?? null;
                $outcomes[$token->id] = ['ok' => false, 'codes' => [is_string($error) ? $error : 'REJECTED']];
                Log::warning('Expo push rejected.', ['error' => $error]);

                if ($error === 'DeviceNotRegistered') {
                    $token->delete();
                }
            }
        }

        return $outcomes;
    }

    // ---------------------------------------------------------------- APNs

    /**
     * @param  Collection<int, DevicePushToken>  $tokens
     * @param  array<string, mixed>  $payload
     */
    private function sendVoip(Collection $tokens, array $payload, int $expiresAt, string $collapseId): void
    {
        if ($tokens->isEmpty()) {
            return;
        }

        $jwt = $this->apnsJwt();

        if ($jwt === null) {
            Log::debug('VoIP push skipped: APNs is not configured.');

            return;
        }

        $host = config('services.apns.production')
            ? 'https://api.push.apple.com'
            : 'https://api.sandbox.push.apple.com';
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);

        foreach ($tokens as $token) {
            $request = new Request('POST', $host.'/3/device/'.$token->token, [
                'authorization' => 'bearer '.$jwt,
                'apns-topic' => config('services.apns.bundle_id').'.voip',
                'apns-push-type' => 'voip',
                'apns-priority' => '10',
                'apns-expiration' => (string) $expiresAt,
                'apns-collapse-id' => $collapseId,
                'content-type' => 'application/json',
            ], $body, '2.0');

            $response = $this->send($request);

            if (! $response || $response->getStatusCode() === 200) {
                continue;
            }

            $status = $response->getStatusCode();
            $reason = json_decode((string) $response->getBody(), true)['reason'] ?? null;
            Log::warning('APNs push rejected.', ['status' => $status, 'reason' => $reason]);

            if ($status === 410 || in_array($reason, ['BadDeviceToken', 'Unregistered'], true)) {
                $token->delete();
            }

            if (in_array($reason, ['ExpiredProviderToken', 'InvalidProviderToken'], true)) {
                Cache::forget($this->apnsCacheKey());
            }
        }
    }

    /**
     * The provider token APNs wants: an ES256 JWT signed with the .p8 key.
     * Apple refuses a new one more often than every 20 minutes, so it is
     * kept for 50 (it is valid for 60).
     */
    private function apnsJwt(): ?string
    {
        $keyId = config('services.apns.key_id');
        $teamId = config('services.apns.team_id');
        $path = config('services.apns.key_path');
        $bundle = config('services.apns.bundle_id');

        if (! $keyId || ! $teamId || ! $bundle || ! is_string($path) || ! is_readable($path)) {
            return null;
        }

        return Cache::remember($this->apnsCacheKey(), 50 * 60, function () use ($keyId, $teamId, $path) {
            $key = openssl_pkey_get_private((string) file_get_contents($path));

            if ($key === false) {
                Log::warning('APNs key could not be read.');

                return null;
            }

            $input = $this->base64Url(json_encode(['alg' => 'ES256', 'kid' => $keyId]))
                .'.'.$this->base64Url(json_encode(['iss' => $teamId, 'iat' => time()]));

            if (! openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256)) {
                return null;
            }

            return $input.'.'.$this->base64Url(self::derToJose($der, 32));
        });
    }

    private function apnsCacheKey(): string
    {
        return 'native-push:apns-jwt:'.config('services.apns.key_id');
    }

    /**
     * openssl signs ECDSA as DER; a JWT wants r || s, each padded to the
     * curve size.
     */
    public static function derToJose(string $der, int $partLength): string
    {
        $offset = 2;

        if ((ord($der[1]) & 0x80) !== 0) {
            $offset += ord($der[1]) & 0x7F;
        }

        $parts = [];

        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $value = substr($der, $offset + 2, $length);
            $offset += 2 + $length;
            $value = ltrim($value, "\x00");
            $parts[] = str_pad($value, $partLength, "\x00", STR_PAD_LEFT);
        }

        return $parts[0].$parts[1];
    }

    // ----------------------------------------------------------------- FCM

    /**
     * Data only, no `notification` block, in the shape expo-notifications
     * reads on Android: `title` and `message` are drawn natively (even with
     * the app closed) on `channelId`, `tag` replaces an earlier notice with
     * the same tag, and `body` is the JSON the app sees as the notification's
     * data. The flat fields stay for the app's background task.
     *
     * @param  Collection<int, DevicePushToken>  $tokens
     * @param  array<string, mixed>  $payload
     * @param  array{channelId?: string, categoryId?: string, silent?: bool}  $display
     * @return array<int, array{ok: bool, status: ?int, codes: list<string>}> per token id; empty when nothing was sent
     */
    private function sendFcm(Collection $tokens, array $payload, ?int $ttl, ?string $collapseKey, array $display = []): array
    {
        if ($tokens->isEmpty()) {
            return [];
        }

        $accessToken = $this->fcmAccessToken();

        if ($accessToken === null) {
            Log::warning('FCM push skipped.', ['reason' => $this->fcmProblem]);

            return [];
        }

        $url = 'https://fcm.googleapis.com/v1/projects/'.$this->fcmProjectId().'/messages:send';
        // FCM data values must all be strings.
        $data = array_map(fn ($value) => match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => '',
            default => (string) $value,
        }, $payload);

        $silent = (bool) ($display['silent'] ?? false);
        $data = array_merge($data, array_filter([
            'title' => $silent ? '' : (string) ($payload['title'] ?? ''),
            'message' => $silent ? '' : (string) ($payload['body'] ?? ''),
            'body' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'channelId' => $display['channelId'] ?? null,
            'categoryId' => $display['categoryId'] ?? null,
        ], fn ($value) => $value !== null));
        $android = array_filter([
            'priority' => 'HIGH',
            'ttl' => $ttl !== null ? $ttl.'s' : null,
            'collapse_key' => $collapseKey,
        ], fn ($value) => $value !== null);

        $outcomes = [];

        foreach ($tokens as $token) {
            $body = json_encode(['message' => [
                'token' => $token->token,
                'data' => $data,
                'android' => $android,
            ]], JSON_UNESCAPED_UNICODE);

            $response = $this->send(new Request('POST', $url, [
                'Authorization' => 'Bearer '.$accessToken,
                'Content-Type' => 'application/json',
            ], $body));

            if (! $response) {
                $outcomes[$token->id] = ['ok' => false, 'status' => null, 'codes' => ['UNREACHABLE']];

                continue;
            }

            if ($response->getStatusCode() === 200) {
                $outcomes[$token->id] = ['ok' => true, 'status' => 200, 'codes' => []];

                continue;
            }

            $status = $response->getStatusCode();
            $error = json_decode((string) $response->getBody(), true)['error'] ?? [];
            $codes = array_values(collect($error['details'] ?? [])->pluck('errorCode')->filter()->all());
            Log::warning('FCM push rejected.', ['status' => $status, 'codes' => $codes]);
            $outcomes[$token->id] = ['ok' => false, 'status' => $status, 'codes' => $codes ?: [(string) ($error['status'] ?? 'HTTP_'.$status)]];

            $badToken = in_array('UNREGISTERED', $codes, true)
                || $status === 404
                || ($status === 400 && str_contains(strtolower((string) ($error['message'] ?? '')), 'registration token'));

            if ($badToken) {
                $token->delete();
            }

            if ($status === 401) {
                Cache::forget($this->fcmCacheKey());
            }
        }

        return $outcomes;
    }

    /**
     * An OAuth access token for FCM, from the service account JSON.
     */
    private function fcmAccessToken(): ?string
    {
        $this->fcmProblem = null;
        $path = $this->fcmCredentialsPath();

        if ($path === null) {
            $this->fcmProblem = 'FCM_PROJECT_ID or FCM_CREDENTIALS_PATH is not set.';

            return null;
        }

        if (! is_readable($path)) {
            $this->fcmProblem = 'The FCM key file is missing or unreadable at '.config('services.fcm.credentials_path').'.';

            return null;
        }

        $projectId = $this->fcmProjectId();

        if ($projectId === null) {
            $this->fcmProblem = 'FCM_PROJECT_ID is not set and the key file names no project.';

            return null;
        }

        $cached = Cache::get($this->fcmCacheKey());

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $credentials = json_decode((string) file_get_contents($path), true);

        if (! is_array($credentials) || empty($credentials['client_email']) || empty($credentials['private_key'])) {
            $this->fcmProblem = 'The FCM key file is not a service account key.';
            Log::warning($this->fcmProblem);

            return null;
        }

        $tokenUri = $credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        $now = time();
        $input = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
            .'.'.$this->base64Url(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => self::FCM_SCOPE,
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));
        $key = openssl_pkey_get_private($credentials['private_key']);

        if ($key === false || ! openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            $this->fcmProblem = 'The FCM service account key could not sign.';
            Log::warning($this->fcmProblem);

            return null;
        }

        $response = $this->send(new Request('POST', $tokenUri, [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $input.'.'.$this->base64Url($signature),
        ])));

        if (! $response || $response->getStatusCode() !== 200) {
            $this->fcmProblem = $response
                ? 'Google refused the FCM key (HTTP '.$response->getStatusCode().'). Is it for project '.$projectId.'?'
                : 'The server could not reach oauth2.googleapis.com.';
            Log::warning('FCM access token request failed.', ['status' => $response?->getStatusCode()]);

            return null;
        }

        $body = json_decode((string) $response->getBody(), true);
        $accessToken = $body['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            $this->fcmProblem = 'Google returned no FCM access token.';

            return null;
        }

        Cache::put($this->fcmCacheKey(), $accessToken, max(60, (int) ($body['expires_in'] ?? 3600) - 300));

        return $accessToken;
    }

    /** `FCM_CREDENTIALS_PATH`; a relative path is taken from the app root. */
    private function fcmCredentialsPath(): ?string
    {
        $path = config('services.fcm.credentials_path');

        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        $path = trim($path);

        return str_starts_with($path, '/') ? $path : base_path($path);
    }

    /** `FCM_PROJECT_ID`, or the `project_id` inside the service account key. */
    private function fcmProjectId(): ?string
    {
        $projectId = config('services.fcm.project_id');

        if (is_string($projectId) && trim($projectId) !== '') {
            return trim($projectId);
        }

        $path = $this->fcmCredentialsPath();

        if ($path === null || ! is_readable($path)) {
            return null;
        }

        $fromKey = json_decode((string) file_get_contents($path), true)['project_id'] ?? null;

        return is_string($fromKey) && $fromKey !== '' ? $fromKey : null;
    }

    private function fcmCacheKey(): string
    {
        return 'native-push:fcm-token:'.$this->fcmProjectId();
    }

    // ---------------------------------------------------------------- HTTP

    private function send(Request $request): ?ResponseInterface
    {
        try {
            return $this->client()->sendRequest($request);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function client(): ClientInterface
    {
        return $this->http ??= new Client([
            'timeout' => 10,
            'connect_timeout' => 5,
        ]);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
