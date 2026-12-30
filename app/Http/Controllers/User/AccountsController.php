<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\APIController;

use App\Http\Middleware\UserTokenOwner;
use App\Models\User\Account;
use App\Models\User\ProjectMember;
use App\Models\User\User;
use App\Services\Auth\SocialTokenVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Validator;

class AccountsController extends APIController
{
    /**
     *
     * @OA\Get(
     *     path="/accounts",
     *     tags={"Users"},
     *     summary="List the Accounts",
     *     description="",
     *     operationId="v4_internal_user_accounts.index",
     *     @OA\Parameter(name="project_id", in="query", description="The Project ID", required=true,
     *          @OA\Schema(ref="#/components/schemas/Project/properties/id")),
     *     @OA\Parameter(name="user_id", in="query", description="The User ID. Without the user's api_token, only
     *          an API key on the temporary account_read grace list (old Bible.is app) may name it.", required=true,
     *          @OA\Schema(ref="#/components/schemas/User/properties/id")),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_internal_user_accounts.index"))
     *     )
     * )
     *
     * @OA\Schema(
     *     title="v4_internal_user_accounts.index",
     *     type="array",
     *     description="v4_internal_user_accounts.index",
     *     schema="v4_internal_user_accounts.index",
     *     @OA\Xml(name="v4_internal_user_accounts.index"),
     *     @OA\Items(
     *          @OA\Property(property="project_id",       ref="#/components/schemas/Project/properties/id"),
     *          @OA\Property(property="provider_id",      ref="#/components/schemas/Account/properties/provider_id"),
     *          @OA\Property(property="provider_user_id", ref="#/components/schemas/Account/properties/provider_user_id"),
     *          @OA\Property(property="created_at",       ref="#/components/schemas/Account/properties/created_at"),
     *          @OA\Property(property="updated_at",       ref="#/components/schemas/Account/properties/updated_at")
     *     )
     * )
     *
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $user = $this->verifyProjectUserConnection($this->requestUserId());
        if (!$user instanceof User) {
            return $user;
        }

        return $this->reply($user->accounts);
    }


    /**
     * Store a newly created resource in storage.
     *
     * @OA\Post(
     *     path="/accounts",
     *     tags={"Users"},
     *     summary="Create a new Account",
     *     description="Associate a social media account with a different user.",
     *     operationId="v4_internal_user_accounts.store",
     *     @OA\Parameter(name="project_id", in="query", description="The Project ID", required=true,
     *          @OA\Schema(ref="#/components/schemas/Project/properties/id")),
     *     @OA\Parameter(name="user_id", in="query", description="The User ID", required=true,
     *          @OA\Schema(ref="#/components/schemas/User/properties/id")),
     *     @OA\RequestBody(required=true, description="Information supplied for user account creation",
     *          @OA\MediaType(mediaType="application/json",
     *              @OA\Schema(
     *                  @OA\Property(property="provider_id", type="string"),
     *                  @OA\Property(property="provider_user_id",type="string"),
     *                  @OA\Property(
     *                      property="provider_token",
     *                      type="string",
     *                      description="Only for a call without the user's api_token (API key on the account link
     *                                   grace list): the provider's token (Google ID token, Facebook access token).
     *                                   The provider must confirm it for `provider_user_id` and confirm the user's
     *                                   email, otherwise the call returns 401. Not needed only for an API key on
     *                                   the temporary account_link_unverified list (old Bible.is app)."
     *                  )
     *              )
     *          )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/Account"))
     *     )
     * )
     *
     * @param  \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $invalidAccount = $this->invalidAccount();
        if ($invalidAccount) {
            return $invalidAccount;
        }

        $user = $this->verifyProjectUserConnection($this->requestUserId());
        if (!$user instanceof User) {
            return $user;
        }

        if (UserTokenOwner::graceScope($request) !== null && !$this->isUnverifiedGraceLink($request, $user)) {
            $unconfirmed = $this->unconfirmedGraceLink($request, $user);
            if ($unconfirmed) {
                return $unconfirmed;
            }
        }

        $account = $user->accounts()->updateOrCreate([
            'project_id' => $request->project_id,
            'provider_id' => $request->provider_id
        ], ['provider_user_id' => $request->provider_user_id]);
        return $this->reply($account);
    }

    /**
     * Update the specified resource in storage.
     *
     * @OA\Put(
     *     path="/accounts",
     *     tags={"Users"},
     *     summary="Update a specific Account",
     *     description="",
     *     operationId="v4_internal_user_accounts.update",
     *     @OA\Parameter(name="project_id", in="query", description="The Project ID", required=true,
     *          @OA\Schema(ref="#/components/schemas/Project/properties/id")),
     *     @OA\Parameter(name="user_id", in="query", description="The User ID", required=true,
     *          @OA\Schema(ref="#/components/schemas/User/properties/id")),
     *     @OA\Parameter(name="provider_id", in="query", description="The Provider ID", required=true,
     *          @OA\Schema(ref="#/components/schemas/Account/properties/provider_id")),
     *     @OA\Parameter(name="provider_user_id", in="query", description="The Provider User ID", required=true,
     *          @OA\Schema(ref="#/components/schemas/Account/properties/provider_user_id")),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/Account"))
     *     )
     * )
     *
     * @param  \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response
     * @internal param int $id
     *
     */
    public function update(Request $request)
    {
        $invalidAccount = $this->invalidAccount();
        if ($invalidAccount) {
            return $invalidAccount;
        }

        $user = $this->verifyProjectUserConnection($this->requestUserId());
        if (!$user instanceof User) {
            return $user;
        }

        $provider_id  = checkParam('provider_id');
        $project_id   = checkParam('project_id');


        $account = Account::where('provider_id', $provider_id)
            ->where('user_id', $user->id)
            ->where('project_id', $project_id)->first();

        if (!$account) {
            return $this->setStatusCode(404)->replyWithError('Account not found');
        }
        $account->update($request->only(['provider_user_id']));

        return $this->reply($account);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @OA\Delete(
     *     path="/accounts",
     *     tags={"Users"},
     *     summary="Delete an account",
     *     description="",
     *     operationId="v4_internal_user_accounts.delete",
     *     @OA\Parameter(name="project_id", in="query", description="The Project ID", required=true,
     *          @OA\Schema(ref="#/components/schemas/Project/properties/id")),
     *     @OA\Parameter(name="user_id", in="query", description="The User ID", required=true,
     *          @OA\Schema(ref="#/components/schemas/User/properties/id")),
     *     @OA\Parameter(name="provider_id", in="query", description="The Provider ID", required=true,
     *          @OA\Schema(ref="#/components/schemas/Account/properties/provider_id")),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/Account"))
     *     )
     * )
     *
     * @param $account_id
     *
     * @return \Illuminate\Http\Response
     * @internal param int $id
     *
     */
    public function destroy()
    {
        $provider_id  = checkParam('provider_id');
        $project_id   = checkParam('project_id');

        $user     = $this->verifyProjectUserConnection($this->requestUserId());
        if (!$user instanceof User) {
            return $user;
        }

        $accounts = $user->accounts;
        $account  = $accounts->where('provider_id', $provider_id)
            ->where('user_id', $user->id)
            ->where('project_id', $project_id)->first();
        if (!$account) {
            return $this->setStatusCode(404)->replyWithError('Account not found');
        }

        $account->delete();

        // Without the user's own token (grace list) the caller is not known to be the user,
        // so the user's remaining links are not shown.
        if (UserTokenOwner::graceScope(request()) !== null) {
            return $this->reply([]);
        }

        return $this->reply($user->accounts->all());
    }

    /**
     * Whether a link without the user's token (grace list) is accepted without a provider token:
     * only when none is sent and the API key is on auth.account_link_unverified, the
     * old Bible.is app's key, whose client never sends one. A provider token that is sent is
     * always verified. Logged as a warning, like a social sign-in without a provider token.
     */
    private function isUnverifiedGraceLink(Request $request, User $user): bool
    {
        $provider_token = $request->input('provider_token');
        if ($provider_token !== null && $provider_token !== '') {
            return false;
        }

        if (!UserTokenOwner::isKeyOnList($this->key, 'auth.account_link_unverified')) {
            return false;
        }

        Log::warning(
            'account link without a user token and without a provider token accepted' .
            ' (key on account_link_unverified). provider_id: ' . $request->input('provider_id') .
            ', user_id: ' . $user->id . ', key: ' . substr((string) $this->key, 0, 8) . '...'
        );

        return true;
    }

    /**
     * A link made without the user's own token (grace list) names its user only by user_id, so the
     * caller must prove the link is the user's: the provider must confirm provider_token for
     * provider_user_id and confirm an email that is the user's email. Otherwise anyone could link
     * their own provider account to another user and then sign in as that user with it.
     *
     * Returns the 401 reply when the link is not confirmed, otherwise null.
     *
     * @return \Illuminate\Http\JsonResponse|null
     */
    private function unconfirmedGraceLink(Request $request, User $user)
    {
        $provider_token = $request->input('provider_token');
        $verified = app(SocialTokenVerifier::class)->verify(
            (string) $request->input('provider_id'),
            is_string($provider_token) ? $provider_token : null,
            (string) $request->input('provider_user_id')
        );

        $user_email = strtolower(trim((string) $user->email));
        $confirmed_email = $verified !== null ? strtolower(trim((string) $verified['email'])) : '';
        if ($verified === null || $user_email === '' || $confirmed_email !== $user_email) {
            Log::warning(
                'account link without a user token refused: the provider did not confirm the account for' .
                ' the user. provider_id: ' . $request->input('provider_id') . ', user_id: ' . $user->id
            );
            return $this->setStatusCode(401)->replyWithError(trans('auth.failed'));
        }

        return null;
    }

    /**
     * The user the call works on: the user of the user token, or the user_id parameter
     * when the call runs without a token on the grace list.
     */
    private function requestUserId()
    {
        $token_user = request()->user();

        return $token_user ? $token_user->id : checkParam('user_id');
    }

    /**
     * Returns the user when it is a member of the requested project, otherwise the error response.
     *
     * @return User|\Illuminate\Http\JsonResponse
     */
    private function verifyProjectUserConnection($user_id)
    {
        $project_id = checkParam('project_id');

        $project_member = ProjectMember::where('project_id', $project_id)->where('user_id', $user_id)->first();
        if (!$project_member || !isset($project_member->user)) {
            return $this->setStatusCode(404)->replyWithError(trans('api.project_users_404'));
        }

        return $project_member->user;
    }

    /**
     * Ensure the current Account change is valid
     *
     * @return mixed
     */
    private function invalidAccount()
    {
        $requiredCondition = request()->method() === 'POST' || request()->method() === 'PUT' ? 'required|' : '';
        $validator = Validator::make(request()->all(), [
            'user_id'             => $requiredCondition . 'exists:dbp_users.users,id',
            'provider_id'         => $requiredCondition . 'string|in:cookie,facebook,google,twitter,test',
            'provider_user_id'    => $requiredCondition . 'string',
        ]);

        if ($validator->fails()) {
            return $this->setStatusCode(422)->replyWithError($validator->errors());
        }

        return null;
    }
}
