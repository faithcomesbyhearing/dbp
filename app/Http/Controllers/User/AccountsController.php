<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\APIController;

use App\Models\User\Account;
use App\Models\User\ProjectMember;
use App\Models\User\User;
use Illuminate\Http\Request;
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
     *     @OA\Parameter(name="user_id", in="query", description="The User ID", required=true,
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
     *                  @OA\Property(property="provider_user_id",type="string")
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
        return $this->reply($user->accounts->all());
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
