<?php

namespace App\Http\Middleware;

use App\Services\Security\PanelSecurity;
use App\Services\Support\ActivityLogger;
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

        if ($security->allowedIps() === [] || $this->isServerOriginated($request->ip())) {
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

    /**
     * Requests the server makes to itself (the panel's own uptime check and
     * local health probes) must never be blocked by the allowlist, otherwise
     * enabling it makes the panel report itself as down.
     */
    private function isServerOriginated(?string $ip): bool
    {
        if ($ip === null || $ip === '') {
            return false;
        }

        if ($ip === '::1' || str_starts_with($ip, '127.')) {
            return true;
        }

        return in_array($ip, $this->serverAddresses(), true);
    }

    /**
     * @return list<string>
     */
    private function serverAddresses(): array
    {
        $hostname = gethostname();

        if ($hostname === false || $hostname === '') {
            return [];
        }

        $addresses = [];

        foreach ((array) @gethostbynamel($hostname) as $address) {
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        foreach ((array) @dns_get_record($hostname, DNS_AAAA) as $record) {
            if (is_array($record) && isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }
}
