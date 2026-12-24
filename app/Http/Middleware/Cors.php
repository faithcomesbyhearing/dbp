<?php

namespace App\Http\Middleware;

use \Closure;
use \Illuminate\Http\Request;

class Cors
{
    /**
     * 109978: v2 paths switched off by 98969. OPTIONS on them goes on to the
     * route, which returns 410 Gone, as every other method there does.
     */
    private const V2_GONE_PATHS = [
        'users/login',
        'users/user',
    ];

    /**
     * Handle an incoming request.
     *
     * @param  Request $request
     * @param  Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        if ($request->getMethod() === 'OPTIONS' && !$request->is(...self::V2_GONE_PATHS)) {
            return response(['OK'], 204)->withHeaders([
                'Access-Control-Allow-Origin'      => '*',
                'Access-Control-Allow-Methods'     => 'GET, POST, PUT, OPTIONS, DELETE',
                'Access-Control-Allow-Credentials' => true,
                'Access-Control-Allow-Headers'     => 'DNT,User-Agent,X-Requested-With,If-Modified-Since,Cache-Control,Content-Type,Range',
                'Access-Control-Max-Age'           => 1728000,
                'Content-type'                     => 'text/plain; charset=utf-8',
                'Content-Length'                   => 0
            ]);
        }

        $response = $next($request);
        $response->headers->set('Access-Control-Allow-Methods', 'HEAD, GET, POST, PUT, PATCH, DELETE');
        $response->headers->set('Access-Control-Allow-Headers', '*');
        $response->headers->set('Access-Control-Allow-Origin', '*');

        return $response;
    }
}
