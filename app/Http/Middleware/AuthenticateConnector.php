<?php

namespace App\Http\Middleware;

use App\Models\AttendanceConnector;
use App\Services\ConnectorTokens;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets an office's connector in with its token, from the one PC the token is locked to.
 */
class AuthenticateConnector
{
    public function __construct(private ConnectorTokens $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $connector = $this->tokens->find($request->bearerToken());
        if ($connector === null) {
            return response()->json(['message' => 'This office token is not valid any more.'], 401);
        }

        $installation = (string) $request->header('X-Connector-Install');
        if (! preg_match('/^[A-Za-z0-9_-]{4,64}$/', $installation)) {
            return response()->json(['message' => 'The connector did not say which computer it is on.'], 422);
        }

        if ($connector->installation_id === null) {
            // Only one computer can win, even when two try at once.
            AttendanceConnector::query()
                ->whereKey($connector->id)
                ->whereNull('installation_id')
                ->update(['installation_id' => $installation]);
            $connector->refresh();
        }

        if (! hash_equals((string) $connector->installation_id, $installation)) {
            return response()->json(['message' => 'This token is locked to another computer.'], 409);
        }

        $request->attributes->set('connector', $connector);

        return $next($request);
    }
}
