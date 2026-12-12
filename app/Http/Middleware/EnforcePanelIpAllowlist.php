<?php

namespace App\Http\Middleware;

use App\Services\ActivityLogger;
use App\Services\PanelSecurity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforcePanelIpAllowlist
{
    public function __construct(
        private PanelSecurity $security,
        private ActivityLogger $activity,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $security = $this->security;

        if ($security->allowedIps() === []) {
            return $next($request);
        }

        if ($security->isAllowed($request->ip())) {
            return $next($request);
        }

        $this->activity->log(
            'security.ip_blocked',
            'Blocked '.$request->ip().' from '.$request->method().' '.$request->path(),
            ['ip' => $request->ip(), 'url' => $request->fullUrl()],
            actor: 'guest',
        );

        abort(403, 'Your IP address is not allowed to access this panel.');
    }
}
