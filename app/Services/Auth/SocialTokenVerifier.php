<?php

namespace App\Services\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

/**
 * Checks with the provider that a social sign-in token was issued to our app for the given
 * provider user id.
 *
 * Google and Apple send an OpenID Connect ID token (JWT, RS256); Facebook sends either a
 * classic access token (checked with the Graph debug_token call) or, from iOS Limited Login,
 * an OpenID Connect token. Anything that cannot be confirmed returns null: unknown providers,
 * providers without configuration, bad tokens and provider errors or timeouts (fail closed).
 * The token itself is never logged.
 */
class SocialTokenVerifier
{
    public const GOOGLE_JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';
    public const APPLE_JWKS_URL = 'https://appleid.apple.com/auth/keys';
    public const FACEBOOK_JWKS_URL = 'https://limited.facebook.com/.well-known/oauth/openid/jwks/';
    public const FACEBOOK_GRAPH_URL = 'https://graph.facebook.com';

    private const GOOGLE_ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];
    private const APPLE_ISSUERS = ['https://appleid.apple.com'];
    private const FACEBOOK_ISSUERS = ['https://www.facebook.com'];

    private const ALGORITHM = 'RS256';
    private const LEEWAY_SECONDS = 60;

    /**
     * @return array{sub: string, email: ?string}|null the confirmed provider user id and the
     *         email the provider confirmed (null when it did not), or null when not confirmed
     */
    public function verify(string $provider, ?string $token, string $provider_user_id): ?array
    {
        $provider = strtolower(trim($provider));
        if ($token === null || trim($token) === '' || $provider_user_id === '') {
            return null;
        }

        try {
            switch ($provider) {
                case 'google':
                    return $this->verifyJwt(
                        'google',
                        $token,
                        $provider_user_id,
                        self::GOOGLE_JWKS_URL,
                        self::GOOGLE_ISSUERS,
                        $this->configuredList('social_signin.google.client_ids')
                    );
                case 'apple':
                    return $this->verifyJwt(
                        'apple',
                        $token,
                        $provider_user_id,
                        self::APPLE_JWKS_URL,
                        self::APPLE_ISSUERS,
                        $this->configuredList('social_signin.apple.client_ids')
                    );
                case 'facebook':
                    return $this->verifyFacebook($token, $provider_user_id);
                default:
                    $this->logRejected($provider, 'provider not supported');
                    return null;
            }
        } catch (Throwable $exception) {
            $this->logRejected($provider, $this->describe($exception));
            return null;
        }
    }

    private function verifyFacebook(string $token, string $provider_user_id): ?array
    {
        $app_id = trim((string) config('social_signin.facebook.app_id'));
        if ($app_id === '') {
            $this->logRejected('facebook', 'app id not configured');
            return null;
        }

        // iOS Limited Login gives an OpenID Connect token instead of an access token.
        if (count(explode('.', $token)) === 3) {
            return $this->verifyJwt(
                'facebook',
                $token,
                $provider_user_id,
                self::FACEBOOK_JWKS_URL,
                self::FACEBOOK_ISSUERS,
                [$app_id]
            );
        }

        $app_secret = trim((string) config('social_signin.facebook.app_secret'));
        if ($app_secret === '') {
            $this->logRejected('facebook', 'app secret not configured');
            return null;
        }

        $debug = $this->http()->get(self::FACEBOOK_GRAPH_URL . '/debug_token', [
            'input_token' => $token,
            'access_token' => $app_id . '|' . $app_secret,
        ]);
        if (!$debug->successful()) {
            $this->logRejected('facebook', 'debug_token returned HTTP ' . $debug->status());
            return null;
        }

        $data = $debug->json('data');
        if (!is_array($data)
            || ($data['is_valid'] ?? false) !== true
            || (string) ($data['app_id'] ?? '') !== $app_id
            || (string) ($data['user_id'] ?? '') !== $provider_user_id
        ) {
            $this->logRejected('facebook', 'debug_token did not confirm the token for this app and user');
            return null;
        }

        // Facebook returns only confirmed email addresses, and only with the email permission.
        $email = null;
        $me = $this->http()->get(self::FACEBOOK_GRAPH_URL . '/me', [
            'fields' => 'id,email',
            'access_token' => $token,
        ]);
        if ($me->successful() && (string) $me->json('id') === $provider_user_id) {
            $email = $this->cleanEmail($me->json('email'));
        }

        return ['sub' => $provider_user_id, 'email' => $email];
    }

    /**
     * @param string[] $issuers
     * @param string[] $audiences
     */
    private function verifyJwt(
        string $provider,
        string $token,
        string $provider_user_id,
        string $jwks_url,
        array $issuers,
        array $audiences
    ): ?array {
        if (empty($audiences)) {
            $this->logRejected($provider, 'client ids not configured');
            return null;
        }

        $header = $this->jwtHeader($token);
        if (($header['alg'] ?? null) !== self::ALGORITHM || !is_string($header['kid'] ?? null)) {
            $this->logRejected($provider, 'token is not RS256 or has no key id');
            return null;
        }

        $keys = $this->signingKeys($jwks_url, $header['kid']);
        if (!isset($keys[$header['kid']])) {
            $this->logRejected($provider, 'unknown key id');
            return null;
        }

        $previous_leeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY_SECONDS;
        try {
            $claims = (array) JWT::decode($token, $keys);
        } finally {
            JWT::$leeway = $previous_leeway;
        }

        if (!in_array($claims['iss'] ?? null, $issuers, true)) {
            $this->logRejected($provider, 'wrong issuer');
            return null;
        }

        $token_audiences = (array) ($claims['aud'] ?? []);
        if (empty(array_intersect($token_audiences, $audiences))) {
            $this->logRejected($provider, 'wrong audience');
            return null;
        }

        if (!isset($claims['exp']) || !is_numeric($claims['exp'])) {
            $this->logRejected($provider, 'token has no expiry');
            return null;
        }

        if (!isset($claims['sub']) || (string) $claims['sub'] !== $provider_user_id) {
            $this->logRejected($provider, 'subject does not match the provider user id');
            return null;
        }

        // Facebook's Limited Login token has no email_verified claim: Facebook gives only confirmed
        // email addresses, as on the Graph API path above, so its email counts as confirmed unless
        // the token says otherwise. Google and Apple must say it.
        $email_verified = $claims['email_verified'] ?? ($provider === 'facebook');
        $email = ($email_verified === true || $email_verified === 'true')
            ? $this->cleanEmail($claims['email'] ?? null)
            : null;

        return ['sub' => $provider_user_id, 'email' => $email];
    }

    /**
     * The RS256 keys of the provider, by key id. Cached; fetched again once when the token's
     * key id is not in the cached set (the provider rotated its keys).
     *
     * @return array<string, Key>
     */
    private function signingKeys(string $jwks_url, string $kid): array
    {
        $cache_key = 'social_signin_jwks:' . sha1($jwks_url);
        $cache_seconds = max(1, (int) config('social_signin.jwks_cache_minutes', 360)) * 60;

        $jwks = Cache::get($cache_key);
        $keys = is_array($jwks) ? $this->rs256Keys($jwks) : [];
        if (!isset($keys[$kid])) {
            $jwks = $this->fetchJwks($jwks_url);
            Cache::put($cache_key, $jwks, $cache_seconds);
            $keys = $this->rs256Keys($jwks);
        }

        return $keys;
    }

    private function fetchJwks(string $jwks_url): array
    {
        $response = $this->http()->get($jwks_url);
        $jwks = $response->successful() ? $response->json() : null;
        if (!is_array($jwks) || !isset($jwks['keys']) || !is_array($jwks['keys'])) {
            throw new UnexpectedValueException('Could not read the key set (HTTP ' . $response->status() . ')');
        }

        return $jwks;
    }

    /**
     * @return array<string, Key>
     */
    private function rs256Keys(array $jwks): array
    {
        $rs256 = [];
        foreach (JWK::parseKeySet($jwks, self::ALGORITHM) as $kid => $key) {
            if ($key->getAlgorithm() === self::ALGORITHM) {
                $rs256[$kid] = $key;
            }
        }

        return $rs256;
    }

    private function jwtHeader(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return [];
        }
        $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true);

        return is_array($header) ? $header : [];
    }

    /**
     * Whether a social sign-in without a provider token is accepted from this API key: only keys
     * on the temporary list (social_signin.missing_token_keys) whose clients do not send the token
     * yet. A token that is sent is verified whatever the key.
     */
    public function allowsMissingToken($api_key): bool
    {
        if (!is_string($api_key) || trim($api_key) === '') {
            return false;
        }

        return in_array(trim($api_key), $this->configuredList('social_signin.missing_token_keys'), true);
    }

    private function http()
    {
        return Http::timeout(max(1, (int) config('social_signin.http_timeout_seconds', 5)))->acceptJson();
    }

    /**
     * @return string[]
     */
    private function configuredList(string $config_key): array
    {
        $value = config($config_key, '');
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map('trim', $items), fn ($item) => $item !== ''));
    }

    private function cleanEmail($email): ?string
    {
        return is_string($email) && trim($email) !== '' ? trim($email) : null;
    }

    /**
     * HTTP client errors carry the request URL, which holds the token (and for Facebook the app
     * secret), so only their class is logged; token decoding errors do not contain the token.
     */
    private function describe(Throwable $exception): string
    {
        if ($exception instanceof GuzzleException || $exception instanceof HttpClientException) {
            return get_class($exception);
        }

        return get_class($exception) . ': ' . $exception->getMessage();
    }

    private function logRejected(string $provider, string $reason): void
    {
        Log::warning('social sign-in token not confirmed. provider: ' . $provider . ', reason: ' . $reason);
    }
}
