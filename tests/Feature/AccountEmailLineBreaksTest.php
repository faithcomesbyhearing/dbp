<?php

namespace Tests\Feature;

use App\Models\User\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\Feature\Concerns\UserOwnershipFixtures;
use Tests\TestCase;

/**
 * Every route that creates an account or changes its email refuses an email with a line break and writes nothing;
 * a normal email still passes.
 */
class AccountEmailLineBreaksTest extends TestCase
{
    use UserOwnershipFixtures;

    private string $marker;

    protected function setUp(): void
    {
        parent::setUp();

        // Set the marker before any fixture or skip, so tearDown can still clean up marked users.
        $this->marker = 'line-break-test-' . Str::lower(Str::random(12));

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
        config(['auth.user_token_grace.profile_update' => '']);

        Mail::fake();
    }

    protected function tearDown(): void
    {
        // Users a test created through the API are deleted with the fixtures.
        $created_ids = DB::connection('dbp_users')->table('users')
            ->where('email', 'like', '%' . $this->marker . '%')
            ->pluck('id')
            ->all();
        foreach ($created_ids as $user_id) {
            $this->createdUserIds[] = (int) $user_id;
        }
        $this->deleteUserOwnershipFixtures();
        Mockery::close();

        parent::tearDown();
    }

    /**
     * Addresses with a line break, as in the advisory: inside quotes and outside them.
     *
     * @return array<string, array{string}>
     */
    public static function emailsWithLineBreaks(): array
    {
        return [
            'CRLF inside quotes' => ["\"{marker}\r\nsecond line\"@example.test"],
            'LF inside quotes' => ["\"{marker}\nsecond line\"@example.test"],
            'CR without quotes' => ["{marker}\rX@example.test"],
        ];
    }

    /**
     * @group account_email_line_breaks
     * @test
     * @dataProvider emailsWithLineBreaks
     */
    public function sign_up_refuses_an_email_with_a_line_break(string $email): void
    {
        $response = $this->signUp(['email' => $this->withMarker($email)]);

        $this->assertLineBreakRefused($response);
        $this->assertNoUserWithMarker();
    }

    /**
     * @group account_email_line_breaks
     * @test
     */
    public function social_sign_up_refuses_an_email_with_a_line_break(): void
    {
        $provider_user_id = 'line-break-' . Str::random(16);

        $response = $this->signUp([
            'email' => $this->withMarker("\"{marker}\r\nsecond line\"@example.test"),
            'social_provider_id' => 'google',
            'social_provider_user_id' => $provider_user_id,
        ]);

        $this->assertLineBreakRefused($response);
        $this->assertNoUserWithMarker();
        $this->assertFalse(
            DB::connection('dbp_users')->table('user_accounts')->where('provider_user_id', $provider_user_id)->exists()
        );
    }

    /**
     * @group account_email_line_breaks
     * @test
     */
    public function sign_up_with_a_normal_email_creates_the_user(): void
    {
        $email = $this->marker . '@example.test';

        $response = $this->signUp(['email' => $email]);

        $response->assertStatus(200);
        $this->assertTrue(DB::connection('dbp_users')->table('users')->where('email', $email)->exists());
    }

    /**
     * @group account_email_line_breaks
     * @test
     * @dataProvider emailsWithLineBreaks
     */
    public function user_update_refuses_an_email_with_a_line_break(string $email): void
    {
        $response = $this->updateUserA(['email' => $this->withMarker($email)]);

        $this->assertLineBreakRefused($response);
        $this->assertSame($this->userAEmail, $this->storedEmail($this->userAId));
    }

    /**
     * An email that is not changed skips the unique check; the line break check still applies.
     *
     * @group account_email_line_breaks
     * @test
     */
    public function user_update_refuses_a_line_break_even_when_the_email_is_not_otherwise_checked(): void
    {
        $email = $this->withMarker("\"{marker}\r\nsecond line\"@example.test");
        DB::connection('dbp_users')->table('users')->where('id', $this->userAId)->update(['email' => $email]);
        $this->userAEmail = $email;

        $response = $this->updateUserA(['email' => $email, 'name' => 'Renamed with a line break email']);

        $this->assertLineBreakRefused($response);
        $this->assertSame('Ownership test a', $this->storedUser($this->userAId)->name);
    }

    /**
     * @group account_email_line_breaks
     * @test
     */
    public function user_update_with_a_normal_email_changes_it(): void
    {
        $email = $this->marker . '@example.test';

        $response = $this->updateUserA(['email' => $email]);

        $response->assertStatus(200);
        $this->assertSame($email, $this->storedEmail($this->userAId));
    }

    /**
     * @group account_email_line_breaks
     * @test
     * @dataProvider emailsWithLineBreaks
     */
    public function social_sign_in_refuses_an_email_with_a_line_break(string $email): void
    {
        $provider_user_id = 'line-break-' . Str::random(16);

        $response = $this->socialSignIn($provider_user_id, $this->withMarker($email));

        $this->assertLineBreakRefused($response);
        $this->assertNoUserWithMarker();
        $this->assertFalse(
            DB::connection('dbp_users')->table('user_accounts')->where('provider_user_id', $provider_user_id)->exists()
        );
    }

    /**
     * @group account_email_line_breaks
     * @test
     */
    public function social_sign_in_with_a_normal_email_creates_the_user(): void
    {
        $email = $this->marker . '@example.test';
        $provider_user_id = 'line-break-' . Str::random(16);

        $response = $this->socialSignIn($provider_user_id, $email);

        $response->assertStatus(200);
        $user_id = (int) DB::connection('dbp_users')->table('user_accounts')
            ->where('provider_user_id', $provider_user_id)
            ->value('user_id');
        $this->createdRows[] = [
            'connection' => 'dbp_users',
            'table' => 'user_accounts',
            'column' => 'provider_user_id',
            'value' => $provider_user_id,
        ];
        $this->createdUserIds[] = $user_id;
        $this->assertGreaterThan(0, $user_id, 'The user is created and the account is linked.');
        // Without a provider token the email is not confirmed, so the new user does not keep it.
        $this->assertFalse(DB::connection('dbp_users')->table('users')->where('email', $email)->exists());
    }

    /**
     * @group account_email_line_breaks
     * @test
     */
    public function oauth_callback_refuses_a_provider_email_with_a_line_break(): void
    {
        $this->createOauthProvider();
        $provider_user = (new SocialiteUser())->map([
            'id' => 'line-break-' . Str::random(16),
            'name' => 'Line break test',
            'email' => $this->withMarker("\"{marker}\r\nsecond line\"@example.test"),
        ]);
        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn($provider_user);
        Socialite::shouldReceive('buildProvider')->andReturn($driver);

        $response = $this->json('GET', route('v4_internal_user.oAuthCallback', [
            'driver' => 'google',
            'v' => 4,
            'key' => $this->apiKey,
            'project_id' => $this->projectId,
        ]));

        $this->assertLineBreakRefused($response);
        $this->assertNoUserWithMarker();
        $this->assertFalse(
            DB::connection('dbp_users')->table('user_accounts')->where('provider_user_id', $provider_user->getId())->exists()
        );
    }

    /**
     * Approving an API key request creates the user by email.
     *
     * @group account_email_line_breaks
     * @test
     */
    public function api_key_approval_refuses_an_email_with_a_line_break(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $this->actingAs(User::find($this->createAdmin()));

        $response = $this->post(route('api_key.approve_api_key'), [
            'key_request_id' => 1,
            'email' => $this->withMarker("\"{marker}\r\nsecond line\"@example.test"),
            'key' => 'line-break-' . Str::random(16),
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('line breaks', $response->getContent());
        $this->assertNoUserWithMarker();
    }

    private function signUp(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->callApi('POST', 'v4_internal_user.store', [], $data + [
            'project_id' => $this->projectId,
            'password' => 'a-password-' . Str::random(8),
            'name' => 'Line break test',
        ]);
    }

    private function updateUserA(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->callApi(
            'PUT',
            'v4_internal_user.update',
            ['user_id' => $this->userAId],
            $data + ['project_id' => $this->projectId],
            $this->userAToken
        );
    }

    private function socialSignIn(string $provider_user_id, string $email): \Illuminate\Testing\TestResponse
    {
        // These sign-ins send no provider token, which only the keys on this list may do.
        config(['social_signin.missing_token_keys' => $this->apiKey]);

        return $this->callApi('POST', 'v4_internal_user.login', [], [
            'email' => $email,
            'social_provider_id' => 'google',
            'social_provider_user_id' => $provider_user_id,
            'project_id' => $this->projectId,
            'autocreate' => true,
        ]);
    }

    private function createOauthProvider(): void
    {
        $providers = DB::connection('dbp_users')->table('project_oauth_providers');
        do {
            $id = random_int(60000, 65000);
        } while ($providers->clone()->where('id', $id)->exists());

        $providers->insert([
            'id' => $id,
            'project_id' => $this->projectId,
            'name' => 'google',
            'client_id' => 'line-break-test',
            'client_secret' => 'line-break-test',
            'callback_url' => 'https://example.test/callback',
            'redirect_url' => 'https://example.test/redirect',
            'description' => 'Temporary provider for the line break tests.',
        ]);
        $this->recordCreatedRow('dbp_users', 'project_oauth_providers', $id);
    }

    private function createAdmin(): int
    {
        $admin_id = $this->createUser('admin');
        $role_user_id = DB::connection('dbp_users')->table('role_user')->insertGetId([
            'role_id' => $this->roleIdForSlug('admin'),
            'user_id' => $admin_id,
            // organization_id is NOT NULL and ignored by the admin check; 9 as in the DB request.
            'organization_id' => 9,
        ]);
        $this->recordCreatedRow('dbp_users', 'role_user', $role_user_id);

        return $admin_id;
    }

    private function withMarker(string $email): string
    {
        return str_replace('{marker}', $this->marker, $email);
    }

    private function assertLineBreakRefused(\Illuminate\Testing\TestResponse $response): void
    {
        $response->assertStatus(422);
        $this->assertStringContainsString('line breaks', $response->getContent());
    }

    private function assertNoUserWithMarker(): void
    {
        $this->assertFalse(
            DB::connection('dbp_users')->table('users')->where('email', 'like', '%' . $this->marker . '%')->exists()
        );
    }

    private function storedEmail(int $user_id): string
    {
        return (string) DB::connection('dbp_users')->table('users')->where('id', $user_id)->value('email');
    }

    private function storedUser(int $user_id): ?object
    {
        return DB::connection('dbp_users')->table('users')->where('id', $user_id)->first();
    }
}
