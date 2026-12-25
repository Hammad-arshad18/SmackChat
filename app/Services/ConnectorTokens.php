<?php

namespace App\Services;

use App\Models\AttendanceConnector;
use App\Models\Office;
use App\Models\User;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Signature\Algorithm\HS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Throwable;

/**
 * Office tokens for the SmackChat Connector: JWTs that never expire.
 *
 * Because they have no `exp`, every use looks the `jti` up here, so cancelling one works at
 * once. The token opens only `/api/connector/*`; it is not a sign-in.
 */
class ConnectorTokens
{
    private const AUDIENCE = 'smackchat-connector';

    public function __construct(private Encrypter $encrypter) {}

    /**
     * A new token for the office. The one before it stops working.
     *
     * @param  bool  $newServer  The office has a different BioTime installation from before.
     * @return array{connector: AttendanceConnector, token: string}
     */
    public function issue(Office $office, User $by, bool $newServer = false): array
    {
        return DB::transaction(function () use ($office, $by, $newServer) {
            Office::query()->whereKey($office->id)->lockForUpdate()->first();
            $before = $office->connectors()->latest('id')->first();
            $this->cancel($office);

            $connector = $office->connectors()->create([
                'workspace_id' => $office->workspace_id,
                // The same BioTime under a new token, so its old punches are not saved twice.
                'biotime_server_id' => $newServer ? null : $before?->biotime_server_id,
                'created_by' => $by->id,
                'jti' => Str::random(40),
                'hint' => '',
            ]);

            $token = $this->sign([
                'iss' => rtrim((string) config('app.url'), '/'),
                'aud' => self::AUDIENCE,
                'sub' => 'connector:'.$connector->id,
                'workspace' => $connector->workspace_id,
                'office' => $connector->office_id,
                'jti' => $connector->jti,
                'iat' => now()->getTimestamp(),
            ]);
            $connector->update(['hint' => substr($token, -4)]);

            return ['connector' => $connector, 'token' => $token];
        });
    }

    public function cancel(Office $office): void
    {
        $office->connectors()->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** The live connector a token belongs to, or null for anything else. */
    public function find(?string $token): ?AttendanceConnector
    {
        if ($token === null || strlen($token) > 2000) {
            return null;
        }

        try {
            $jws = (new CompactSerializer)->unserialize($token);
            // The algorithm is ours to choose, never the token's.
            if ($jws->getSignature(0)->getProtectedHeader() !== ['alg' => 'HS256', 'typ' => 'JWT']
                || ! (new JWSVerifier($this->algorithms()))->verifyWithKey($jws, $this->key(), 0)) {
                return null;
            }

            $claims = json_decode((string) $jws->getPayload(), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($claims) || ($claims['aud'] ?? null) !== self::AUDIENCE || ! is_string($claims['jti'] ?? null)) {
            return null;
        }

        $connector = AttendanceConnector::query()
            ->with(['office', 'workspace', 'server'])
            ->where('jti', $claims['jti'])
            ->whereNull('revoked_at')
            ->first();

        return $connector && ($claims['sub'] ?? null) === 'connector:'.$connector->id ? $connector : null;
    }

    /** @param  array<string, mixed>  $claims */
    private function sign(array $claims): string
    {
        $jws = (new JWSBuilder($this->algorithms()))
            ->create()
            ->withPayload(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))
            ->addSignature($this->key(), ['alg' => 'HS256', 'typ' => 'JWT'])
            ->build();

        return (new CompactSerializer)->serialize($jws, 0);
    }

    private function algorithms(): AlgorithmManager
    {
        return new AlgorithmManager([new HS256]);
    }

    /** Its own key, drawn from APP_KEY, so a token cannot be mistaken for anything else we sign. */
    private function key(): JWK
    {
        $key = hash_hkdf('sha256', $this->encrypter->getKey(), 32, 'smackchat-connector-token-v1');

        return new JWK(['kty' => 'oct', 'k' => rtrim(strtr(base64_encode($key), '+/', '-_'), '=')]);
    }
}
