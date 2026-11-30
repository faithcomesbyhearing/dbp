<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
            ->assertStatus(200);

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

    private function storedUser(int $user_id): ?object
    {
        return DB::connection('dbp_users')->table('users')->where('id', $user_id)->first();
    }

    private function assertUserName(int $user_id, string $name): void
    {
        $this->assertSame($name, $this->storedUser($user_id)->name);
    }
}
