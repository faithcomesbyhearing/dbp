<?php

namespace App\Http\Middleware;

use App\Services\Http\RateLimitWhitelist;
use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;

class ThrottleRequestsWithWhitelist extends ThrottleRequests
{
    /**
     * Handle an incoming request.
     *
     * Bypasses rate limiting for IPs listed in IP_TRUSTED_NO_RATE_LIMIT (see RateLimitWhitelist).
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  int|string  $maxAttempts
     * @param  float|int  $decayMinutes
     * @param  string  $prefix
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \Illuminate\Http\Exceptions\ThrottleRequestsException
     */
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
    {
        if (app(RateLimitWhitelist::class)->allows($request)) {
            return $next($request);
        }

        return parent::handle($request, $next, $maxAttempts, $decayMinutes, $prefix);
    }
}
