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
    ],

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
            'expire'   => 60,
        ],
    ],

];
