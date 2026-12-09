<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\UserOwnershipFixtures;
use Tests\TestCase;

class UserAccountOwnershipTest extends TestCase
{
    use UserOwnershipFixtures;

    private const FORBIDDEN_MESSAGE = 'This user token does not belong to the requested user.';

    protected function setUp(): void
    {
        parent::setUp();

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

        config(['auth.compat_users.api_keys.user_data_access' => $this->apiKey]);
        // No API key is on the profile update grace list unless a test puts it there.
        config(['auth.user_token_grace.profile_update' => '']);
    }

    protected function tearDown(): void
    {
        $this->deleteUserOwnershipFixtures();

        parent::tearDown();
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function profile_update_without_a_user_token_is_unauthorized(): void
    {
        $response = $this->updateProfile($this->userAId, ['name' => 'Renamed without token']);

        $response->assertStatus(401);
        $response->assertJson(['status_code' => 401]);
        $this->assertUserName($this->userAId, 'Ownership test a');
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function profile_update_with_another_users_token_is_forbidden(): void
    {
        $user_b_before = $this->storedUser($this->userBId);

        $response = $this->updateProfile(
            $this->userBId,
            [
                'name' => 'Renamed by user A',
                'email' => 'ownership-test-changed-' . $this->userBId . '@example.test',
                'password' => 'a-new-password-1',
            ],
            $this->userAToken
        );

        $response->assertStatus(403);
        $response->assertJson([
            'error' => [
                'message' => self::FORBIDDEN_MESSAGE,
                'status_code' => 403,
            ],
        ]);
        $user_b_after = $this->storedUser($this->userBId);
        $this->assertSame($user_b_before->name, $user_b_after->name);
        $this->assertSame($user_b_before->email, $user_b_after->email);
        $this->assertSame($user_b_before->password, $user_b_after->password);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_user_updates_own_profile_with_own_token(): void
    {
        $this->updateProfile($this->userAId, ['name' => 'Renamed user A'], $this->userAToken)
            ->assertStatus(200)
            ->assertJsonPath('success', 'User updated')
            ->assertJsonPath('user.id', $this->userAId);

        $this->assertUserName($this->userAId, 'Renamed user A');
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_user_changes_own_email_and_password_with_own_token(): void
    {
        $password_before = $this->storedUser($this->userAId)->password;
        $new_email = 'ownership-test-own-' . $this->userAId . '@example.test';

        $this->updateProfile(
            $this->userAId,
            ['email' => $new_email, 'password' => 'a-new-password-1'],
            $this->userAToken
        )->assertStatus(200);

        $stored = $this->storedUser($this->userAId);
        $this->assertSame($new_email, $stored->email);
        $this->assertNotSame($password_before, $stored->password);
        // The new password is stored hashed.
        $this->assertNotSame('a-new-password-1', $stored->password);
        $this->assertTrue(Hash::check('a-new-password-1', $stored->password));
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_password_changed_by_profile_update_works_for_sign_in_and_delete(): void
    {
        $email = $this->storedUser($this->userAId)->email;

        $this->updateProfile($this->userAId, ['password' => 'a-new-password-2'], $this->userAToken)
            ->assertStatus(200);

        Auth::forgetGuards();
        $this->json('POST', route('v4_internal_user.login', ['v' => 4, 'key' => $this->apiKey]), [
            'email' => $email,
            'password' => 'a-new-password-2',
        ])->assertStatus(200)->assertJsonPath('id', $this->userAId);

        $this->deleteUser(['password' => 'a-new-password-2'], $this->userAToken)
            ->assertStatus(200);
        $this->assertNotNull($this->storedUser($this->userAId)->deleted_at);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function an_empty_password_in_profile_update_keeps_the_current_password(): void
    {
        $password_before = $this->storedUser($this->userAId)->password;

        $this->updateProfile($this->userAId, ['name' => 'Renamed user A', 'password' => ''], $this->userAToken)
            ->assertStatus(200);

        $this->assertSame($password_before, $this->storedUser($this->userAId)->password);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_short_password_in_profile_update_is_rejected_as_on_sign_up(): void
    {
        $password_before = $this->storedUser($this->userAId)->password;

        $this->updateProfile($this->userAId, ['password' => 'short12'], $this->userAToken)
            ->assertStatus(422);

        $this->assertSame($password_before, $this->storedUser($this->userAId)->password);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_password_that_is_not_a_string_in_profile_update_is_rejected(): void
    {
        $password_before = $this->storedUser($this->userAId)->password;

        $this->updateProfile($this->userAId, ['password' => array_fill(0, 8, 'abcdefgh')], $this->userAToken)
            ->assertStatus(422);

        $this->assertSame($password_before, $this->storedUser($this->userAId)->password);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_password_of_only_spaces_in_profile_update_is_rejected(): void
    {
        $password_before = $this->storedUser($this->userAId)->password;

        $this->updateProfile($this->userAId, ['password' => str_repeat(' ', 10)], $this->userAToken)
            ->assertStatus(422);

        $this->assertSame($password_before, $this->storedUser($this->userAId)->password);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_user_id_header_of_another_user_is_forbidden(): void
    {
        $user_b_before = $this->storedUser($this->userBId);

        $this->callApiWithUserIdHeader('DELETE', 'v4_internal_user.destroy', [], $this->userBId)
            ->assertStatus(403)
            ->assertJson([
                'error' => [
                    'message' => self::FORBIDDEN_MESSAGE,
                    'status_code' => 403,
                ],
            ]);
        $this->callApiWithUserIdHeader('GET', 'v4_internal_user.index', ['project_id' => $this->projectId], $this->userBId)
            ->assertStatus(403);

        $this->assertNull($this->storedUser($this->userAId)->deleted_at);
        $this->assertSame($user_b_before->email, $this->storedUser($this->userBId)->email);
        $this->assertNull($this->storedUser($this->userBId)->deleted_at);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_user_id_header_of_the_calling_user_is_allowed(): void
    {
        $this->callApiWithUserIdHeader('GET', 'v4_internal_user.index', ['project_id' => $this->projectId], $this->userAId)
            ->assertStatus(200);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function profile_update_does_not_store_id_token_or_activated_from_the_request(): void
    {
        $before = $this->storedUser($this->userAId);

        $this->updateProfile(
            $this->userAId,
            [
                'name' => 'Renamed user A',
                'id' => $this->userAId + 1000000,
                'token' => 'token-from-the-request',
                'activated' => 0,
            ],
            $this->userAToken
        )->assertStatus(200);

        $stored = $this->storedUser($this->userAId);
        $this->assertNotNull($stored);
        $this->assertSame('Renamed user A', $stored->name);
        $this->assertSame($before->token, $stored->token);
        $this->assertSame((int) $before->activated, (int) $stored->activated);
        $this->assertNull($this->storedUser($this->userAId + 1000000));
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_project_admin_key_cannot_change_another_users_account(): void
    {
        // The key is on the user data allow-list and its owner is a project admin (role 2-4)
        // in the project of user B, yet it needs the token of user B.
        $user_b_before = $this->storedUser($this->userBId);
        $changes = [
            'name' => 'Renamed by the key',
            'email' => 'ownership-test-key-' . $this->userBId . '@example.test',
            'password' => 'a-new-password-1',
        ];

        $this->updateProfile($this->userBId, $changes)
            ->assertStatus(401);
        $this->updateProfile($this->userBId, $changes, $this->userAToken)
            ->assertStatus(403);

        $this->callApi('GET', 'v4_internal_user.show', ['user_id' => $this->userBId])
            ->assertStatus(401);
        $this->callApi('GET', 'v4_internal_user.show', ['user_id' => $this->userBId], [], $this->userAToken)
            ->assertStatus(403);

        $this->deleteUser(['user_id' => $this->userBId, 'password' => 'a-new-password-1'])
            ->assertStatus(401);
        $this->deleteUser(['user_id' => $this->userBId, 'password' => 'a-new-password-1'], $this->userAToken)
            ->assertStatus(403);

        $user_b_after = $this->storedUser($this->userBId);
        $this->assertSame($user_b_before->name, $user_b_after->name);
        $this->assertSame($user_b_before->email, $user_b_after->email);
        $this->assertSame($user_b_before->password, $user_b_after->password);
        $this->assertNull($user_b_after->deleted_at);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function show_and_delete_without_a_user_token_are_unauthorized(): void
    {
        $this->callApi('GET', 'v4_internal_user.show', ['user_id' => $this->userAId])
            ->assertStatus(401)
            ->assertJson(['status_code' => 401]);

        $this->deleteUser(['password' => 'any-password-1'])
            ->assertStatus(401)
            ->assertJson(['status_code' => 401]);

        $this->assertNull($this->storedUser($this->userAId)->deleted_at);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function show_and_delete_with_another_users_token_are_forbidden(): void
    {
        $forbidden = [
            'error' => [
                'message' => self::FORBIDDEN_MESSAGE,
                'status_code' => 403,
            ],
        ];
        $user_b_before = $this->storedUser($this->userBId);

        $this->callApi('GET', 'v4_internal_user.show', ['user_id' => $this->userBId], [], $this->userAToken)
            ->assertStatus(403)
            ->assertJson($forbidden);

        $this->deleteUser(['user_id' => $this->userBId, 'password' => 'any-password-1'], $this->userAToken)
            ->assertStatus(403)
            ->assertJson($forbidden);

        $user_b_after = $this->storedUser($this->userBId);
        $this->assertNull($user_b_after->deleted_at);
        $this->assertSame($user_b_before->email, $user_b_after->email);
        $this->assertNull($this->storedUser($this->userAId)->deleted_at);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_user_reads_own_account_with_own_token(): void
    {
        $this->callApi('GET', 'v4_internal_user.show', ['user_id' => $this->userAId], [], $this->userAToken)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->userAId);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_user_deletes_own_account_with_own_token_and_password(): void
    {
        $password = 'own-password-' . $this->userAId;
        DB::connection('dbp_users')->table('users')
            ->where('id', $this->userAId)
            ->update(['password' => bcrypt($password)]);
        $user_b_before = $this->storedUser($this->userBId);

        $this->deleteUser(['password' => $password], $this->userAToken)
            ->assertStatus(200);

        $this->assertNotNull($this->storedUser($this->userAId)->deleted_at);
        $user_b_after = $this->storedUser($this->userBId);
        $this->assertNull($user_b_after->deleted_at);
        $this->assertSame($user_b_before->email, $user_b_after->email);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function user_list_without_a_user_token_is_unauthorized(): void
    {
        $this->callApi('GET', 'v4_internal_user.index', ['project_id' => $this->projectId])
            ->assertStatus(401)
            ->assertJson(['status_code' => 401]);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function user_list_returns_only_the_calling_user(): void
    {
        $response = $this->callApi(
            'GET',
            'v4_internal_user.index',
            ['project_id' => $this->projectId],
            [],
            $this->userAToken
        );

        $response->assertStatus(200);
        $listed_ids = array_map('intval', array_column($response->json('data'), 'id'));
        $this->assertSame([$this->userAId], $listed_ids);
        $this->assertNotContains($this->userBId, $listed_ids);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function user_list_is_empty_for_a_project_the_calling_user_is_not_in(): void
    {
        // User A was created for this test and is a member of the fixture project only.
        $response = $this->callApi(
            'GET',
            'v4_internal_user.index',
            ['project_id' => $this->projectId + 1],
            [],
            $this->userAToken
        );

        $response->assertStatus(200);
        $this->assertSame([], $response->json('data'));
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_key_on_the_grace_list_updates_a_profile_without_a_user_token(): void
    {
        config(['auth.user_token_grace.profile_update' => $this->apiKey]);
        $before = $this->storedUser($this->userAId);
        $restore_id = 'restore-' . $this->userAId;

        $this->updateProfile($this->userAId, [
            'name' => 'Renamed on grace',
            'freshchat_restore_id' => $restore_id,
            'profile' => ['bio' => 'Bio set on grace'],
        ])->assertStatus(200);

        $stored = $this->storedUser($this->userAId);
        $this->assertSame('Renamed on grace', $stored->name);
        $this->assertSame($restore_id, $stored->freshchat_restore_id);
        $this->assertSame($before->email, $stored->email);
        $this->assertSame($before->password, $stored->password);
        $this->assertSame(
            'Bio set on grace',
            DB::connection('dbp_users')->table('profiles')->where('user_id', $this->userAId)->value('bio')
        );
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_key_on_the_grace_list_gets_only_the_success_message(): void
    {
        config(['auth.user_token_grace.profile_update' => $this->apiKey]);
        $before = $this->storedUser($this->userAId);

        // No email and no user token in this call.
        $response = $this->callApi('PUT', 'v4_internal_user.update', ['user_id' => $this->userAId], [
            'name' => 'Renamed on grace without email',
            'project_id' => $this->projectId,
        ]);

        $response->assertStatus(200)->assertExactJson(['success' => 'User updated']);
        $this->assertStringNotContainsString($before->email, $response->getContent());

        $stored = $this->storedUser($this->userAId);
        $this->assertSame('Renamed on grace without email', $stored->name);
        $this->assertNotNull($stored->email);
        $this->assertSame($before->email, $stored->email);
        $this->assertSame($before->password, $stored->password);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_key_on_the_grace_list_cannot_change_email_or_password(): void
    {
        config(['auth.user_token_grace.profile_update' => $this->apiKey]);
        $before = $this->storedUser($this->userAId);
        $grace_error = [
            'error' => [
                'message' => 'Email and password can only be changed with the user\'s own token.',
                'status_code' => 403,
            ],
        ];

        $this->updateProfile($this->userAId, [
            'name' => 'Renamed on grace',
            'email' => 'ownership-test-grace-' . $this->userAId . '@example.test',
        ])->assertStatus(403)->assertJson($grace_error);

        $this->updateProfile($this->userAId, [
            'name' => 'Renamed on grace',
            'password' => 'a-new-password-1',
        ])->assertStatus(403)->assertJson($grace_error);

        $stored = $this->storedUser($this->userAId);
        $this->assertSame($before->name, $stored->name);
        $this->assertSame($before->email, $stored->email);
        $this->assertSame($before->password, $stored->password);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_key_not_on_the_grace_list_needs_a_user_token_for_profile_update(): void
    {
        config(['auth.user_token_grace.profile_update' => 'another-listed-key']);

        $this->updateProfile($this->userAId, ['name' => 'Renamed without token'])
            ->assertStatus(401)
            ->assertJson(['status_code' => 401]);

        $this->assertUserName($this->userAId, 'Ownership test a');
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_key_on_the_grace_list_with_another_users_token_is_forbidden(): void
    {
        config(['auth.user_token_grace.profile_update' => $this->apiKey]);
        $user_b_before = $this->storedUser($this->userBId);

        $this->updateProfile($this->userBId, ['name' => 'Renamed by user A'], $this->userAToken)
            ->assertStatus(403)
            ->assertJson([
                'error' => [
                    'message' => self::FORBIDDEN_MESSAGE,
                    'status_code' => 403,
                ],
            ]);

        $this->assertSame($user_b_before->name, $this->storedUser($this->userBId)->name);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_key_on_the_grace_list_with_an_invalid_user_token_is_unauthorized(): void
    {
        config(['auth.user_token_grace.profile_update' => $this->apiKey]);
        $before = $this->storedUser($this->userAId);

        $this->updateProfile($this->userAId, ['name' => 'Renamed with an invalid token'], 'not-a-valid-token')
            ->assertStatus(401)
            ->assertJson(['status_code' => 401]);

        $this->callApi(
            'PUT',
            'v4_internal_user.update',
            ['user_id' => $this->userAId, 'api_token' => 'not-a-valid-token'],
            [
                'name' => 'Renamed with an invalid token',
                'project_id' => $this->projectId,
            ]
        )->assertStatus(401)->assertJson(['status_code' => 401]);

        $this->assertSame($before->name, $this->storedUser($this->userAId)->name);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_key_on_the_grace_list_with_an_expired_user_token_is_unauthorized(): void
    {
        config(['auth.user_token_grace.profile_update' => $this->apiKey]);
        $before = $this->storedUser($this->userAId);

        // The tokens guard accepts a token for one year after it is created.
        $expired_token = Str::random(60);
        $token_id = DB::connection('dbp_users')->table('user_api_tokens')->insertGetId([
            'user_id' => $this->userAId,
            'api_token' => hash('sha256', $expired_token),
            'created_at' => now()->subYears(2),
        ]);
        $this->recordCreatedRow('dbp_users', 'user_api_tokens', $token_id);

        $this->updateProfile($this->userAId, ['name' => 'Renamed with an expired token'], $expired_token)
            ->assertStatus(401)
            ->assertJson(['status_code' => 401]);

        $this->assertSame($before->name, $this->storedUser($this->userAId)->name);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_key_on_the_grace_list_with_an_empty_password_keeps_the_password(): void
    {
        config(['auth.user_token_grace.profile_update' => $this->apiKey]);
        $before = $this->storedUser($this->userAId);

        $this->updateProfile($this->userAId, [
            'name' => 'Renamed on grace with an empty password',
            'password' => '',
        ])->assertStatus(200)->assertExactJson(['success' => 'User updated']);

        $stored = $this->storedUser($this->userAId);
        $this->assertSame('Renamed on grace with an empty password', $stored->name);
        $this->assertSame($before->password, $stored->password);
        $this->assertSame($before->email, $stored->email);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_key_on_the_grace_list_cannot_change_the_email_case(): void
    {
        config(['auth.user_token_grace.profile_update' => $this->apiKey]);
        $before = $this->storedUser($this->userAId);
        $this->assertNotSame(Str::upper($before->email), $before->email);

        $this->updateProfile($this->userAId, [
            'name' => 'Renamed on grace with an upper-case email',
            'email' => Str::upper($before->email),
        ])->assertStatus(403)->assertJson([
            'error' => [
                'message' => 'Email and password can only be changed with the user\'s own token.',
                'status_code' => 403,
            ],
        ]);

        $stored = $this->storedUser($this->userAId);
        $this->assertSame($before->email, $stored->email);
        $this->assertSame($before->name, $stored->name);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function the_grace_list_does_not_cover_show_delete_or_the_user_list(): void
    {
        config(['auth.user_token_grace.profile_update' => $this->apiKey]);

        $this->callApi('GET', 'v4_internal_user.show', ['user_id' => $this->userAId])
            ->assertStatus(401);
        $this->deleteUser(['password' => 'any-password-1'])
            ->assertStatus(401);
        $this->callApi('GET', 'v4_internal_user.index', ['project_id' => $this->projectId])
            ->assertStatus(401);

        $this->assertNull($this->storedUser($this->userAId)->deleted_at);
    }

    /**
     * @group user_account_ownership
     * @test
     */
    public function a_key_on_the_grace_list_changes_the_email_with_the_users_own_token(): void
    {
        config(['auth.user_token_grace.profile_update' => $this->apiKey]);
        $new_email = 'ownership-test-own-grace-' . $this->userAId . '@example.test';

        $this->updateProfile($this->userAId, ['email' => $new_email], $this->userAToken)
            ->assertStatus(200);

        $this->assertSame($new_email, $this->storedUser($this->userAId)->email);
    }

    private function deleteUser(array $data, ?string $user_token = null): TestResponse
    {
        return $this->callApi('DELETE', 'v4_internal_user.destroy', [], $data, $user_token);
    }

    private function updateProfile(int $user_id, array $data, ?string $user_token = null): TestResponse
    {
        $data += [
            'email' => $this->storedUser($user_id)->email,
            'project_id' => $this->projectId,
        ];

        return $this->callApi('PUT', 'v4_internal_user.update', ['user_id' => $user_id], $data, $user_token);
    }

    /**
     * A call with user A's token that names a user in the user_id header.
     */
    private function callApiWithUserIdHeader(
        string $method,
        string $route_name,
        array $route_params,
        int $header_user_id
    ): TestResponse {
        Auth::forgetGuards();

        $url = route($route_name, array_merge($route_params, ['v' => 4, 'key' => $this->apiKey]));

        return $this->json($method, $url, ['password' => 'any-password-1'], [
            'Authorization' => 'Bearer ' . $this->userAToken,
            'user_id' => (string) $header_user_id,
        ]);
    }

    private function storedUser(int $user_id): ?object
    {
        return DB::connection('dbp_users')->table('users')->where('id', $user_id)->first();
    }

    private function assertUserName(int $user_id, string $name): void
    {
        $this->assertSame($name, $this->storedUser($user_id)->name);
    }
}
