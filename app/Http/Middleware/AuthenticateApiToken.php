<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;

class AuthenticateApiToken
{
    /** Use as api.token for reading, api.token:write for endpoints that change data. */
    public function handle(Request $request, Closure $next, ?string $ability = null)
    {
        $plain = $request->bearerToken() ?: (string) $request->header('X-API-Key', '');
        $token = ApiToken::findByPlaintext(trim($plain));

        if (! $token) {
            return response()->json([
                'message' => 'Unauthorized. Provide a valid Bearer token or X-API-Key header.',
            ], 401);
        }

        if ($ability === 'write' && ! $token->can_write) {
            return response()->json([
                'message' => 'This token is read-only. An administrator can turn on write access under Webhooks & API.',
            ], 403);
        }

        if (! $token->last_used_at || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        $request->attributes->set('api_token', $token);

        return $next($request);
    }
}
