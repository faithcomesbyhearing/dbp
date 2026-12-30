<?php

namespace App\Http\Controllers\User;

use Symfony\Component\HttpFoundation\Response as HttpResponse;
use App\Http\Controllers\APIController;
use App\Models\User\Project;
use App\Models\User\ProjectMember;
use Illuminate\Http\Request;

use App\Models\User\User;
use App\Models\User\PasswordReset;
use App\Mail\EmailPasswordReset;
use App\Models\User\Role;
use App\Services\Auth\SignInLimiter;
use App\Services\Http\RateLimitWhitelist;
use App\Traits\CheckProjectMembership;
use Illuminate\Support\Facades\RateLimiter;
use Validator;
use Illuminate\Validation\Rule;
use Carbon\Carbon;
use Illuminate\Support\Str;

class PasswordsController extends APIController
{
    use CheckProjectMembership;

    public function showResetForm(Request $request, $token = null)
    {
        $reset_request = PasswordReset::where('token', $token)->first();
        if (!$reset_request || $reset_request->isExpired()) {
            return $this->noMatchingTokenPage($request);
        }
        $language = $reset_request->language ?? 'eng';
        app()->setLocale($language);
        return view('auth.passwords.reset', compact('reset_request', 'language'));
    }

    public function showRequestForm(Request $request)
    {
        $browserLang = $request->getPreferredLanguage() ?? 'en';
        $language = $this->normalizeLocale($browserLang);
        app()->setLocale($language);
        $project = Project::where('name', 'Digital Bible Platform')->first();
        return view('auth.passwords.email', compact('project'));
    }

    /**
     *
     * @OA\Post(
     *     path="/users/password/email",
     *     tags={"Users"},
     *     summary="Trigger a reset email",
     *     description="",
     *     operationId="v4_internal_user.reset",
     *     @OA\RequestBody(
     *         required=true,
     *         description="Information supplied for password reset",
     *         @OA\MediaType(mediaType="application/json",
     *             @OA\Schema (
     *                required={"email","project_id"},
     *                @OA\Property(property="email",        ref="#/components/schemas/User/properties/email"),
     *                @OA\Property(property="project_id",   ref="#/components/schemas/Project/properties/id"),
     *                @OA\Property(property="iso",          ref="#/components/schemas/Language/properties/iso"),
     *                @OA\Property(property="password",     ref="#/components/schemas/User/properties/password"),
     *                @OA\Property(property="new_password", ref="#/components/schemas/User/properties/password")
     *             ))
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(type="string"))
     *     )
     * )
     *
     * @param Request $request
     *
     * @return mixed
     *
     */
    public function triggerPasswordResetEmail(Request $request)
    {
        $limited = $this->limitPasswordResetRequests($request);
        if ($limited) {
            return $limited;
        }

        $user = User::where('email', $request->email)->first();
        if (!$user) {
            return $this->setStatusCode(HttpResponse::HTTP_NOT_FOUND)->replyWithError(trans('api.users_errors_404'));
        }
        $project_id = checkParam('project_id', true);

        $connection = ProjectMember::with('project')->where(['user_id' => $user->id, 'project_id' => $project_id])->first();
        if (!$connection) {
            $role = Role::where('slug', 'user')->first();
            $connection = ProjectMember::create([
                'user_id'    => $user->id,
                'project_id' => $project_id,
                'role_id'    => $role->id ?? 'user'
            ]);
            $connection->load('project');
        }


        $iso = $request->input('iso', 'eng');
        $language = $this->normalizeLocale($iso);

        PasswordReset::where('email', $request->email)->delete();
        $generatedToken = PasswordReset::create([
            'email' => $request->email,
            'token' => Str::random(64),
            'reset_path' => $request->reset_path,
            'created_at' => Carbon::now(),
            'language' => $language
        ]);
        $user->token = $generatedToken->token;

        \Mail::to($user)->send(new EmailPasswordReset($user, $connection->project, $language));
        if (!$this->api) {
            return view('auth.passwords.email-sent');
        }

        return $this->reply(trans('api.email_send_successful'));
    }

    /**
     *
     * @OA\Post(
     *     path="/users/password/reset",
     *     tags={"Users"},
     *     summary="Reset the password for a user",
     *     description="This route handles resetting the password for a user that is a member of the project id provided
     *          If the password is known to the your users you can reset their passwords without the requirement to send
     *          them a verification email by setting the optional fields `password` and `new_password` fields within the
     *          request.",
     *     operationId="v4_internal_user.resetPassword",
     *     security={{"api_token":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         description="Information supplied for password reset",
     *         @OA\MediaType(mediaType="application/json",
     *             @OA\Schema (
     *                required={"project_id","new_password","new_password_confirmation"},
     *                @OA\Property(property="email", ref="#/components/schemas/User/properties/email"),
     *                @OA\Property(property="project_id", ref="#/components/schemas/Project/properties/id"),
     *                @OA\Property(property="token_id", type="string",description="The token sent to the user's email"),
     *                @OA\Property(property="old_password", ref="#/components/schemas/User/properties/password"),
     *                @OA\Property(property="new_password", ref="#/components/schemas/User/properties/password"),
     *                @OA\Property(property="new_password_confirmation", ref="#/components/schemas/User/properties/password")
     *             ))
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_internal_user_index"))
     *     )
     * )
     *
     * @param Request $request
     * @return mixed
     *
     */
    public function validatePasswordReset(Request $request)
    {
        $user = $request->user();
        $is_logged = !empty($user);

        // Validate Project / User Connection
        if ($is_logged && !$this->compareProjects($user->id, $this->key)) {
            return $this->setStatusCode(HttpResponse::HTTP_UNAUTHORIZED)->replyWithError(trans('api.projects_users_not_connected'));
        }

        // A signed-in user always confirms the old password; a guest confirms it when one is sent.
        $check_old_password = $is_logged || $request->filled('old_password');

        $validator = Validator::make($request->all(), [
            'new_password'     => 'confirmed|required|min:8',
            'old_password'     =>  $is_logged ? 'required' : '',
            'email'            => $is_logged ? 'email' : 'required|email',
            'project_id'       => 'exists:dbp_users.projects,id',
            'token_id'         => [
                $check_old_password ? '' : 'required',
                'nullable',
                'string',
                Rule::exists('dbp_users.password_resets', 'token')->where(function ($query) use ($request) {
                    $query->where('email', $request->email);
                })
            ]
        ]);

        if ($validator->fails()) {
            $token = $request->token_id;
            $errors = $validator->errors();

            if ($this->api) {
                return $this->setStatusCode(HttpResponse::HTTP_UNAUTHORIZED)->replyWithError($errors);
            }

            return view('auth.passwords.reset', compact('token', 'errors'));
        }

        // The validator allows only a string or null here.
        $token_id = $request->input('token_id');
        $has_token = $token_id !== null && $token_id !== '';

        // An expired reset token is removed and refused; the password stays as it was. A token that is
        // gone by now (removed by a parallel request with the same token) is refused the same way.
        if ($has_token) {
            $reset = PasswordReset::where('email', $request->email)->where('token', $token_id)->first();
            if (!$reset || $reset->isExpired()) {
                if ($reset) {
                    $reset->delete();
                }
                if (!$this->api) {
                    return $this->noMatchingTokenPage($request);
                }
                return $this->setStatusCode(HttpResponse::HTTP_UNAUTHORIZED)->replyWithError(trans('auth.no_matching_token'));
            }
        }

        $user = $is_logged ? $user : User::where('email', $request->email)->first();

        if (!$user) {
            return $this->setStatusCode(HttpResponse::HTTP_NOT_FOUND)->replyWithError(trans('api.users_errors_404'));
        }

        // A check of the old password counts as a sign-in attempt for the per-account limit.
        if ($check_old_password) {
            $signin_limiter = app(SignInLimiter::class);
            $signin_key = $signin_limiter->key((string) $user->email);
            if (!$signin_limiter->attempt($signin_key)) {
                $retry_after = $signin_limiter->availableIn($signin_key);
                return $this->replyWithTooManyAttempts(
                    trans('auth.throttle', ['seconds' => $retry_after]),
                    $retry_after
                );
            }

            $password_match = is_string($request->old_password)
                && \Hash::check($request->old_password, $user->password);
            if (!$password_match) {
                return $this->setStatusCode(HttpResponse::HTTP_UNAUTHORIZED)->replyWithError(trans('auth.failed'));
            }
            $signin_limiter->clear($signin_key);
        }

        $new_password = $request->new_password;
        $user->password = \Hash::make($new_password);
        $user->save();

        $reset_path = url('/');
        if ($has_token) {
            $reset = PasswordReset::where('email', $user->email)->where('token', $token_id)->first();
            if (!empty($reset)) {
                if ($reset->reset_path && $this->isSafeRedirectUrl($reset->reset_path)) {
                    $reset_path = $reset->reset_path;
                }
                $reset->delete();
            }
        }

        if ($this->api) {
            unset($user->api_token);
            return $this->setStatusCode(HttpResponse::HTTP_OK)->reply($user);
        }
        return view('auth.passwords.reset-successful', compact('reset_path'));
    }

    /**
     * The page for an unknown, used or expired reset link.
     */
    private function noMatchingTokenPage(Request $request)
    {
        $browserLang = $request->getPreferredLanguage() ?? 'en';
        $language = $this->normalizeLocale($browserLang);
        app()->setLocale($language);
        return view('layouts.errors.broken')->with([
            'message'      => trans('auth.no_matching_token'),
            'hint'         => trans('auth.invalid_token_hint'),
            'action_url'   => route('password.request'),
            'action_label' => trans('auth.sendResetLink'),
        ]);
    }

    /**
     * Counts reset-email requests per account (or per email when no user has it) and per IP, before any mail.
     * Returns the 429 reply when either limit is reached, otherwise null.
     *
     * @param Request $request
     *
     * @return mixed|null
     */
    private function limitPasswordResetRequests(Request $request)
    {
        $max_per_email = SignInLimiter::positiveConfig('auth.password_reset_limit.max_requests_per_email', 3);
        $max_per_ip = SignInLimiter::positiveConfig('auth.password_reset_limit.max_requests_per_ip', 20);
        $decay_seconds = SignInLimiter::positiveConfig('auth.password_reset_limit.decay_minutes', 60) * 60;

        $email = $request->input('email');
        if ($email !== null && !is_string($email)) {
            // email[]=...: not an email address; also keeps the array out of the key and the lookup.
            return $this->setStatusCode(HttpResponse::HTTP_UNPROCESSABLE_ENTITY)
                ->replyWithError(trans('validation.email', ['attribute' => 'email']));
        }

        // Keyed on the account the email reaches, so spellings the email lookup treats as equal
        // (letter case, accents, ignorable characters) share one count.
        $email_key = 'password-reset:' . sha1(app(SignInLimiter::class)->accountIdentity((string) $email));
        $limits = [$email_key => $max_per_email];

        // A trusted proxy (IP_TRUSTED_NO_RATE_LIMIT, e.g. live.bible.is calling from its server) sends the
        // requests of all its users from one IP, so it is not counted per IP; the per-email limit still applies.
        if (!app(RateLimitWhitelist::class)->allows($request)) {
            $limits['password-reset-ip:' . $request->ip()] = $max_per_ip;
        }

        foreach ($limits as $key => $max_requests) {
            if (RateLimiter::tooManyAttempts($key, $max_requests)) {
                return $this->replyWithPasswordResetThrottle(max(1, RateLimiter::availableIn($key)));
            }
        }
        foreach (array_keys($limits) as $key) {
            RateLimiter::hit($key, $decay_seconds);
        }

        return null;
    }

    private function replyWithPasswordResetThrottle(int $retry_after)
    {
        if ($this->api) {
            return $this->replyWithTooManyAttempts(
                trans('auth.password_reset_throttle', ['seconds' => $retry_after]),
                $retry_after
            );
        }

        // Web: the request form again, with the throttle message under the email field.
        $browserLang = request()->getPreferredLanguage() ?? 'en';
        app()->setLocale($this->normalizeLocale($browserLang));
        $project = Project::where('name', 'Digital Bible Platform')->first();
        $form = view('auth.passwords.email', compact('project'))
            ->withErrors(['email' => trans('auth.password_reset_throttle', ['seconds' => $retry_after])]);

        return response($form, HttpResponse::HTTP_TOO_MANY_REQUESTS)->header('Retry-After', $retry_after);
    }

    private function normalizeLocale(string $iso): string
    {
        $base = strtolower(preg_split('/[-_]/', $iso)[0]);
        $map = [
            // 2-letter -> directory name
            'en' => 'eng', 'es' => 'spa', 'fr' => 'fre', 'ar' => 'arb',
            'bn' => 'ben', 'da' => 'dan', 'de' => 'deu', 'el' => 'ell',
            'fa' => 'fas', 'ha' => 'hau', 'he' => 'heb', 'hi' => 'hin',
            'id' => 'ind', 'ig' => 'ibo', 'it' => 'ita', 'ja' => 'jpn',
            'jv' => 'jav', 'ko' => 'kor', 'ku' => 'kmr', 'la' => 'lat',
            'lt' => 'lit', 'ml' => 'mal', 'ms' => 'zlm', 'nl' => 'nld',
            'pt' => 'por', 'ro' => 'ron', 'ru' => 'rus', 'sv' => 'swe',
            'ta' => 'tam', 'te' => 'tel', 'th' => 'tha', 'tr' => 'tur',
            'ur' => 'urd', 'vi' => 'vie', 'yo' => 'yor', 'zh' => 'cmn',
            'az' => 'aze', 'uk' => 'ukr',
            // 3-letter passthrough
            'eng' => 'eng', 'spa' => 'spa', 'fre' => 'fre', 'fra' => 'fre',
            'arb' => 'arb', 'ben' => 'ben', 'cmn' => 'cmn', 'deu' => 'deu',
            'hin' => 'hin', 'por' => 'por', 'rus' => 'rus', 'tur' => 'tur',
            'jpn' => 'jpn', 'kor' => 'kor', 'ita' => 'ita', 'vie' => 'vie',
            'tha' => 'tha', 'ind' => 'ind', 'hau' => 'hau', 'yor' => 'yor',
            'ibo' => 'ibo', 'fas' => 'fas', 'heb' => 'heb', 'urd' => 'urd',
            'tam' => 'tam', 'tel' => 'tel', 'mal' => 'mal', 'ell' => 'ell',
            'nld' => 'nld', 'ron' => 'ron', 'swe' => 'swe', 'dan' => 'dan',
            'lit' => 'lit', 'jav' => 'jav', 'kmr' => 'kmr', 'zlm' => 'zlm',
            'lat' => 'lat', 'aze' => 'aze', 'ukr' => 'ukr', 'shu' => 'arb',
        ];
        return $map[$base] ?? 'eng';
    }

    private function isSafeRedirectUrl(string $url): bool
    {
        $parsed = parse_url($url);
        if (!$parsed || isset($parsed['scheme']) && !in_array($parsed['scheme'], ['http', 'https'], true)) {
            return false;
        }
        if (isset($parsed['host'])) {
            $appHost = parse_url(config('app.url'), PHP_URL_HOST);
            return $parsed['host'] === $appHost;
        }
        return true;
    }
}
