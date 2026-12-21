<?php

namespace Tests\Feature;

use App\Services\Auth\SocialTokenVerifier;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\UserOwnershipFixtures;
use Tests\TestCase;

class UserProfileAccountsOwnershipTest extends TestCase
{
    use UserOwnershipFixtures;

    private const FORBIDDEN_MESSAGE = 'This user token does not belong to the requested user.';

    private const CONFIRMED_PROVIDER_TOKEN = 'ownership-test-confirmed-provider-token';

    private string $userBProviderUserId = 'ownership-test-b-provider-user';

    protected function setUp(): void
    {
        parent::setUp();

        $language_id = (int) DB::connection('dbp')->table('languages')->where('iso', 'eng')->value('id');
        if ($language_id === 0) {
            $this->markTestSkipped('Needs the English language row (iso eng) in the dbp database.');
        }

        $this->createUserOwnershipFixtures();

        // Profile update needs the key owner in the project with a developer role id (2, 3 or 4).
        $developer_role_id = (int) DB::connection('dbp_users')->table('roles')
            ->whereIn('id', [2, 3, 4])
            ->orderBy('id')
            ->value('id');
        if ($developer_role_id === 0) {
            $this->markTestSkipped('Needs a role with id 2, 3 or 4 in the dbp_users database.');
        }
        DB::connection('dbp_users')->table('project_members')->insert([
            'user_id' => $this->developerId,
            'project_id' => $this->projectId,
            'role_id' => $developer_role_id,
            'subscribed' => 0,
        ]);

        DB::connection('dbp_users')->table('user_accounts')->insert([
            'user_id' => $this->userBId,
            'project_id' => $this->projectId,
            'provider_id' => 'test',
            'provider_user_id' => $this->userBProviderUserId,
        ]);

        config([
            'auth.compat_users.api_keys.user_data_access' => $this->apiKey,
            'auth.user_token_grace.profile_update' => '',
            'auth.user_token_grace.account_link' => '',
            'auth.user_token_grace.account_unlink' => '',
            'auth.user_token_grace.account_read' => '',
            'auth.account_link_unverified' => '',
        ]);
    }

    protected function tearDown(): void
    {
        $this->deleteUserOwnershipFixtures();

        parent::tearDown();
    }

    /**
     * @group user_ownership
     * @test
     */
    public function account_calls_without_a_user_token_are_unauthorized(): void
    {
        foreach ($this->accountCalls($this->userAId) as $label => [$method, $route, $params, $data]) {
            $response = $this->callApi($method, $route, $params, $data);

            $this->assertSame(401, $response->getStatusCode(), $label . ' without a user token must return 401.');
            $response->assertJson(['status_code' => 401]);
        }

        $this->assertDatabaseMissing('user_accounts', ['user_id' => $this->userAId], 'dbp_users');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function account_calls_with_another_users_token_are_forbidden(): void
    {
        foreach ($this->accountCalls($this->userBId) as $label => [$method, $route, $params, $data]) {
            $response = $this->callApi($method, $route, $params, $data, $this->userAToken);

            $this->assertSame(
                403,
                $response->getStatusCode(),
                $label . ' with the token of user A on user B must return 403.'
            );
            $response->assertJson([
                'error' => [
                    'message' => self::FORBIDDEN_MESSAGE,
                    'status_code' => 403,
                ],
            ]);
        }

        $this->assertDatabaseHas('user_accounts', [
            'user_id' => $this->userBId,
            'project_id' => $this->projectId,
            'provider_id' => 'test',
            'provider_user_id' => $this->userBProviderUserId,
        ], 'dbp_users');
        $this->assertDatabaseMissing('user_accounts', ['user_id' => $this->userAId], 'dbp_users');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_user_links_updates_lists_and_unlinks_an_account_with_own_token(): void
    {
        $account = ['user_id' => $this->userAId, 'project_id' => $this->projectId, 'provider_id' => 'test'];

        $this->callApi(
            'POST',
            'v4_internal_user_accounts.store',
            [],
            $account + ['provider_user_id' => 'provider-user-a'],
            $this->userAToken
        )->assertStatus(200);
        $this->assertDatabaseHas('user_accounts', $account + ['provider_user_id' => 'provider-user-a'], 'dbp_users');

        $this->callApi(
            'PUT',
            'v4_internal_user_accounts.update',
            [],
            $account + ['provider_user_id' => 'provider-user-a-2'],
            $this->userAToken
        )->assertStatus(200);
        $this->assertDatabaseHas('user_accounts', $account + ['provider_user_id' => 'provider-user-a-2'], 'dbp_users');

        $this->callApi(
            'GET',
            'v4_internal_user_accounts.index',
            ['user_id' => $this->userAId, 'project_id' => $this->projectId],
            [],
            $this->userAToken
        )->assertStatus(200)->assertJsonPath('0.provider_user_id', 'provider-user-a-2');

        $this->callApi('DELETE', 'v4_internal_user_accounts.destroy', $account, [], $this->userAToken)
            ->assertStatus(200);
        $this->assertDatabaseMissing('user_accounts', ['user_id' => $this->userAId], 'dbp_users');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_key_on_the_account_link_grace_list_links_without_a_token_for_that_call_only(): void
    {
        config(['auth.user_token_grace.account_link' => 'some-other-key, ' . $this->apiKey]);
        $this->confirmProviderTokens($this->userAEmail);
        $account = ['user_id' => $this->userAId, 'project_id' => $this->projectId, 'provider_id' => 'test'];

        $this->callApi('POST', 'v4_internal_user_accounts.store', [], $account + [
            'provider_user_id' => 'grace-link',
            'provider_token' => self::CONFIRMED_PROVIDER_TOKEN,
        ])->assertStatus(200);
        $this->assertDatabaseHas('user_accounts', $account + ['provider_user_id' => 'grace-link'], 'dbp_users');

        // The link grace does not cover unlink, profile update, list or update.
        $this->callApi('DELETE', 'v4_internal_user_accounts.destroy', $account)->assertStatus(401);
        $this->assertDatabaseHas('user_accounts', $account + ['provider_user_id' => 'grace-link'], 'dbp_users');
        $this->updateProfile($this->userAId, ['name' => 'Renamed by grace'])->assertStatus(401);
        $this->assertUserName($this->userAId, 'Ownership test a');
        $this->callApi(
            'GET',
            'v4_internal_user_accounts.index',
            ['user_id' => $this->userAId, 'project_id' => $this->projectId]
        )->assertStatus(401);
        $this->callApi('PUT', 'v4_internal_user_accounts.update', [], $account + ['provider_user_id' => 'changed'])
            ->assertStatus(401);
        $this->assertDatabaseHas('user_accounts', $account + ['provider_user_id' => 'grace-link'], 'dbp_users');

        // A grace unlink does not show the user's other links to a caller without the user's token.
        DB::connection('dbp_users')->table('user_accounts')->insert([
            'user_id' => $this->userAId,
            'project_id' => $this->projectId,
            'provider_id' => 'google',
            'provider_user_id' => 'other-link-of-a',
        ]);
        config(['auth.user_token_grace.account_unlink' => $this->apiKey]);
        $response = $this->callApi('DELETE', 'v4_internal_user_accounts.destroy', $account);
        $response->assertStatus(200)->assertExactJson([]);
        $this->assertStringNotContainsString('other-link-of-a', $response->getContent());
        $this->assertDatabaseMissing('user_accounts', $account, 'dbp_users');
        $this->assertDatabaseHas('user_accounts', [
            'user_id' => $this->userAId,
            'provider_id' => 'google',
            'provider_user_id' => 'other-link-of-a',
        ], 'dbp_users');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_link_without_a_user_token_needs_a_provider_token_confirmed_for_the_users_email(): void
    {
        config(['auth.user_token_grace.account_link' => $this->apiKey]);
        $account = ['user_id' => $this->userAId, 'project_id' => $this->projectId, 'provider_id' => 'test'];

        // The provider confirms the token, but for an email that is not user A's (the caller's own account).
        $this->confirmProviderTokens('someone-else@example.test');
        $refused = [
            'no provider token' => [],
            'unconfirmed provider token' => ['provider_token' => 'not-confirmed'],
            'provider token for another email' => ['provider_token' => self::CONFIRMED_PROVIDER_TOKEN],
        ];
        foreach ($refused as $label => $token) {
            $response = $this->callApi(
                'POST',
                'v4_internal_user_accounts.store',
                [],
                $account + ['provider_user_id' => 'grace-link'] + $token
            );
            $this->assertSame(401, $response->getStatusCode(), 'Grace link with ' . $label . ' must return 401.');
        }

        // Nor can user B's existing link be taken over by naming user B.
        $this->callApi('POST', 'v4_internal_user_accounts.store', [], [
            'user_id' => $this->userBId,
            'project_id' => $this->projectId,
            'provider_id' => 'test',
            'provider_user_id' => 'attacker-provider-user',
            'provider_token' => self::CONFIRMED_PROVIDER_TOKEN,
        ])->assertStatus(401);

        $this->assertDatabaseMissing('user_accounts', ['user_id' => $this->userAId], 'dbp_users');
        $this->assertDatabaseHas('user_accounts', [
            'user_id' => $this->userBId,
            'provider_id' => 'test',
            'provider_user_id' => $this->userBProviderUserId,
        ], 'dbp_users');

        // A user token needs no provider token, as before. A new controller, as in a separate request.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $this->callApi(
            'POST',
            'v4_internal_user_accounts.store',
            [],
            $account + ['provider_user_id' => 'own-token-link'],
            $this->userAToken
        )->assertStatus(200);
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_key_removed_from_the_grace_list_is_unauthorized_again(): void
    {
        $account = ['user_id' => $this->userAId, 'project_id' => $this->projectId, 'provider_id' => 'test'];

        config(['auth.user_token_grace.account_link' => $this->apiKey]);
        $this->confirmProviderTokens($this->userAEmail);
        $this->callApi('POST', 'v4_internal_user_accounts.store', [], $account + [
            'provider_user_id' => 'grace-link',
            'provider_token' => self::CONFIRMED_PROVIDER_TOKEN,
        ])->assertStatus(200);

        config([
            'auth.user_token_grace.account_link' => '',
            'auth.user_token_grace.account_unlink' => '',
        ]);
        $this->callApi('POST', 'v4_internal_user_accounts.store', [], $account + [
            'provider_user_id' => 'grace-link-2',
            'provider_token' => self::CONFIRMED_PROVIDER_TOKEN,
        ])
            ->assertStatus(401)
            ->assertJson(['status_code' => 401]);
        $this->assertDatabaseHas('user_accounts', $account + ['provider_user_id' => 'grace-link'], 'dbp_users');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_profile_update_cannot_move_the_profile_to_another_user(): void
    {
        $profiles = DB::connection('dbp_users')->table('profiles');
        $profiles->clone()->whereIn('user_id', [$this->userAId, $this->userBId])->delete();

        $this->updateProfile($this->userAId, [
            'profile' => ['user_id' => $this->userBId, 'bio' => 'Bio of user A'],
        ], $this->userAToken)->assertStatus(200);

        $this->assertSame('Bio of user A', $profiles->clone()->where('user_id', $this->userAId)->value('bio'));
        $this->assertFalse(
            $profiles->clone()->where('user_id', $this->userBId)->exists(),
            'User B gets no profile from user A.'
        );
    }

    /**
     * DELETE /users for a social account (the provider id and provider user id instead of the password).
     * The route is protected by UserTokenOwner since #107441; these tests pin the social case (R-404).
     *
     * @group user_ownership
     * @test
     */
    public function a_social_account_delete_without_a_user_token_is_unauthorized(): void
    {
        $user_b_social = ['social_provider_id' => 'test', 'social_provider_user_id' => $this->userBProviderUserId];

        $calls = [
            'without user_id' => $user_b_social,
            'with user_id' => $user_b_social + ['user_id' => $this->userBId],
        ];
        foreach ($calls as $label => $data) {
            $response = $this->deleteUser($data);

            $this->assertSame(401, $response->getStatusCode(), 'Social account delete ' . $label . ' must return 401.');
            $response->assertJson(['status_code' => 401]);
        }

        $this->assertUserNotDeleted($this->userBId);
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_social_account_delete_with_another_users_token_is_forbidden(): void
    {
        $user_b_social = ['social_provider_id' => 'test', 'social_provider_user_id' => $this->userBProviderUserId];
        $forbidden = ['error' => ['message' => self::FORBIDDEN_MESSAGE, 'status_code' => 403]];

        // User A's token naming user B, in the request data and in the user_id header.
        $this->deleteUser($user_b_social + ['user_id' => $this->userBId], $this->userAToken)
            ->assertStatus(403)
            ->assertJson($forbidden);
        $this->deleteUser($user_b_social, $this->userAToken, ['user_id' => (string) $this->userBId])
            ->assertStatus(403)
            ->assertJson($forbidden);

        // User A's token with user B's social account and no user_id: the delete works only on user A,
        // who has no such account, so nothing is deleted.
        $this->deleteUser($user_b_social, $this->userAToken)->assertStatus(401);

        $this->assertUserNotDeleted($this->userBId);
        $this->assertUserNotDeleted($this->userAId);
    }

    /**
     * @group user_ownership
     * @test
     */
    public function the_grace_lists_do_not_cover_a_social_account_delete(): void
    {
        config([
            'auth.user_token_grace.profile_update' => $this->apiKey,
            'auth.user_token_grace.account_link' => $this->apiKey,
            'auth.user_token_grace.account_unlink' => $this->apiKey,
        ]);

        $this->deleteUser([
            'user_id' => $this->userBId,
            'social_provider_id' => 'test',
            'social_provider_user_id' => $this->userBProviderUserId,
        ])
            ->assertStatus(401)
            ->assertJson(['status_code' => 401]);

        $this->assertUserNotDeleted($this->userBId);
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_user_deletes_own_account_with_own_token_and_own_social_account(): void
    {
        $user_a_provider_user_id = 'ownership-test-a-provider-user';
        DB::connection('dbp_users')->table('user_accounts')->insert([
            'user_id' => $this->userAId,
            'project_id' => $this->projectId,
            'provider_id' => 'test',
            'provider_user_id' => $user_a_provider_user_id,
        ]);

        $this->deleteUser([
            'social_provider_id' => 'test',
            'social_provider_user_id' => $user_a_provider_user_id,
        ], $this->userAToken)->assertStatus(200);

        $this->assertNotNull($this->storedUser($this->userAId)->deleted_at, 'User A is deleted.');
        $this->assertDatabaseMissing('user_accounts', ['user_id' => $this->userAId], 'dbp_users');
        $this->assertUserNotDeleted($this->userBId);
    }

    /**
     * The old Bible.is app's key lists a user's accounts without the user's token (12-03, item 5).
     *
     * @group user_ownership
     * @test
     */
    public function a_key_on_the_account_read_grace_list_reads_accounts_without_a_token_for_that_call_only(): void
    {
        $list = ['user_id' => $this->userBId, 'project_id' => $this->projectId];

        config(['auth.user_token_grace.account_read' => 'some-other-key']);
        $this->freshCall('GET', 'v4_internal_user_accounts.index', $list)->assertStatus(401);

        config(['auth.user_token_grace.account_read' => 'some-other-key, ' . $this->apiKey]);
        $response = $this->freshCall('GET', 'v4_internal_user_accounts.index', $list);
        $response->assertStatus(200);
        $this->assertStringContainsString($this->userBProviderUserId, $response->getContent());

        // A user token that is sent is still checked: another user's token gives 403, a bad one 401.
        $this->freshCall('GET', 'v4_internal_user_accounts.index', $list, [], $this->userAToken)
            ->assertStatus(403);
        $this->freshCall('GET', 'v4_internal_user_accounts.index', $list, [], 'not-a-user-token')
            ->assertStatus(401);

        // The read grace covers no other call.
        $account = ['user_id' => $this->userBId, 'project_id' => $this->projectId, 'provider_id' => 'test'];
        $this->freshCall(
            'POST',
            'v4_internal_user_accounts.store',
            [],
            $account + ['provider_user_id' => 'by-list-key']
        )
            ->assertStatus(401);
        $this->freshCall('PUT', 'v4_internal_user_accounts.update', [], $account + ['provider_user_id' => 'changed'])
            ->assertStatus(401);
        $this->freshCall('DELETE', 'v4_internal_user_accounts.destroy', $account)->assertStatus(401);
        $this->assertDatabaseHas(
            'user_accounts',
            $account + ['provider_user_id' => $this->userBProviderUserId],
            'dbp_users'
        );

        config(['auth.user_token_grace.account_read' => '']);
        $this->freshCall('GET', 'v4_internal_user_accounts.index', $list)->assertStatus(401);
    }

    /**
     * The old Bible.is app's key links an account without the user's token and without a provider
     * token, since the app never sends one (12-03, item 5). Every other key still needs a confirmed one.
     *
     * @group user_ownership
     * @test
     */
    public function a_key_on_the_unverified_link_list_links_without_a_user_or_provider_token(): void
    {
        $this->confirmProviderTokens('someone-else@example.test');
        $account = ['user_id' => $this->userAId, 'project_id' => $this->projectId, 'provider_id' => 'test'];

        // On the account link grace list only: a provider token is still needed.
        config([
            'auth.user_token_grace.account_link' => $this->apiKey,
            'auth.account_link_unverified' => 'some-other-key',
        ]);
        $this->freshCall(
            'POST',
            'v4_internal_user_accounts.store',
            [],
            $account + ['provider_user_id' => 'old-app-link']
        )
            ->assertStatus(401);
        $this->assertDatabaseMissing('user_accounts', ['user_id' => $this->userAId], 'dbp_users');

        // On the unverified link list only: no grace without the user's token.
        config([
            'auth.user_token_grace.account_link' => '',
            'auth.account_link_unverified' => $this->apiKey,
        ]);
        $this->freshCall(
            'POST',
            'v4_internal_user_accounts.store',
            [],
            $account + ['provider_user_id' => 'old-app-link']
        )
            ->assertStatus(401);
        $this->assertDatabaseMissing('user_accounts', ['user_id' => $this->userAId], 'dbp_users');

        // On both lists: links without a provider token.
        config([
            'auth.user_token_grace.account_link' => $this->apiKey,
            'auth.account_link_unverified' => 'some-other-key, ' . $this->apiKey,
        ]);
        $this->freshCall(
            'POST',
            'v4_internal_user_accounts.store',
            [],
            $account + ['provider_user_id' => 'old-app-link']
        )
            ->assertStatus(200);
        $this->assertDatabaseHas('user_accounts', $account + ['provider_user_id' => 'old-app-link'], 'dbp_users');

        // A provider token that is sent is still verified.
        $this->freshCall('POST', 'v4_internal_user_accounts.store', [], $account + [
            'provider_user_id' => 'old-app-link-2',
            'provider_token' => 'not-confirmed',
        ])->assertStatus(401);
        $this->assertDatabaseHas('user_accounts', $account + ['provider_user_id' => 'old-app-link'], 'dbp_users');

        // Removed from the list: a provider token is needed again.
        config(['auth.account_link_unverified' => '']);
        $this->freshCall(
            'POST',
            'v4_internal_user_accounts.store',
            [],
            $account + ['provider_user_id' => 'old-app-link-3']
        )
            ->assertStatus(401);
        $this->assertDatabaseHas('user_accounts', $account + ['provider_user_id' => 'old-app-link'], 'dbp_users');
    }

    /**
     * An API call with a fresh controller, as in a separate request, so a status code set by
     * one call cannot leak into the next.
     */
    private function freshCall(
        string $method,
        string $route_name,
        array $route_params = [],
        array $data = [],
        ?string $user_token = null
    ): TestResponse {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        return $this->callApi($method, $route_name, $route_params, $data, $user_token);
    }

    /**
     * The account calls on a user, keyed by a label for the failure message.
     *
     * @return array<string, array{0: string, 1: string, 2: array, 3: array}>
     */
    private function accountCalls(int $user_id): array
    {
        $account = ['user_id' => $user_id, 'project_id' => $this->projectId, 'provider_id' => 'test'];

        return [
            'accounts index' => [
                'GET',
                'v4_internal_user_accounts.index',
                ['user_id' => $user_id, 'project_id' => $this->projectId],
                [],
            ],
            'account link' => [
                'POST',
                'v4_internal_user_accounts.store',
                [],
                $account + ['provider_user_id' => 'linked-by-another'],
            ],
            'account update' => [
                'PUT',
                'v4_internal_user_accounts.update',
                [],
                $account + ['provider_user_id' => 'changed-by-another'],
            ],
            'account unlink' => [
                'DELETE',
                'v4_internal_user_accounts.destroy',
                $account,
                [],
            ],
        ];
    }

    /**
     * The provider confirms CONFIRMED_PROVIDER_TOKEN for any provider user id, with the given email.
     */
    private function confirmProviderTokens(?string $email): void
    {
        $this->app->instance(SocialTokenVerifier::class, new class($email, self::CONFIRMED_PROVIDER_TOKEN) extends SocialTokenVerifier {
            private ?string $email;
            private string $token;

            public function __construct(?string $email, string $token)
            {
                $this->email = $email;
                $this->token = $token;
            }

            public function verify(string $provider, ?string $token, string $provider_user_id): ?array
            {
                return $token === $this->token ? ['sub' => $provider_user_id, 'email' => $this->email] : null;
            }
        });
    }

    /**
     * PUT users/{user_id} with the fields a client sends: the stored email unless the data changes it.
     */
    private function updateProfile(int $user_id, array $data, ?string $user_token = null): TestResponse
    {
        $data += [
            'email' => $this->storedUser($user_id)->email,
            'project_id' => $this->projectId,
        ];

        return $this->callApi('PUT', 'v4_internal_user.update', ['user_id' => $user_id], $data, $user_token);
    }

    /**
     * DELETE /users with the given data, user token and extra headers. Each call starts with a fresh
     * controller, so a status code set by one call cannot leak into the next.
     */
    private function deleteUser(array $data, ?string $user_token = null, array $headers = []): TestResponse
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        if ($headers === []) {
            return $this->callApi('DELETE', 'v4_internal_user.destroy', [], $data, $user_token);
        }

        Auth::forgetGuards();
        $url = route('v4_internal_user.destroy', ['v' => 4, 'key' => $this->apiKey]);
        if ($user_token !== null) {
            $headers['Authorization'] = 'Bearer ' . $user_token;
        }

        return $this->json('DELETE', $url, $data, $headers);
    }

    /**
     * The user is not deleted, keeps its email and keeps its linked accounts.
     */
    private function assertUserNotDeleted(int $user_id): void
    {
        $user = $this->storedUser($user_id);
        $this->assertNull($user->deleted_at, 'User ' . $user_id . ' is not deleted.');
        $this->assertStringNotContainsString('@deleted.com', (string) $user->email);
        if ($user_id === $this->userBId) {
            $this->assertDatabaseHas('user_accounts', [
                'user_id' => $this->userBId,
                'provider_id' => 'test',
                'provider_user_id' => $this->userBProviderUserId,
            ], 'dbp_users');
        }
    }

    private function storedUser(int $user_id): object
    {
        return DB::connection('dbp_users')->table('users')->where('id', $user_id)->first();
    }

    private function assertUserName(int $user_id, string $name): void
    {
        $this->assertSame($name, $this->storedUser($user_id)->name);
    }
}
