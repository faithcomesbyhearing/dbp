<?php

namespace App\Http;

use App\Http\Middleware\Cors;
use Illuminate\Foundation\Http\Kernel as HttpKernel;

// Middleware
use \Illuminate\Foundation\Http\Middleware\CheckForMaintenanceMode;
use \Illuminate\Foundation\Http\Middleware\ValidatePostSize;
use \App\Http\Middleware\TrimStrings;
use \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use \App\Http\Middleware\TrustProxies;
use \App\Http\Middleware\EncryptCookies;
use \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use \Illuminate\Session\Middleware\StartSession;
use \Illuminate\View\Middleware\ShareErrorsFromSession;
use \Illuminate\Routing\Middleware\SubstituteBindings;
use \App\Http\Middleware\VerifyCsrfToken;
use \App\Http\Middleware\APIVersion;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array
     */
    protected $middleware = [
        TrustProxies::class,
        CheckForMaintenanceMode::class,
        ValidatePostSize::class,
        TrimStrings::class,
        ConvertEmptyStringsToNull::class,
        Cors::class
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array
     */
    protected $middlewareGroups = [
        'web' => [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            SubstituteBindings::class,
            VerifyCsrfToken::class,
        ],
        'api' => [
            ApiVersion::class,
            'throttle:1500,5',
            'bindings'
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array
     */
    protected $routeMiddleware = [
        'auth'                    => \App\Http\Middleware\Authenticate::class,
        'auth.basic'              => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'bindings'                => \Illuminate\Routing\Middleware\SubstituteBindings::class,
        'cache.headers'           => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can'                     => \Illuminate\Auth\Middleware\Authorize::class,
        'guest'                   => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'signed'                  => \Illuminate\Routing\Middleware\ValidateSignature::class,
        'throttle'                => \App\Http\Middleware\ThrottleRequestsWithWhitelist::class,
        'verified'                => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'APIToken'                => \App\Http\Middleware\APIToken::class,
        'AccessControl'           => \App\Http\Middleware\AccessControl::class,
        'UserDataAccess'          => \App\Http\Middleware\UserDataAccess::class,
        'UserDataAuditLog'        => \App\Http\Middleware\UserDataAuditLog::class,
        'UserTokenOwner'          => \App\Http\Middleware\UserTokenOwner::class,
        'localize'                => \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRoutes::class,
        'localizationRedirect'    => \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
        'localeSessionRedirect'   => \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
        'localeCookieRedirect'    => \Mcamara\LaravelLocalization\Middleware\LocaleCookieRedirect::class,
        'localeViewPath'          => \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class
    
    ];

    /**
     * The priority-sorted list of middleware.
     *
     * This forces the listed middleware to always be in the given order.
     *
     * @var array
     */
    protected $middlewarePriority = [
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \App\Http\Middleware\Authenticate::class,
        \Illuminate\Session\Middleware\AuthenticateSession::class,
        \Illuminate\Routing\Middleware\SubstituteBindings::class,
        \Illuminate\Auth\Middleware\Authorize::class,
    ];
}
