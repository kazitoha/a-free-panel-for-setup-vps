<?php

namespace App\Http\Middleware;

use App\Services\Security\ActiveSessions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TrackPanelSession
{
    public function __construct(private ActiveSessions $sessions) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $sessionId = (string) $request->session()->getId();

        if ($this->sessions->isRevoked($sessionId)) {
            auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $next($request);
        }

        $this->sessions->touch($user);

        return $next($request);
    }
}
