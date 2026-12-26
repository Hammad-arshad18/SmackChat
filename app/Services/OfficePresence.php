<?php

namespace App\Services;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\OfficeNetwork;
use Illuminate\Validation\ValidationException;

/**
 * Decides whether a person is at the place the owner approved: inside the GPS
 * radius, on the office network, or both, as `location_mode` says.
 *
 * A browser cannot read the Wi-Fi name, so "office Wi-Fi" means the public IP
 * that Wi-Fi reaches us from.
 *
 * A refusal under the `location` key with no coordinates in the request is the
 * client's cue to ask the device for its position and send again.
 */
class OfficePresence
{
    public const LOCATION = 'location';

    public const NETWORK = 'network';

    public const EITHER = 'either';

    public const BOTH = 'both';

    public const MODES = [self::EITHER, self::LOCATION, self::NETWORK, self::BOTH];

    /**
     * @param  array{latitude?: mixed, longitude?: mixed, accuracy?: mixed}|null  $location
     * @return array{latitude?: float, longitude?: float, ip?: string|null}|null what was verified, for the record
     */
    public function check(Workspace $workspace, ?array $location, ?string $clientIp, string $verb): ?array
    {
        $ip = $this->safeIp($clientIp);

        if (! $workspace->location_restricted) {
            return $ip ? ['ip' => $ip] : null;
        }

        $mode = $this->mode($workspace);
        $hasPlace = $workspace->location_latitude !== null && $workspace->location_longitude !== null;
        $ranges = OfficeNetwork::normalize($workspace->location_allowed_ips);

        if (! $hasPlace && (in_array($mode, [self::LOCATION, self::BOTH], true) || $ranges === [])) {
            $this->refuse('location', 'This workspace has presence check turned on, but no approved place is set yet.');
        }

        if ($ranges === [] && in_array($mode, [self::NETWORK, self::BOTH], true)) {
            $this->refuse('network', 'This workspace has presence check turned on, but no office network IPs are set yet.');
        }

        $onNetwork = OfficeNetwork::allows($ip, $ranges);

        if ($onNetwork && in_array($mode, [self::NETWORK, self::EITHER], true)) {
            return ['ip' => $ip];
        }

        $needsNetwork = in_array($mode, [self::NETWORK, self::BOTH], true) || ! $hasPlace;
        if (! $onNetwork && $needsNetwork) {
            $this->refuse('network', 'Join the office network to '.$verb.'. Your connection is not on an approved IP.');
        }

        $point = $this->insideRadius($workspace, $location, $verb, $mode === self::EITHER);

        return [...$point, 'ip' => $ip];
    }

    /**
     * Sign-in is for the whole account, so someone in two guarded offices only
     * has to be at one of them. The owner is never held back: a changed office
     * IP would otherwise lock out the one person who can correct it. An office
     * that punches only at the machine does not ask for the place at all.
     */
    public function assertMaySignIn(User $user, ?array $location, ?string $clientIp): void
    {
        $guarded = $user->workspaces()
            ->wherePivot('role', '!=', WorkspaceMember::OWNER)
            ->where('location_restricted', true)
            ->where('location_guards_login', true)
            ->get();
        $refusal = null;

        if ($guarded->every(fn (Workspace $workspace) => $workspace->officeOf($user)?->machineOnly())) {
            return;
        }

        foreach ($guarded as $workspace) {
            try {
                $this->check($workspace, $location, $clientIp, 'sign in');

                return;
            } catch (ValidationException $exception) {
                // Prefer the refusal that sharing a location could still solve.
                if ($refusal === null || isset($exception->errors()['location'])) {
                    $refusal = $exception;
                }
            }
        }

        if ($refusal !== null) {
            throw $refusal;
        }
    }

    public function maySignIn(User $user, ?array $location, ?string $clientIp): bool
    {
        try {
            $this->assertMaySignIn($user, $location, $clientIp);
        } catch (ValidationException) {
            return false;
        }

        return true;
    }

    /**
     * Joining with a new account signs the person in, so it follows the same
     * rule for the office they are joining. Nobody has placed them yet, so that
     * is the first one.
     */
    public function assertMayJoin(Workspace $workspace, ?array $location, ?string $clientIp): void
    {
        if ($workspace->location_guards_login && ! $workspace->firstOffice()?->machineOnly()) {
            $this->check($workspace, $location, $clientIp, 'join this workspace');
        }
    }

    public function mode(Workspace $workspace): string
    {
        return in_array($workspace->location_mode, self::MODES, true) ? $workspace->location_mode : self::BOTH;
    }

    public function safeIp(?string $ip): ?string
    {
        if (! is_string($ip) || $ip === '') {
            return null;
        }

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    /**
     * @return array{latitude: float, longitude: float}
     */
    private function insideRadius(Workspace $workspace, ?array $location, string $verb, bool $networkWouldDo): array
    {
        $latitude = $location['latitude'] ?? null;
        $longitude = $location['longitude'] ?? null;

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            $this->refuse('location', $networkWouldDo
                ? 'Join the office network or share your location to '.$verb.'.'
                : 'Share your location to '.$verb.'.');
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            $this->refuse('location', 'Those coordinates are not valid.');
        }

        $radius = max(1, (int) ($workspace->location_radius_m ?? 250));
        $distance = $this->distanceInMeters(
            $latitude,
            $longitude,
            (float) $workspace->location_latitude,
            (float) $workspace->location_longitude,
        );

        if ($distance > $radius) {
            $message = 'You are about '.$this->metres($distance).' away from the approved location. The limit is '.$this->metres($radius).'.';
            $accuracy = $location['accuracy'] ?? null;

            if (is_numeric($accuracy) && (float) $accuracy > $radius) {
                $message .= ' This device only knows its position to within '.$this->metres((float) $accuracy).', so turn on Wi‑Fi or precise location and try again.';
            } elseif ($networkWouldDo) {
                $message .= ' You can also join the office network.';
            }

            $this->refuse('location', $message);
        }

        return ['latitude' => $latitude, 'longitude' => $longitude];
    }

    private function metres(float $distance): string
    {
        return $distance >= 1000
            ? number_format($distance / 1000, 1).' km'
            : round($distance).' m';
    }

    private function distanceInMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earth = 6371000;
        $latFrom = deg2rad($lat1);
        $latTo = deg2rad($lat2);
        $deltaLat = deg2rad($lat2 - $lat1);
        $deltaLon = deg2rad($lon2 - $lon1);
        $a = sin($deltaLat / 2) ** 2 + cos($latFrom) * cos($latTo) * sin($deltaLon / 2) ** 2;

        return 2 * $earth * asin(min(1, sqrt($a)));
    }

    private function refuse(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
