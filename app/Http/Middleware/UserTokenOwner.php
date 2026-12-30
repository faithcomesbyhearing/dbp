<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class UserTokenOwner
{
    /**
     * Request attribute set when the call runs without a user token because its API key
     * is on the grace list. It is an attribute, never read from the request input.
     */
    public const GRACE_ATTRIBUTE = 'dbp.user_token_grace';

    /**
     * Handle an incoming request.
     *
     * The call needs the user token of the user it works on:
     * - no user token: 401, unless the API key is on the grace list of $grace_scope;
     * - a user token that is sent but not valid: 401, also for a key on the grace list;
     * - a user token for another user than the requested user_id: 403.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  string  $grace_scope  key of config('auth.user_token_grace'), empty for no grace
     * @return mixed
     *
     * @throws \Illuminate\Auth\AuthenticationException
     */
    public function handle($request, Closure $next, $grace_scope = '')
    {
        $user = Auth::guard('tokens')->user();
        Auth::shouldUse('tokens');

        if (!$user) {
            if ($grace_scope !== ''
                && !$this->userTokenSent($request)
                && $this->isKeyOnGraceList(checkParam('key'), $grace_scope)
            ) {
                $request->attributes->set(self::GRACE_ATTRIBUTE, $grace_scope);
                $this->logGrace($request, $grace_scope);
                return $next($request);
            }

            $exception = new AuthenticationException(trans('auth.failed'));
            $exception->api_response = true;
            throw $exception;
        }

        foreach ($this->requestedUserIds($request) as $requested_user_id) {
            if ((string) $requested_user_id !== (string) $user->id) {
                return response()->json([
                    'error' => [
                        'message' => 'This user token does not belong to the requested user.',
                        'status_code' => Response::HTTP_FORBIDDEN,
                    ]
                ], Response::HTTP_FORBIDDEN);
            }
        }

        return $next($request);
    }

    /**
     * The grace scope the current request runs on, or null when it runs with a user token.
     */
    public static function graceScope(Request $request): ?string
    {
        $scope = $request->attributes->get(self::GRACE_ATTRIBUTE);

        return is_string($scope) && $scope !== '' ? $scope : null;
    }

    /**
     * The user ids the request names: the user_id of the path, and the user_id of the header,
     * the input and the session (the sources checkParam() reads).
     * All are checked, because some actions also read or store the user_id through checkParam().
     *
     * @return array
     */
    private function requestedUserIds(Request $request): array
    {
        $user_ids = [];
        $sources = [
            $request->route('user_id'),
            $request->header('user_id'),
            $request->input('user_id'),
            session()->get('user_id'),
        ];

        foreach ($sources as $user_id) {
            if ($user_id !== null && $user_id !== '') {
                $user_ids[] = is_array($user_id) ? json_encode($user_id) : $user_id;
            }
        }

        return $user_ids;
    }

    /**
     * Whether the request carries a user token in any source the tokens guard reads:
     * the api_token query or input, the Bearer header, or the HTTP Basic password.
     */
    private function userTokenSent(Request $request): bool
    {
        $sources = [
            $request->query('api_token'),
            $request->input('api_token'),
            $request->bearerToken(),
            $request->getPassword(),
        ];

        foreach ($sources as $token) {
            if ($token !== null && $token !== '') {
                return true;
            }
        }

        return false;
    }

    private function isKeyOnGraceList($api_key, string $grace_scope): bool
    {
        return self::isKeyOnList($api_key, 'auth.user_token_grace.' . $grace_scope);
    }

    /**
     * Whether the API key is on the comma-separated key list of the given config entry.
     * An empty or missing list holds no key.
     */
    public static function isKeyOnList($api_key, string $config_key): bool
    {
        if (!is_string($api_key) || $api_key === '') {
            return false;
        }

        $keys = config($config_key);

        if (!is_string($keys) || trim($keys) === '') {
            return false;
        }

        $allowed_keys = array_map('trim', explode(',', $keys));

        return in_array($api_key, $allowed_keys, true);
    }

    private function logGrace(Request $request, string $grace_scope): void
    {
        $api_key = checkParam('key');

        Log::channel('user_data_access')->info('user_token_grace', [
            'api_key'   => is_string($api_key) && $api_key !== '' ? substr($api_key, 0, 8) . '...' : 'none',
            'scope'     => $grace_scope,
            'endpoint'  => $request->path(),
            'method'    => $request->method(),
            'target_id' => $request->route('user_id') ?? $request->input('user_id'),
            'ip'        => $request->ip(),
        ]);
    }
}
