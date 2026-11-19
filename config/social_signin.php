<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Social sign-in provider token verification
    |--------------------------------------------------------------------------
    |
    | A social sign-in (POST /login with social_provider_id) must carry the
    | provider's own token in social_provider_token: the Google ID token, the
    | Apple identity token, or the Facebook access token / Limited Login token.
    | The API checks with the provider that the token was issued to our app for
    | the given social_provider_user_id before it signs the user in.
    |
    | verify: turns the check on. When false, social sign-in works as before
    | the check existed (the provider user id is trusted).
    |
    | allow_missing_token: emergency switch only. When true, a sign-in without
    | a token is accepted the old way (logged as a warning); a token that is
    | sent is still verified. Leave it false.
    |
    | client_ids: comma-separated audiences our apps use (Google OAuth client
    | ids for iOS, Android and web; Apple bundle id and services id). A
    | provider without configuration rejects every token.
    |
    */

    'verify'               => env('SOCIAL_SIGNIN_VERIFY', true),
    'allow_missing_token'  => env('SOCIAL_SIGNIN_ALLOW_MISSING_TOKEN', false),
    'http_timeout_seconds' => (int) env('SOCIAL_SIGNIN_HTTP_TIMEOUT', 5),
    'jwks_cache_minutes'   => (int) env('SOCIAL_SIGNIN_JWKS_CACHE_MINUTES', 360),

    'google' => [
        'client_ids' => env('SOCIAL_SIGNIN_GOOGLE_CLIENT_IDS', ''),
    ],

    'apple' => [
        'client_ids' => env('SOCIAL_SIGNIN_APPLE_CLIENT_IDS', ''),
    ],

    'facebook' => [
        'app_id'     => env('SOCIAL_SIGNIN_FACEBOOK_APP_ID', ''),
        'app_secret' => env('SOCIAL_SIGNIN_FACEBOOK_APP_SECRET', ''),
    ],

];
