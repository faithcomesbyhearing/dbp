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
    | missing_token_keys: temporary list of API keys (comma-separated key
    | values) whose clients do not send social_provider_token yet. A social
    | sign-in without a token is accepted the old way only from these keys
    | (logged as a warning); every other caller gets 401. A token that is sent
    | is always verified, also from a listed key. Remove a key once its client
    | sends the token: only a configuration change is needed. Empty means none.
    |
    | client_ids: comma-separated audiences our apps use (Google OAuth client
    | ids for iOS, Android and web; Apple bundle id and services id). A
    | provider without configuration rejects every token.
    |
    */

    'verify'               => env('SOCIAL_SIGNIN_VERIFY', true),
    'missing_token_keys'   => env('SOCIAL_SIGNIN_MISSING_TOKEN_KEYS', ''),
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
