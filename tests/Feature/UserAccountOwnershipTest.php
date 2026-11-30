<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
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

        $user_b_after = $this->storedUser($this->userBId);
        $this->assertSame($user_b_before->name, $user_b_after->name);
        $this->assertSame($user_b_before->email, $user_b_after->email);
        $this->assertSame($user_b_before->password, $user_b_after->password);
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
