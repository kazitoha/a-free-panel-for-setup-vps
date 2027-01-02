<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $plain = $request->bearerToken() ?: (string) $request->header('X-API-Key', '');

        if ($plain === '') {
            return response()->json(['ok' => false, 'message' => 'Missing API token. Use Authorization: Bearer <token> or X-API-Key.'], 401);
        }

        $token = ApiToken::findByToken($plain);

        if ($token === null) {
            return response()->json(['ok' => false, 'message' => 'Invalid or expired API token.'], 401);
        }

        foreach ($scopes as $scope) {
            if (! $token->hasScope($scope)) {
                return response()->json(['ok' => false, 'message' => "The token is missing the {$scope} scope."], 403);
            }
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill([
                'last_used_at' => now(),
                'last_used_ip' => $request->ip(),
            ])->saveQuietly();
        }

        $request->attributes->set('api_token', $token);

        return $next($request);
    }
}
