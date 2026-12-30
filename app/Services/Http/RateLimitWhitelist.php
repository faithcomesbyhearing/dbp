<?php

namespace App\Services\Http;

use Illuminate\Http\Request;

/**
 * The trusted peers (IP_TRUSTED_NO_RATE_LIMIT) whose requests skip the per-IP rate limits: proxy
 * servers such as live.bible.is, which call the API from their own server for all their users.
 */
class RateLimitWhitelist
{
    /**
     * Whether the request comes from a trusted peer.
     */
    public function allows(Request $request): bool
    {
        return $this->isIpWhitelisted($this->resolvePeerIp($request));
    }

    /**
     * Resolve the client IP used for whitelist matching.
     *
     * The API runs behind an AWS Application Load Balancer, so REMOTE_ADDR is the
     * ALB's private IP, not the upstream (live.bible.is) proxy. The ALB appends the
     * IP of the connection it received to the END of X-Forwarded-For, so the
     * right-most entry is the address the ALB actually observed — a value a client
     * cannot forge (anything a client puts in X-Forwarded-For is pushed left when the
     * ALB appends the real source).
     *
     * With TrustProxies set to '*', Laravel trusts only the immediate peer
     * (REMOTE_ADDR), so $request->ip() is the right-most untrusted X-Forwarded-For
     * entry, i.e. the same ALB-appended address, not the left-most one. For
     * unauthenticated requests the parent ThrottleRequests keys the rate-limit
     * counter on $request->ip() (signed-in users are keyed on their user
     * identifier instead), so a forged left-most value does not change the
     * counter key.
     *
     * This method reads that right-most entry from the raw header for whitelist
     * matching, so the exemption check stays tied to the ALB-appended address
     * regardless of the proxy-trust setting. When X-Forwarded-For is absent
     * (e.g. local/direct requests) we fall back to REMOTE_ADDR.
     *
     * @param \Illuminate\Http\Request $request The incoming HTTP request.
     * @return string|null The resolved client IP address, or null if it cannot be determined.
     */
    private function resolvePeerIp(Request $request): ?string
    {
        $forwarded = $request->server('HTTP_X_FORWARDED_FOR');

        if (!empty($forwarded)) {
            $entries = explode(',', $forwarded);
            $edge_ip = trim(end($entries)); // right-most entry = appended by the AWS ALB

            if (filter_var($edge_ip, FILTER_VALIDATE_IP) !== false) {
                return $edge_ip;
            }
        }

        return $request->server('REMOTE_ADDR');
    }

    /**
     * Check if the given IP address is in the trusted no-rate-limit whitelist.
     *
     * @param string|null $ip The IP address to check.
     * @return bool True if the IP is whitelisted, false otherwise.
     */
    private function isIpWhitelisted(?string $ip): bool
    {
        if (empty($ip)) {
            return false;
        }

        $trusted_ips = config('app.ip_trusted_no_rate_limit');

        if ($trusted_ips === null || trim((string) $trusted_ips) === '') {
            return false;
        }

        $allowed_ips = array_map('trim', explode(',', $trusted_ips));

        return in_array($ip, $allowed_ips, true);
    }
}
