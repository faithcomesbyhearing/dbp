<?php

namespace App\Http\Controllers\User;

use Symfony\Component\HttpFoundation\Response as HttpResponse;
use App\Http\Controllers\APIController;
use App\Http\Middleware\UserTokenOwner;
use App\Mail\ProjectVerificationEmail;

use App\Models\User\Project;
use App\Models\User\ProjectMember;
use App\Models\User\Account;
use App\Models\User\APIToken;
use App\Models\User\Role;
use App\Models\User\User;
use App\Models\User\Profile;
use App\Models\User\Key;
use App\Models\User\Study\Note;

use App\Services\Auth\SignInLimiter;
use App\Services\Auth\SocialTokenVerifier;
use App\Traits\CheckProjectMembership;
use App\Transformers\UserTransformer;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

use Log;
use Mail;
use Illuminate\Support\Facades\Validator;
use App\Validators\AccountValidator;
use App\Rules\NoLineBreaks;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Facades\Auth;

use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use App\Exceptions\ResponseException as Response;

class UsersController extends APIController
{
    use CheckProjectMembership;

    /**
     * Returns the calling user when that user is a member of the project
     *
     * @OA\Get(
     *     path="/users",
     *     tags={"Users"},
     *     summary="",
     *     description="Returns only the calling user, identified by the user token, when that user is a member of the project",
     *     operationId="v4_internal_user.index",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="limit",  in="query", description="The number of search results to return",
     *          @OA\Schema(type="integer",default=100)),
     *     @OA\Parameter(name="page",  in="query", description="The current page of the results",
     *          @OA\Schema(type="integer",default=1)),
     *     @OA\Parameter(name="project_id", in="query", required=true, description="The Project id", @OA\Schema(ref="#/components/schemas/Project/properties/id")),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_internal_user_index"))
     *     ),
     *     @OA\Response(response=401, description="The user token is missing or invalid")
     * )
     *
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\View\View|mixed
     */
    public function index()
    {
        if (!$this->api) {
            return view('dashboard.users.index');
        }
        $limit = checkParam('limit') ?? 100;
        $project_id = checkParam('project_id');

        $users_by_project = \DB::connection('dbp_users')->table('project_members')
            ->select(['user_id'])
            ->where('project_members.project_id', $project_id)
            ->where('project_members.user_id', request()->user()->id)
            ->distinct()
            ->paginate($limit);

        $users_by_project_ids = $users_by_project->pluck('user_id')->toArray();

        $userCollection = \DB::connection('dbp_users')->table('users')
            ->whereIn('id', $users_by_project_ids)
            ->select(['id', 'name', 'email'])
            ->get();

        $userPagination = new IlluminatePaginatorAdapter($users_by_project);
        return $this->reply(
            fractal(
                $userCollection,
                UserTransformer::class,
                $this->serializer
            )->paginateWith($userPagination)
        );
    }

    /**
     *
     * @OA\Get(
     *     path="/users/{id}",
     *     tags={"Users"},
     *     summary="Returns a single user",
     *     description="",
     *     operationId="v4_internal_user.show",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="id", in="path", description="The user ID for which to retrieve info.", required=true, @OA\Schema(ref="#/components/schemas/User/properties/id")),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_internal_user_show"))
     *     ),
     *     @OA\Response(response=401, description="The user token is missing or invalid"),
     *     @OA\Response(response=403, description="The user token does not belong to the requested user")
     * )
     *
     * @param $id
     *
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\View\View|mixed
     */
    public function show($id)
    {
        $available_projects = $this->availableProjects();

        $user = User::with('accounts', 'profile')
            ->whereHas('projectMembers', function ($query) use (
                $available_projects
            ) {
                if (!empty($available_projects)) {
                    $query->whereIn('project_id', $available_projects);
                }
            })
            ->where('id', $id)
            ->first();
        if (!$user) {
            return $this->replyWithError(
                trans('api.users_errors_404', ['param' => $id])
            );
        }

        if (!$this->api) {
            return view('dashboard.users.show', compact('user'));
        }
        return $this->reply(fractal($user, UserTransformer::class));
    }

    public function edit($id)
    {
        $authorized_user = $this->unauthorizedToAlterUsers();
        if (!$authorized_user) {
            return $this->setStatusCode(401)->replyWithError(
                trans('auth.not_logged_in')
            );
        }
        $user = User::with('organizations.currentTranslation')
            ->where('id', $id)
            ->first();

        return view('dashboard.users.edit', compact('user'));
    }

    public function create()
    {
        $project = Project::where('name', 'Digital Bible Platform')->first();
        return view('auth.register', compact('project'));
    }

    /**
     *
     * @OA\Post(
     *     path="/login",
     *     tags={"Users"},
     *     summary="Login a user",
     *     description="Login endpoint supports email/password or social provider authentication.
     *                  For social providers, optional 'autocreate' parameter controls behavior when
     *                  account doesn't exist (default: true). Use /users endpoint to create new accounts.",
     *     operationId="v4_internal_user.login",
     *     @OA\RequestBody(required=true, description="Either the `email` & `password` or the `social_provider_user_id`, `social_provider_id` & `social_provider_token` are required for user Login", @OA\MediaType(mediaType="application/json",
     *          @OA\Schema(
     *              @OA\Property(property="email",                     ref="#/components/schemas/User/properties/email"),
     *              @OA\Property(property="password",                  ref="#/components/schemas/User/properties/password"),
     *              @OA\Property(property="project_id",                ref="#/components/schemas/Project/properties/id"),
     *              @OA\Property(property="social_provider_user_id",   ref="#/components/schemas/Account/properties/provider_user_id"),
     *              @OA\Property(property="social_provider_id",        ref="#/components/schemas/Account/properties/provider_id"),
     *              @OA\Property(
     *                  property="social_provider_token",
     *                  type="string",
     *                  description="Required for social provider login: the token the provider gave the app.
     *                               Google: the ID token. Apple: the identity token. Facebook: the access
     *                               token, or the Limited Login token on iOS. The API checks with the provider
     *                               that the token was issued to this app for `social_provider_user_id`;
     *                               a missing or unconfirmed token returns 401. Only the email the provider
     *                               confirms is used to find an existing user.",
     *                  example="eyJhbGciOiJSUzI1NiIsImtpZCI6Ii4uLiJ9..."
     *              ),
     *              @OA\Property(
     *                  property="autocreate",
     *                  type="boolean",
     *                  description="For social provider login: if true (default), automatically creates account if it doesn't exist. If false, returns 401 when account doesn't exist.",
     *                  example=true
     *              ),
     *          )
     *     )),
     *     @OA\Response(
     *         response=200,
     *         description="User successfully logged in. When a social login was resolved through an
     *                      account belonging to another project (first login into this project), the
     *                      response additionally contains `linked_from_project` with the source
     *                      project id, so clients can tell the user their existing account was linked",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_internal_user_index"))
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Authentication failed. For social providers with autocreate=false,
     *                      this indicates the account doesn't exist and signup is required.
     *                      For social providers it is also returned when `social_provider_token`
     *                      is missing or the provider does not confirm it, and when the request
     *                      `email` belongs to an existing user but the provider did not confirm it
     *                      (without a token the message asks the user to sign in with the email and
     *                      password). A request email never finds, links or creates an account",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="message", type="string", example="No account found for this Facebook account. Please sign up first."),
     *                 @OA\Property(property="status_code", type="integer", example=401),
     *                 @OA\Property(property="action", type="string", example="")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="The given project_id does not exist",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="error",
     *                 type="object",
     *                 @OA\Property(property="message", type="string", example="Project Not found"),
     *                 @OA\Property(property="status_code", type="integer", example=404),
     *                 @OA\Property(property="action", type="string", example="")
     *             )
     *         )
     *     )
     * )
     *
     * @param Request $request
     *
     * @return mixed
     */
    public function login(Request $request)
    {
        if (!$this->api && $request->method() !== 'POST') {
            return view('auth.login');
        }

        $email = checkParam('email');
        $social_provider_id = checkParam('social_provider_id');
        $project_id = checkParam('project_id');

        // Fail fast on an unknown project_id: without this, login proceeds and the
        // user_accounts/project_members inserts below die on the projects FK with a 500.
        if ($project_id && !Project::where('id', $project_id)->exists()) {
            return $this->setStatusCode(404)->replyWithError(
                trans('api.projects_404')
            );
        }

        // A social sign-in can create the user with the request email, so an email with a line break
        // is refused before anything is created or linked.
        if ($social_provider_id && NoLineBreaks::hasLineBreak($request->email)) {
            return $this->setStatusCode(HttpResponse::HTTP_UNPROCESSABLE_ENTITY)->replyWithError(
                new MessageBag(['email' => ['The email must not contain line breaks.']])
            );
        }

        if ($social_provider_id) {
            $social_provider_user_id = checkParam('social_provider_user_id');
            $social_provider_token = checkParam('social_provider_token');

            // Provider values that are lists (social_provider_id[]=...) cannot sign in. Numbers stay
            // allowed, because a JSON client may send a numeric provider user id.
            foreach ([$social_provider_id, $social_provider_user_id, $social_provider_token] as $value) {
                if ($value !== null && !is_scalar($value)) {
                    return $this->setStatusCode(401)->replyWithError(trans('auth.failed'));
                }
            }
            // The provider user id is stored as text, so it is compared as text.
            if ($social_provider_user_id !== null) {
                $social_provider_user_id = (string) $social_provider_user_id;
            }

            $provider_check = $this->checkSocialProviderToken(
                $social_provider_id,
                $social_provider_user_id,
                $social_provider_token
            );
            if ($provider_check === null) {
                return $this->setStatusCode(401)->replyWithError(trans('auth.failed'));
            }

            $user = $this->loginWithSocialProvider(
                $social_provider_id,
                $social_provider_user_id,
                $request,
                $provider_check['confirmed'],
                $provider_check['email']
            );
            if ($user === false) {
                // Without a token the caller is told what to do. With a token the message stays
                // auth.failed: the apps tell a refused sign-in from "no account" by that text.
                return $this->setStatusCode(401)->replyWithError(
                    $provider_check['confirmed'] ? trans('auth.failed') : trans('auth.social_account_not_linked')
                );
            }
        } elseif ($email) {
            // An email that is not a string (email[]=...) cannot sign in.
            if (!is_string($email)) {
                return $this->setStatusCode(401)->replyWithError(trans('auth.failed'));
            }

            // Sign-in attempts are counted per account, whatever the IP, before the password check.
            $signin_limiter = app(SignInLimiter::class);
            $signin_key = $signin_limiter->key($email);
            if (!$signin_limiter->attempt($signin_key)) {
                $retry_after = $signin_limiter->availableIn($signin_key);
                return $this->replyWithTooManyAttempts(
                    trans('auth.throttle', ['seconds' => $retry_after]),
                    $retry_after
                );
            }

            $password = checkParam('password');
            $user = is_array($password) ? false : $this->loginWithEmail($email, $password);
            if ($user) {
                $signin_limiter->clear($signin_key);
            }
        }

        if (!isset($user) || !$user) {
            $error_message = trans('auth.failed');
            
            // Add specific message for social provider login
            if ($social_provider_id) {
                $error_message = trans('auth.social_account_not_found', [
                    'provider' => ucfirst($social_provider_id)
                ]);
            }
            
            return $this->setStatusCode(401)->replyWithError($error_message);
        }

        // Associate user with Project
        if ($project_id) {
            $connection_exists = ProjectMember::where([
                'user_id' => $user->id,
                'project_id' => $project_id
            ])->exists();
            if (!$connection_exists) {
                $role = Role::where('slug', 'user')->first();
                ProjectMember::create([
                    'user_id' => $user->id,
                    'project_id' => $project_id,
                    'role_id' => $role->id ?? 'user'
                ]);
            }
        }

        $token = Str::random(60);
        APIToken::create([
            'user_id' => $user->id,
            'api_token' => hash('sha256', $token)
        ]);

        $user->api_token = $token;

        if ($this->api) {
            return $user;
        }

        Auth::login($user, true);
        return redirect()->to('dashboard');
    }

    /**
     * @OA\Post(
     *     path="/logout",
     *     tags={"Users"},
     *     summary="Logout a user",
     *     operationId="v4_internal_user.logout",
     *     security={{"api_token":{}}},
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
     */
    public function logout(Request $request)
    {
        // Validate Project / User Connection
        $user = $request->user();
        $user_is_member = $this->compareProjects($user->id, $this->key);

        if (!$user_is_member) {
            return $this->setStatusCode(401)->replyWithError(
                trans('api.projects_users_not_connected')
            );
        }
        $user
            ->forceFill([
                'api_token' => null
            ])
            ->save();

        $api_token = APIToken::where(
            'api_token',
            hash('sha256', $request->api_token)
        )->first();
        $api_token->delete();

        return $this->reply('User logged out');
    }

    private function loginWithEmail($email, $password)
    {
        $user = User::with('accounts', 'profile')
            ->where('email', $email)
            ->first();
        if (!$user) {
            return false;
        }
        $oldPassword = \Hash::check(md5($password), $user->password);
        $newPassword = \Hash::check($password, $user->password);
        if (!$oldPassword && !$newPassword) {
            return false;
        }

        return $user;
    }

    /**
     * @param bool $provider_confirmed true when the provider confirmed the social_provider_token
     * @param string|null $verified_email the email the provider confirmed, if any
     *
     * @return User|null|false null when no account exists and autocreate is false,
     *                         false when the sign-in is refused
     */
    private function loginWithSocialProvider(
        $provider_id,
        $provider_user_id,
        $request,
        bool $provider_confirmed = false,
        ?string $verified_email = null
    ) {
        $account = Account::where('provider_id', $provider_id)
            ->where('provider_user_id', $provider_user_id)
            ->where('project_id', $request->project_id)->first();
        if ($account) {
            return User::with('accounts', 'profile')
                ->whereId($account->user_id)
                ->first();
        }

        // Account doesn't exist - check autocreate parameter
        // Default to true if not provided (backward compatibility)
        // Use checkBoolean but handle default: if parameter not provided, default to true
        $autocreate_param = checkParam('autocreate');
        $autocreate = ($autocreate_param !== null)
            ? checkBoolean('autocreate', false)
            : true; // Default to true if not provided
        $safe_log_fields = $request->only([
            'name',
            'first_name',
            'last_name',
            'email',
            'project_id',
            'social_provider_id',
            'social_provider_user_id',
            'autocreate',
        ]);

        // Cross-project fallback: this social account may already be linked to a user under
        // another project (e.g. an existing Bible.is user logging into another client app for
        // the first time with a provider that returns no email, like Apple or Facebook).
        // Oldest account wins. NOTE: although the create migration declares an id column,
        // the deployed user_accounts table has none — its primary key is the composite
        // (user_id, provider_id, project_id), matching Account::setKeysForSaveQuery() —
        // so order by created_at with user_id as tiebreak (ORDER BY id would error).
        // whereHas('user') skips accounts whose user was soft deleted.
        $user = null;
        $linked_from_project = null;
        $cross_project_account = Account::where('provider_id', $provider_id)
            ->where('provider_user_id', $provider_user_id)
            ->whereHas('user')
            ->orderBy('created_at')
            ->orderBy('user_id')
            ->first();
        if ($cross_project_account) {
            $user = User::with('accounts', 'profile')
                ->whereId($cross_project_account->user_id)
                ->first();
            if ($user) {
                $linked_from_project = (int) $cross_project_account->project_id;
                $cross_project_log = 'social provider login matched an account from another project.' .
                                     ' request:' . json_encode($safe_log_fields) .
                                     ', matched_project_id: ' . $cross_project_account->project_id .
                                     ', user_id: ' . $user->id;
                Log::info($cross_project_log);
            }
        }

        // Before erroring when autocreate=false, check if a user with this email exists.
        // Only the email the provider confirmed is used: the request email is not proof that the
        // caller owns that account. Without a token (a key on the temporary list) there is none.
        $verified_email = $provider_confirmed ? $verified_email : null;
        if (!$user && $verified_email) {
            $user = User::with('accounts', 'profile')->where('email', $verified_email)->first();
        }

        // No confirmed email, but the request names an existing user's email: the provider
        // account cannot be linked to that user safely, and a second account for the same
        // person is not created either. The user signs in with the password and links the
        // provider account instead.
        $request_email = $request->input('email');
        if (!$user && !$verified_email && is_string($request_email) && $request_email !== ''
            && User::where('email', $request_email)->exists()
        ) {
            Log::info(
                'social provider login refused: request email belongs to an existing user and the provider' .
                ' did not confirm an email. provider_id: ' . $provider_id .
                ', token_confirmed: ' . ($provider_confirmed ? 'yes' : 'no')
            );
            return false;
        }

        // Return null (401) only when autocreate is false AND no user exists for this email
        if ($autocreate === false && !$user) {
            $no_match_log = 'social provider login with no matching DBP account. ' .
                            'request:' . json_encode($safe_log_fields) .
                            ', provider_id: ' . $provider_id .
                            ', provider_user_id: ' . $provider_user_id .
                            ', autocreate: false';
            Log::info($no_match_log);

            // Return null to trigger 401 - client should show signup flow
            return null;
        }

        // Resolve user: existing by email or create when autocreate is true
        if (!$user) {
            $no_match_log = 'social provider login with no matching DBP info.' .
                            ' request:' . json_encode($safe_log_fields) .
                            ', provider_id: ' . $provider_id .
                            ', provider_user_id: ' . $provider_user_id .
                            ', autocreate: true';
            Log::error($no_match_log);
            // Only an email the provider confirmed is stored, with a token or without one.
            // A request email it did not confirm could belong to someone else, who would later
            // sign in to this user (linked to the caller's provider account) through that email.
            // Without a confirmed email the user is created without one.
            $user = User::create([
                'name' => $request->name,
                'first_name' => $request->first_name,
                'last_name' => $request->last_name,
                'email' => $verified_email,
                'activated' => 0,
                'password' => \Hash::make(Str::random(10))
            ]);
            $user_created_log = 'new user created with userid:' . $user->id . ', request: ' . json_encode($safe_log_fields);
            Log::error($user_created_log);

            Profile::create([
                'user_id' => $user->id
            ]);
        }

        // Link the social account provider if it does not exist
        $existing_account = Account::firstOrCreate(
            [
                'user_id' => $user->id,
                'project_id' => $request->project_id,
                'provider_id' => $provider_id
            ],
            [
                'provider_user_id' => $provider_user_id
            ]
        );
        $account_log = 'social provider login, User Account after linking User and Account:' . json_encode($existing_account);
        Log::error($account_log);

        // if exists update the provider_user_id (For now throw error to newrelic)
        if ($existing_account && ($provider_user_id !== $existing_account->provider_user_id)) {
            $provider_error_message = 'Login error on request' . json_encode($safe_log_fields) . ' with different provider_user_id ' . $provider_user_id .
                                      ' on account data:' . json_encode($existing_account);
            Log::error($provider_error_message);
        }

        $logged_in_user = User::with('accounts', 'profile')->whereId($user->id)->first();
        // Surface the cross-project link to the client (one-time event: the account row
        // created above means the next login resolves through the project-scoped lookup),
        // so apps can show a "we connected your existing account" notice.
        if ($linked_from_project !== null) {
            $logged_in_user->linked_from_project = $linked_from_project;
        }

        return $logged_in_user;
    }

    /**
     * Checks with the provider a social sign-in (POST /login) or sign-up (POST /users), before
     * anything is read or written for it. A token that is sent is always verified. Without a
     * token, only the API keys on the temporary list (social_signin.missing_token_keys) pass,
     * the old way, with no email confirmed.
     *
     * @return array{confirmed: bool, email: ?string}|null whether the provider confirmed the
     *         provider user id and the email it confirmed (null when none); null when refused (401)
     */
    private function checkSocialProviderToken(
        $social_provider_id,
        $social_provider_user_id,
        $social_provider_token
    ): ?array {
        $verifier = app(SocialTokenVerifier::class);
        if (!$social_provider_token && $verifier->allowsMissingToken($this->key)) {
            Log::warning(
                'social sign-in or sign-up without social_provider_token accepted (key on missing_token_keys).' .
                ' provider_id: ' . $social_provider_id . ', key: ' . substr((string) $this->key, 0, 8) . '...' .
                ', endpoint: ' . request()->path()
            );
            return ['confirmed' => false, 'email' => null];
        }

        $verified = $verifier->verify(
            (string) $social_provider_id,
            $social_provider_token ? (string) $social_provider_token : null,
            (string) $social_provider_user_id
        );
        if ($verified === null) {
            return null;
        }

        return ['confirmed' => true, 'email' => $verified['email']];
    }

    /**
     *
     * @OA\Post(
     *     path="/users",
     *     tags={"Users"},
     *     summary="Create a new user",
     *     description="",
     *     operationId="v4_internal_user.store",
     *     @OA\RequestBody(required=true, description="Information supplied for user creation", @OA\MediaType(mediaType="application/json",
     *          @OA\Schema(
     *              @OA\Property(property="email",                   ref="#/components/schemas/User/properties/email"),
     *              @OA\Property(property="name",                    ref="#/components/schemas/User/properties/name"),
     *              @OA\Property(property="password",                ref="#/components/schemas/User/properties/password"),
     *              @OA\Property(property="project_id",              ref="#/components/schemas/ProjectMember/properties/project_id"),
     *              @OA\Property(property="subscribed",              ref="#/components/schemas/ProjectMember/properties/subscribed"),
     *              @OA\Property(property="social_provider_id",      ref="#/components/schemas/Account/properties/provider_id"),
     *              @OA\Property(property="social_provider_user_id", ref="#/components/schemas/Account/properties/provider_user_id"),
     *              @OA\Property(
     *                  property="social_provider_token",
     *                  type="string",
     *                  description="Required for a social sign-up, as for POST /login: the token the provider gave
     *                               the app. The API checks with the provider that it was issued to this app for
     *                               `social_provider_user_id`; a missing or unconfirmed token returns 401 and no
     *                               user is created. Only the email the provider confirms is stored.",
     *                  example="eyJhbGciOiJSUzI1NiIsImtpZCI6Ii4uLiJ9..."
     *              ),
     *          )
     *     )),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_internal_user_index"))
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Social sign-up: `social_provider_token` is missing or the provider does not confirm it.
     *                      No user is created"
     *     )
     * )
     *
     * @param Request $request
     *
     * @return mixed
     */
    public function store(Request $request)
    {
        $invalid = $this->validateUser();
        if ($invalid) {
            return $invalid;
        }

        // A social sign-up is checked with the provider, as a social sign-in is, before the user is created.
        // The provider values are read once, from the request body the validator checked, and the same
        // values are verified and stored.
        $email = $request->input('email');
        $social_provider_id = $request->input('social_provider_id');
        $social_provider_user_id = $request->input('social_provider_user_id');
        if ($social_provider_id) {
            $social_provider_token = $request->input('social_provider_token');

            foreach ([$social_provider_id, $social_provider_user_id, $social_provider_token] as $value) {
                if ($value !== null && !is_scalar($value)) {
                    return $this->setStatusCode(401)->replyWithError(trans('auth.failed'));
                }
            }
            // The provider user id is stored as text, so it is compared as text.
            if ($social_provider_user_id !== null) {
                $social_provider_user_id = (string) $social_provider_user_id;
            }

            $provider_check = $this->checkSocialProviderToken(
                $social_provider_id,
                $social_provider_user_id,
                $social_provider_token
            );
            if ($provider_check === null) {
                return $this->setStatusCode(401)->replyWithError(trans('auth.failed'));
            }

            // Only the email the provider confirms is stored; without a token (a key on the temporary
            // list) there is none. The validator refused a request email that another user already
            // has (422), so the same person does not get a second account; a confirmed email that
            // another user already has is refused the same way.
            $email = $provider_check['email'];
            if ($email !== null && User::where('email', $email)->exists()) {
                return $this->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY)->replyWithError(
                    ['email' => [trans('validation.unique', ['attribute' => 'email'])]]
                );
            }
        }

        $user = User::create([
            'email' => $email,
            'name' => $request->name,
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'token' => unique_random(
                config('database.connections.dbp_users.database') . '.users',
                'token'
            ),
            'activated' => 0,
            'notes' => $request->notes,
            'password' => \Hash::make($request->password)
        ]);

        $sex = checkParam('sex') ?? 0;
        Profile::create([
            'user_id' => $user->id,
            'bio' => $request->bio,
            'address_1' => $request->address_1,
            'address_2' => $request->address_2,
            'address_3' => $request->address_3,
            'city' => $request->city,
            'state' => $request->state,
            'zip' => $request->zip,
            'country_id' => $request->country_id,
            'avatar' => $request->avatar,
            'phone' => $request->phone,
            'birthday' => $request->birthday,
            'sex' => $sex
        ]);

        if ($request->project_id) {
            $user_role = Role::where('slug', 'user')->first();
            if (!$user_role) {
                return $this->setStatusCode(404)->replyWithError(
                    'The Roles table has not been populated'
                );
            }
            $user->projectMembers()->create([
                'project_id' => $request->project_id,
                'role_id' => $user_role->id,
                'subscribed' => $request->subscribed ?? 0
            ]);
        }
        if ($social_provider_id) {
            $user->accounts()->create([
                'project_id' => $request->project_id,
                'provider_id' => $social_provider_id,
                'provider_user_id' => $social_provider_user_id
            ]);
        }

        $token = Str::random(60);

        APIToken::create([
            'user_id' => $user->id,
            'api_token' => hash('sha256', $token)
        ]);

        $user->api_token = $token;

        if (!$this->api) {
            Auth::login($user, true);
            return redirect()->to('home');
        }

        return $this->setStatusCode(200)->reply(
            fractal($user, new UserTransformer())->addMeta([
                'success' => 'User created'
            ])
        );
    }

    /**
     *
     * @OA\Put(
     *     path="/users/{id}",
     *     tags={"Users"},
     *     summary="Update an existing user",
     *     description="",
     *     operationId="v4_internal_user.update",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="id", in="path", description="The user ID for which to retrieve info.", required=true, @OA\Schema(ref="#/components/schemas/User/properties/id")),
     *     @OA\RequestBody(required=true, description="Information supplied for updating an existing user", @OA\MediaType(mediaType="application/json",
     *          @OA\Schema(
     *              @OA\Property(property="nickname",                ref="#/components/schemas/User/properties/nickname"),
     *              @OA\Property(property="avatar",                  ref="#/components/schemas/User/properties/avatar"),
     *              @OA\Property(property="email",                   ref="#/components/schemas/User/properties/email"),
     *              @OA\Property(property="name",                    ref="#/components/schemas/User/properties/name"),
     *              @OA\Property(property="project_id",              ref="#/components/schemas/ProjectMember/properties/project_id"),
     *              @OA\Property(property="subscribed",              ref="#/components/schemas/ProjectMember/properties/subscribed"),
     *              @OA\Property(property="social_provider_id",      ref="#/components/schemas/Account/properties/provider_id"),
     *              @OA\Property(property="social_provider_user_id", ref="#/components/schemas/Account/properties/provider_user_id"),
     *          )
     *     )),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_internal_user_index"))
     *     ),
     *     @OA\Response(response=401, description="The user token is missing or invalid"),
     *     @OA\Response(response=403, description="The user token does not belong to the requested user")
     * )
     *
     * @param Request $request
     * @param         $id
     *
     * @return mixed
     */
    public function update(Request $request, $id)
    {
        // Retrieve User
        $user = User::with('projects')
            ->whereId($id)
            ->first();
        if (!$user) {
            return $this->setStatusCode(HttpResponse::HTTP_NOT_FOUND)->replyWithError(
                trans(
                    'api.users_errors_404_email',
                    ['email' => request()->email],
                    $GLOBALS['i18n_iso']
                )
            );
        }

        // Without the user's own token (grace list), email and password stay as they are
        $on_grace = UserTokenOwner::graceScope($request) !== null;
        if ($on_grace
            && (($request->input('password') !== null && $request->input('password') !== '')
                || ($request->has('email') && $request->email !== $user->email))
        ) {
            return $this->setStatusCode(HttpResponse::HTTP_FORBIDDEN)->replyWithError(
                'Email and password can only be changed with the user\'s own token.'
            );
        }

        // Validate Request
        // On the grace list the email is absent or equal to the stored one
        $invalidRequest = $this->validateUser($on_grace ? false : $user->email !== $request->email);
        if ($invalidRequest) {
            return $invalidRequest;
        }

        // Validate User
        $unauthorized_user = $this->unauthorizedToAlterUsers();
        if ($unauthorized_user) {
            return $unauthorized_user;
        }

        // If the request does not originate from an admin
        $user_projects = $user->projects->pluck('id');
        $developer_projects = $this->user->projectMembers
            ->whereIn('role_id', [2, 3, 4])
            ->pluck('project_id');

        if (!$developer_projects->contains(request()->project_id)) {
            return $this->setStatusCode(HttpResponse::HTTP_UNAUTHORIZED)->replyWithError(
                trans(
                    'api.projects_developer_not_a_member',
                    [],
                    $GLOBALS['i18n_iso']
                )
            );
        }

        if ($developer_projects->intersect($user_projects)->count() === 0) {
            $project = Project::where('id', request()->project_id)->first();
            if (!$project) {
                return $this->setStatusCode(HttpResponse::HTTP_NOT_FOUND)->replyWithError(
                    trans('api.projects_404')
                );
            }
            $connection = $user->projectMembers()->create([
                'user_id' => $user->id,
                'project_id' => $project->id,
                'role_id' => 'user',
                'token' => unique_random(
                    config('database.connections.dbp_users.database') .
                        '.project_members',
                    'token'
                ),
                'subscribed' => false
            ]);

            Mail::to($user->email)->send(
                new ProjectVerificationEmail($connection, $project)
            );
            return $this->setStatusCode(HttpResponse::HTTP_UNAUTHORIZED)->replyWithError(
                trans(
                    'api.projects_users_needs_to_connect',
                    [],
                    $GLOBALS['i18n_iso']
                )
            );
        }

        // Fetch Data
        $user_data = $request->only([
            'name',
            'first_name',
            'last_name',
            'email',
            'password',
            'notes',
            'freshchat_restore_id',
        ]);
        // The password is stored hashed, as on sign-up; an empty password leaves the current one.
        if (isset($user_data['password']) && $user_data['password'] !== '') {
            $user_data['password'] = \Hash::make($user_data['password']);
        } else {
            unset($user_data['password']);
        }
        $user->fill($user_data)->save();

        if (!$user->profile) {
            Profile::create(['user_id' => $user->id]);
            $user = User::with('projects')
                ->whereId($id)
                ->first();
        }

        if ($request->profile && is_array($request->profile)) {
            // The profile belongs to the user of the path: its key and timestamps are not taken from the request.
            $user->profile->fill(Arr::except($request->profile, ['user_id', 'created_at', 'updated_at']));
            if (isset($user->profile['country_id'])) {
                $valid_country_id = Profile::IsValidCountry($user->profile['country_id']);
                if (!$valid_country_id) {
                    return $this->setStatusCode(HttpResponse::HTTP_BAD_REQUEST)->replyWithError(
                        trans('api.countries_errors_404')
                    );
                }
                $user->profile['country_id'] = $valid_country_id;
            }
            
            $user->profile->save();
        }

        if ($this->api) {
            if ($on_grace) {
                return $this->reply(['success' => 'User updated']);
            }
            return $this->reply(['success' => 'User updated', 'user' => $user]);
        }
        return view('dashboard.users.show', $id);
    }

    /**
     *
     * @OA\Delete(
     *     path="/users",
     *     tags={"Users"},
     *     summary="Delete an existing user",
     *     description="",
     *     operationId="v4_internal_user.destroy",
     *     security={{"api_token":{}}},
     *     @OA\RequestBody(required=true, description="Either `password` or the `social_provider_user_id` & `social_provider_id` are required for user deletion", @OA\MediaType(mediaType="application/json",
     *          @OA\Schema(
     *              @OA\Property(property="password",                  ref="#/components/schemas/User/properties/password"),
     *              @OA\Property(property="social_provider_user_id",   ref="#/components/schemas/Account/properties/provider_user_id"),
     *              @OA\Property(property="social_provider_id",        ref="#/components/schemas/Account/properties/provider_id"),
     *          )
     *     )),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(type="string"))
     *     ),
     *     @OA\Response(response=403, description="The user_id of the request does not belong to the user token")
     * )
     *
     * @return Response
     */
    public function destroy(Request $request)
    {
        $user = $request->user();
        $password = checkParam('password');
        $social_provider_user_id = checkParam('social_provider_user_id');
        $social_provider_id = checkParam('social_provider_id');

        $user = User::with('accounts')
            ->where('id', $user->id)
            ->first();
        $access_granted = false;
        if ($password) {
            $oldPassword = \Hash::check(md5($password), $user->password);
            $newPassword = \Hash::check($password, $user->password);
            $access_granted = $oldPassword || $newPassword;
        } elseif ($social_provider_id) {
            $account = $user->accounts
                ->where('provider_id', $social_provider_id)
                ->where('provider_user_id', $social_provider_user_id)
                ->first();
            $access_granted = $account;
        }

        if (!$access_granted) {
            return $this->setStatusCode(401)->replyWithError(
                trans('auth.failed')
            );
        }

        // Overwrite notes
        Note::where('user_id', $user->id)->update([
            'notes' => encrypt('Deleted user note')
        ]);

        // Delete accounts
        Account::where('user_id', $user->id)->delete();

        // Overwrite personal user information and soft delete account
        $user
            ->fill([
                'name' => 'deleted',
                'first_name' => 'deleted',
                'last_name' => 'user',
                'email' => $user->id . '@deleted.com',
                'password' => Str::random(40)
            ])
            ->save();

        $user->delete();

        return $this->reply('User successfully deleted');
    }

    /**
     * @OA\Post(
     *     path="/token/validate",
     *     tags={"Users"},
     *     summary="Validate user api_token ",
     *     operationId="v4_internal_api_token.validate",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(
     *          name="renew_token",
     *          in="query",
     *          @OA\Schema(type="boolean"),
     *          description="Renew the user token"
     *     ),
     *     @OA\Parameter(
     *          name="user_details",
     *          in="query",
     *          @OA\Schema(type="boolean"),
     *          description="Retrieve user details"
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(type="object",@OA\Property(property="valid", type="boolean")))
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="unsuccessful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(type="object",@OA\Property(property="valid", type="boolean", example=false)))
     *     )
     * )
     * @param Request $request
     *
     * @return mixed
     */
    public function validateApiToken(Request $request)
    {
        $user = $request->user();
        if (empty($user)) {
            return $this->setStatusCode(401)->reply(['valid' => false]);
        }

        $user_details = checkBoolean('user_details');

        $renew_token = checkBoolean('renew_token');

        $response = ['valid' => true];
        $api_token = checkParam('api_token');

        if ($renew_token) {
            $api_token = APIToken::where(
                'api_token',
                hash('sha256', $api_token)
            )->first();
            $api_token->delete();
            $token = Str::random(60);
            APIToken::create([
                'user_id' => $user->id,
                'api_token' => hash('sha256', $token)
            ]);
            $user->api_token = $token;
            $response['api_token'] = $token;
        } else {
            $user->api_token = $api_token;
        }

        if ($user_details) {
            $api_token = $user->api_token;
            $user = User::with('accounts', 'profile')
                ->where('id', $user->id)
                ->first();
            $user->api_token = $api_token;
            $response['user'] = $user;
        }

        return $this->reply($response);
    }

    public function verify($token)
    {
        $user = User::where('email_token', $token)->first();
        if (!$user) {
            return $this->setStatusCode(404)->replyWithError(
                trans('api.users_errors_404', ['param' => $token])
            );
        }
        $user->verified = 1;
        $user->save();
        \Auth::login($user);
        $this->guard()->login($user);
        return redirect()->route('home');
    }

    /**
     * @return bool
     */
    private function unauthorizedToAlterUsers()
    {
        if ($this->user === null) {
            return $this->setStatusCode(401)->replyWithError(
                trans('api.auth_key_validation_failed')
            );
        }
        $developer = $this->user->projectMembers
            ->where('slug', 'developer')
            ->first();
        if ($developer !== null) {
            return $this->setStatusCode(401)->replyWithError(
                trans('api.auth_user_validation_failed')
            );
        }
        return false;
    }

    private function availableProjects()
    {
        $role = Role::where('slug', 'developer')->first();
        if (!$role) {
            return $this->setStatusCode(404)->replyWithError(
                'The Roles table has not been populated'
            );
        }
        $user = $this->user;
        if (!$user) {
            $user = Key::whereKey($this->key)->first()->user;
        }
        $userWithProjects = $user->load([
            'projectMembers' => function ($query) use ($role) {
                $query->where('role_id', $role->id);
            }
        ]);

        return $userWithProjects->projectMembers
            ->pluck('project_id')
            ->toArray();
    }

    /**
     * Return Validate User
     * If the user is invalid return the errors, otherwise return false.
     *
     * @return Validator|bool
     */
    private function validateUser($validate_email = true)
    {
        $rules = [
            'project_id' => 'required|exists:dbp_users.projects,id',
            'social_provider_id' => 'required_with:social_provider_user_id',
            'social_provider_user_id'
                => 'unique_social_provider:dbp_users.user_accounts,social_provider_user_id,social_provider_id',
            'name' => 'string|max:191|nullable',
            'first_name' => 'string|max:64|nullable',
            'last_name' => 'string|max:64|nullable',
            'remember_token' => 'max:100',
            'verified' => 'boolean',
            'password' =>
                request()->method() === 'POST'
                    ? 'required_without:social_provider_id|min:8'
                    : 'nullable|string|min:8'
        ];

        // An email with a line break is refused even when it is not checked otherwise.
        $rules['email'] = [new NoLineBreaks()];
        if ($validate_email) {
            $rules['email'] = [
                'required_without:social_provider_user_id',
                'unique:dbp_users.users,email',
                new NoLineBreaks(),
            ];
        }

        Validator::extend('unique_social_provider', AccountValidator::class);

        $validator = Validator::make(request()->all(), $rules);

        // The validator skips its rules for a value of only spaces, so such a password is checked here.
        if (request()->method() !== 'POST') {
            $validator->after(function ($validator) {
                $password = request()->input('password');
                if (is_string($password) && $password !== '' && trim($password) === '') {
                    $validator->errors()->add('password', 'The password must not be only spaces.');
                }
            });
        }

        if ($validator->fails()) {
            return $this->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY)->replyWithError(
                $validator->errors()
            );
        }
        return false;
    }

    /**
     * Return Validate UserLogin
     * If the login params are invalid return the errors, otherwise return false.
     *
     * @return Validator|bool
     */
    private function invalidUserLogin()
    {
        $rules = [
          'email'       => 'required|exists:dbp_users.users,email',
          'project_id'  => 'required|exists:dbp_users.projects,id',
        ];

        $validator = Validator::make(request()->all(), $rules);

        if ($validator->fails()) {
            return $this->setStatusCode(422)->replyWithError($validator->errors());
        }
        return false;
    }

    public function adminLogin(Request $request)
    {
        if (!$this->api && $request->method() !== 'POST') {
            if (!Auth::guest()) {
                return redirect()->to(route('api_key.dashboard'));
            }
            return view('api_key.login');
        }

        $email = checkParam('email');
        $password = checkParam('password');
        if (!is_string($email) || $email === '' || is_array($password)) {
            return redirect()
                ->back()
                ->withErrors(['auth.failed' => trans('auth.failed')])
                ->withInput();
        }

        // The same per-account limit as the API sign-in, so a locked account stays locked here.
        $signin_limiter = app(SignInLimiter::class);
        $signin_key = $signin_limiter->key($email);
        if (!$signin_limiter->attempt($signin_key)) {
            $retry_after = $signin_limiter->availableIn($signin_key);
            return $this->replyWithTooManyAttempts(
                trans('auth.throttle', ['seconds' => $retry_after]),
                $retry_after
            );
        }

        $user = $this->loginWithEmail($email, $password);
        if ($user) {
            $signin_limiter->clear($signin_key);
        }

        if (!$user) {
            return redirect()
                ->back()
                ->withErrors(['auth.failed' => trans('auth.failed')])
                ->withInput();
        }

        Auth::login($user, true);
        return redirect()->to(route('api_key.dashboard'));
    }

    public function adminLogout()
    {
        Auth::logout();
        return redirect()->to(route('api_key.login'));
    }
}
