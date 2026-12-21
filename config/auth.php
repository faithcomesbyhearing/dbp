<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option controls the default authentication "guard" and password
    | reset options for your application. You may change these defaults
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard'     => 'web',
        'passwords' => 'users',
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | here which uses session storage and the Eloquent user provider.
    |
    | All authentication drivers have a user provider. This defines how the
    | users are actually retrieved out of your database or other storage
    | mechanisms used by this application to persist your user's data.
    |
    | Supported: "session", "token"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        'api' => [
            'driver' => 'token',
            'provider' => 'users',
            'hash' => true,
        ],

        'tokens' => [
            'driver' => 'tokens',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication drivers have a user provider. This defines how the
    | users are actually retrieved out of your database or other storage
    | mechanisms used by this application to persist your user's data.
    |
    | If you have multiple user tables or models you may configure multiple
    | sources which represent each model / table. These sources may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model'  => App\Models\User\User::class,
        ],

    ],

    'compat_users' => [
        'api_keys' => [
            'bibleis' => env('BIBLEIS_KEYS'),
            'gideons' => env('GIDEONS_KEYS'),
            'user_data_access' => env('USER_DATA_ACCESS_KEYS', ''),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User token grace list
    |--------------------------------------------------------------------------
    |
    | API keys (comma-separated key values) that may make one call without the
    | user token of the user it works on, until their client sends the token.
    | Each scope covers one call only. Remove a key to end its grace.
    | Empty means no grace. Email and password never change through it.
    |
    */

    'user_token_grace' => [
        'profile_update' => env('USER_TOKEN_GRACE_PROFILE_UPDATE_KEYS', ''),
        'account_link'   => env('USER_TOKEN_GRACE_ACCOUNT_LINK_KEYS', ''),
        'account_unlink' => env('USER_TOKEN_GRACE_ACCOUNT_UNLINK_KEYS', ''),
        'account_read'   => env('USER_TOKEN_GRACE_ACCOUNT_READ_KEYS', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Unverified account link (no provider token)
    |--------------------------------------------------------------------------
    |
    | API keys (comma-separated key values) whose account link without the
    | user's token (account_link grace list) needs no provider token, because
    | their client never sends one: only the old Bible.is app's key, until the
    | app retires. A key must be on the account_link grace list too. A provider
    | token that is sent is still verified. Every other key on the account_link
    | grace list must send a provider token the provider confirms for the
    | user's email. Empty means none.
    |
    | The old Bible.is app's exceptions all end together by emptying:
    | SOCIAL_SIGNIN_MISSING_TOKEN_KEYS, USER_TOKEN_GRACE_PROFILE_UPDATE_KEYS,
    | USER_TOKEN_GRACE_ACCOUNT_LINK_KEYS, USER_TOKEN_GRACE_ACCOUNT_UNLINK_KEYS,
    | USER_TOKEN_GRACE_ACCOUNT_READ_KEYS and the list below (or removing the
    | app's key from each).
    |
    */

    'account_link_unverified' => env('USER_TOKEN_GRACE_ACCOUNT_LINK_UNVERIFIED_KEYS', ''),

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | You may specify multiple password reset configurations if you have more
    | than one user table or model in the application and you want to have
    | separate password reset settings based on the specific user types.
    |
    | The expire time is the number of minutes that the reset token should be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table'    => 'password_resets',
            'expire'   => (int) env('PASSWORD_RESET_EXPIRE_MINUTES', 60),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Sign-in and password-reset limits
    |--------------------------------------------------------------------------
    |
    | signin_limit: after max_failed_attempts failed email sign-ins for one
    | account, further attempts for that account get 429 for lockout_minutes,
    | whatever the IP. A successful sign-in clears the count.
    |
    | password_reset_limit: reset emails a single email address and a single
    | IP may request within decay_minutes; more requests get 429.
    |
    | Values below 1 fall back to the defaults shown here.
    |
    */

    'signin_limit' => [
        'max_failed_attempts' => (int) env('SIGNIN_MAX_FAILED_ATTEMPTS', 10),
        'lockout_minutes'     => (int) env('SIGNIN_LOCKOUT_MINUTES', 15),
    ],

    'password_reset_limit' => [
        'max_requests_per_email' => (int) env('PASSWORD_RESET_MAX_REQUESTS_PER_EMAIL', 3),
        'max_requests_per_ip'    => (int) env('PASSWORD_RESET_MAX_REQUESTS_PER_IP', 20),
        'decay_minutes'          => (int) env('PASSWORD_RESET_DECAY_MINUTES', 60),
    ],

];
