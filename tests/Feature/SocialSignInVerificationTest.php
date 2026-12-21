<?php

namespace Tests\Feature;

use App\Services\Auth\SocialTokenVerifier;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\UserOwnershipFixtures;
use Tests\TestCase;

/**
 * @group social_signin
 */
class SocialSignInVerificationTest extends TestCase
{
    use UserOwnershipFixtures;

    private const GOOGLE_CLIENT_ID = 'social-signin-test.apps.googleusercontent.com';
    private const APPLE_CLIENT_ID = 'org.example.socialsignin.test';
    private const FACEBOOK_APP_ID = '987654321012345';
    private const FACEBOOK_APP_SECRET = 'social-signin-test-secret';
    private const KEY_ID = 'social-signin-test-kid';

    private string $privateKey;
    private array $jwks;

    private string $googleSub;
    private string $appleSub;
    private string $facebookSub;

    /** @var string[] emails sent to the API, so users it creates for them are removed */
    private array $requestEmails = [];

    protected function setUp(): void
    {
        parent::setUp();

        $language_id = (int) DB::connection('dbp')->table('languages')->where('iso', 'eng')->value('id');
        if ($language_id === 0) {
            $this->markTestSkipped('Needs the English language row (iso eng) in the dbp database.');
        }

        $this->createUserOwnershipFixtures();

        config([
            'social_signin.verify' => true,
            'social_signin.missing_token_keys' => '',
            'social_signin.google.client_ids' => 'other-client.apps.googleusercontent.com, ' . self::GOOGLE_CLIENT_ID,
            'social_signin.apple.client_ids' => self::APPLE_CLIENT_ID,
            'social_signin.facebook.app_id' => self::FACEBOOK_APP_ID,
            'social_signin.facebook.app_secret' => self::FACEBOOK_APP_SECRET,
        ]);

        [$this->privateKey, $this->jwks] = $this->makeKeyPair(self::KEY_ID);

        // User A has a Google, an Apple and a Facebook account linked in the test project.
        $this->googleSub = 'google-' . Str::lower(Str::random(16));
        $this->appleSub = 'apple-' . Str::lower(Str::random(16));
        $this->facebookSub = (string) random_int(100000000000, 999999999999);
        $this->linkAccount($this->userAId, 'google', $this->googleSub);
        $this->linkAccount($this->userAId, 'apple', $this->appleSub);
        $this->linkAccount($this->userAId, 'facebook', $this->facebookSub);
    }

    protected function tearDown(): void
    {
        // Users the API created during the test (autocreate) are deleted with the fixture users.
        $emails = array_values(array_unique(array_filter($this->requestEmails)));
        if (!empty($emails)) {
            $created_ids = DB::connection('dbp_users')->table('users')
                ->whereIn('email', $emails)
                ->whereNotIn('id', [$this->userAId, $this->userBId, $this->developerId])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $this->createdUserIds = array_values(array_unique(array_merge($this->createdUserIds, $created_ids)));
        }
        $this->deleteUserOwnershipFixtures();

        parent::tearDown();
    }

    /** @test */
    public function a_valid_google_token_signs_in_the_linked_user()
    {
        $this->fakeProviders();

        $response = $this->socialSignIn('google', $this->googleSub, $this->googleToken($this->googleSub));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->userAId, (int) $response->json('id'));
        $this->assertNotEmpty($response->json('api_token'));
    }

    /** @test */
    public function a_valid_apple_token_signs_in_the_linked_user()
    {
        $this->fakeProviders();

        $response = $this->socialSignIn('apple', $this->appleSub, $this->appleToken($this->appleSub));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->userAId, (int) $response->json('id'));
    }

    /** @test */
    public function tokens_the_provider_does_not_confirm_are_rejected_and_nothing_is_created()
    {
        $this->fakeProviders();
        [$other_private_key] = $this->makeKeyPair(self::KEY_ID);
        $new_sub = 'google-new-' . Str::lower(Str::random(16));
        $email = $this->newEmail();

        $cases = [
            'bad signature' => [$new_sub, $this->googleToken($new_sub, [], $other_private_key)],
            'wrong audience' => [$new_sub, $this->googleToken($new_sub, ['aud' => 'someone-else.apps.googleusercontent.com'])],
            'wrong issuer' => [$new_sub, $this->googleToken($new_sub, ['iss' => 'https://evil.example.test'])],
            'expired' => [$new_sub, $this->googleToken($new_sub, ['iat' => time() - 7200, 'exp' => time() - 3600])],
            'no expiry' => [$new_sub, $this->googleToken($new_sub, ['exp' => null])],
            'subject mismatch' => [$new_sub, $this->googleToken('google-other-' . Str::random(8))],
            'missing token' => [$new_sub, null],
            'empty token' => [$new_sub, ''],
            'not a jwt' => [$new_sub, 'not-a-token'],
            'HS256 token' => [$new_sub, JWT::encode($this->claims('https://accounts.google.com', self::GOOGLE_CLIENT_ID, $new_sub), 'secret', 'HS256', self::KEY_ID)],
            'unknown key id' => [$new_sub, $this->googleToken($new_sub, [], null, 'unknown-kid')],
            'linked sub, bad signature' => [$this->googleSub, $this->googleToken($this->googleSub, [], $other_private_key)],
            'linked sub, missing token' => [$this->googleSub, null],
        ];

        $users_before = $this->countRows('users');
        $accounts_before = $this->countRows('user_accounts');

        foreach ($cases as $case => [$sub, $token]) {
            $response = $this->socialSignIn('google', $sub, $token, ['email' => $email]);
            $this->assertSame(401, $response->getStatusCode(), $case . ' is rejected.');
            $this->assertNull($response->json('api_token'), $case . ' gives no user token.');
        }

        $this->assertSame($users_before, $this->countRows('users'), 'No user is created.');
        $this->assertSame($accounts_before, $this->countRows('user_accounts'), 'No account is linked.');
    }

    /** @test */
    public function provider_values_that_are_lists_are_rejected_without_a_server_error()
    {
        $this->fakeProviders();
        $token = $this->googleToken($this->googleSub);
        $valid = [
            'social_provider_id' => 'google',
            'social_provider_user_id' => $this->googleSub,
            'social_provider_token' => $token,
            'project_id' => $this->projectId,
        ];

        foreach (['social_provider_id', 'social_provider_user_id', 'social_provider_token'] as $field) {
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }
            Auth::forgetGuards();

            $data = $valid;
            $data[$field] = [$valid[$field]];
            $response = $this->json('POST', route('v4_internal_user.login', ['v' => 4, 'key' => $this->apiKey]), $data);

            $this->assertSame(401, $response->getStatusCode(), $field . ' as a list is rejected with 401.');
            $this->assertNull($response->json('api_token'), $field . ' as a list gives no user token.');
        }

        // The same values as strings still sign in.
        $response = $this->socialSignIn('google', $this->googleSub, $token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->userAId, (int) $response->json('id'));
    }

    /** @test */
    public function an_apple_token_for_another_app_is_rejected()
    {
        $this->fakeProviders();

        $response = $this->socialSignIn(
            'apple',
            $this->appleSub,
            $this->appleToken($this->appleSub, ['aud' => 'org.example.other'])
        );

        $this->assertSame(401, $response->getStatusCode());
    }

    /** @test */
    public function a_google_token_is_not_accepted_as_an_apple_token()
    {
        $this->fakeProviders();

        $response = $this->socialSignIn('apple', $this->googleSub, $this->googleToken($this->googleSub));

        $this->assertSame(401, $response->getStatusCode());
    }

    /** @test */
    public function an_attackers_valid_token_with_the_victims_email_does_not_sign_in_as_the_victim()
    {
        $this->fakeProviders();
        $attacker_sub = 'google-attacker-' . Str::lower(Str::random(16));
        $users_before = $this->countRows('users');

        // The provider confirms no email: the victim's email in the request is refused.
        $response = $this->socialSignIn('google', $attacker_sub, $this->googleToken($attacker_sub), [
            'email' => $this->userBEmail,
        ]);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertNotSame($this->userBId, (int) $response->json('id'));

        // An unverified email claim is not used either.
        $response = $this->socialSignIn('google', $attacker_sub, $this->googleToken($attacker_sub, [
            'email' => $this->userBEmail,
            'email_verified' => false,
        ]), ['email' => $this->userBEmail]);
        $this->assertSame(401, $response->getStatusCode());

        // The provider confirms the attacker's own email: the attacker gets their own account.
        $attacker_email = $this->newEmail();
        $response = $this->socialSignIn('google', $attacker_sub, $this->googleToken($attacker_sub, [
            'email' => $attacker_email,
            'email_verified' => true,
        ]), ['email' => $this->userBEmail]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotSame($this->userBId, (int) $response->json('id'));
        $this->assertSame($attacker_email, $response->json('email'));

        $this->assertFalse(
            DB::connection('dbp_users')->table('user_accounts')
                ->where('user_id', $this->userBId)
                ->where('provider_user_id', $attacker_sub)
                ->exists(),
            'The attacker\'s provider account is not linked to the victim.'
        );
        $this->assertSame($users_before + 1, $this->countRows('users'));
    }

    /** @test */
    public function a_verified_email_still_finds_the_existing_user()
    {
        $this->fakeProviders();
        $new_sub = 'google-b-' . Str::lower(Str::random(16));

        $response = $this->socialSignIn('google', $new_sub, $this->googleToken($new_sub, [
            'email' => $this->userBEmail,
            'email_verified' => 'true',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->userBId, (int) $response->json('id'));
        $this->assertTrue(
            DB::connection('dbp_users')->table('user_accounts')
                ->where('user_id', $this->userBId)
                ->where('provider_id', 'google')
                ->where('provider_user_id', $new_sub)
                ->exists()
        );
    }

    /** @test */
    public function a_valid_token_for_a_new_account_still_creates_it()
    {
        $this->fakeProviders();
        $new_sub = 'apple-new-' . Str::lower(Str::random(16));
        $email = $this->newEmail();

        $response = $this->socialSignIn('apple', $new_sub, $this->appleToken($new_sub, [
            'email' => $email,
            'email_verified' => true,
        ]), ['email' => $email]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($email, $response->json('email'));
        $this->assertTrue(
            DB::connection('dbp_users')->table('user_accounts')
                ->where('provider_id', 'apple')
                ->where('provider_user_id', $new_sub)
                ->where('project_id', $this->projectId)
                ->exists()
        );
    }

    /** @test */
    public function a_new_account_does_not_keep_a_request_email_the_provider_did_not_confirm()
    {
        $this->fakeProviders();
        $victim_email = $this->newEmail();
        $attacker_sub = 'google-attacker-' . Str::lower(Str::random(16));

        // The attacker's own valid token, with no confirmed email, names an email nobody has yet.
        $response = $this->socialSignIn('google', $attacker_sub, $this->googleToken($attacker_sub), [
            'email' => $victim_email,
        ]);
        $this->assertSame(200, $response->getStatusCode(), 'The sign-in itself still works.');
        $attacker_user_id = (int) $response->json('id');
        $this->assertNull($response->json('email'));
        $this->assertNull(DB::connection('dbp_users')->table('users')->where('id', $attacker_user_id)->value('email'));
        $this->assertFalse(DB::connection('dbp_users')->table('users')->where('email', $victim_email)->exists());

        // Unconfirmed: the same goes for an email claim the provider marks as not verified.
        $apple_sub = 'apple-attacker-' . Str::lower(Str::random(16));
        $response = $this->socialSignIn('apple', $apple_sub, $this->appleToken($apple_sub, [
            'email' => $victim_email,
            'email_verified' => false,
        ]), ['email' => $victim_email]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($response->json('email'));

        // The real owner later signs in with a token that confirms the email: a new account of
        // their own, not the one linked to the attacker's provider account.
        $victim_sub = 'google-victim-' . Str::lower(Str::random(16));
        $response = $this->socialSignIn('google', $victim_sub, $this->googleToken($victim_sub, [
            'email' => $victim_email,
            'email_verified' => true,
        ]));
        $this->assertSame(200, $response->getStatusCode());
        $victim_user_id = (int) $response->json('id');
        $this->assertNotSame($attacker_user_id, $victim_user_id);
        $this->assertSame($victim_email, $response->json('email'));
        $this->assertFalse(
            DB::connection('dbp_users')->table('user_accounts')
                ->where('user_id', $victim_user_id)
                ->where('provider_user_id', $attacker_sub)
                ->exists(),
            'The provider account of the attacker is not linked to the owner of the email.'
        );
    }

    /** @test */
    public function a_facebook_token_that_debug_token_does_not_confirm_is_rejected()
    {
        $this->fakeProviders(['is_valid' => false, 'app_id' => self::FACEBOOK_APP_ID, 'user_id' => $this->facebookSub]);
        $this->assertSame(401, $this->socialSignIn('facebook', $this->facebookSub, 'fb-access-token')->getStatusCode());
    }

    /** @test */
    public function a_facebook_token_for_another_app_is_rejected()
    {
        $this->fakeProviders(['is_valid' => true, 'app_id' => '111111111111111', 'user_id' => $this->facebookSub]);
        $this->assertSame(401, $this->socialSignIn('facebook', $this->facebookSub, 'fb-access-token')->getStatusCode());
    }

    /** @test */
    public function a_facebook_token_for_another_user_is_rejected()
    {
        $this->fakeProviders(['is_valid' => true, 'app_id' => self::FACEBOOK_APP_ID, 'user_id' => '123']);
        $this->assertSame(401, $this->socialSignIn('facebook', $this->facebookSub, 'fb-access-token')->getStatusCode());
    }

    /** @test */
    public function a_valid_facebook_token_signs_in_the_linked_user()
    {
        $this->fakeProviders(['is_valid' => true, 'app_id' => self::FACEBOOK_APP_ID, 'user_id' => $this->facebookSub]);

        $response = $this->socialSignIn('facebook', $this->facebookSub, 'fb-access-token');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->userAId, (int) $response->json('id'));
        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), SocialTokenVerifier::FACEBOOK_GRAPH_URL . '/debug_token')
                && $request['access_token'] === self::FACEBOOK_APP_ID . '|' . self::FACEBOOK_APP_SECRET;
        });
    }

    /** @test */
    public function a_valid_facebook_limited_login_token_signs_in_the_linked_user()
    {
        $this->fakeProviders();
        $token = $this->signedToken(
            $this->claims('https://www.facebook.com', self::FACEBOOK_APP_ID, $this->facebookSub),
            $this->privateKey,
            self::KEY_ID
        );

        $response = $this->socialSignIn('facebook', $this->facebookSub, $token);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->userAId, (int) $response->json('id'));
    }

    /** @test */
    public function providers_without_configuration_or_support_are_rejected()
    {
        $this->fakeProviders();
        config(['social_signin.google.client_ids' => '']);

        $this->assertSame(
            401,
            $this->socialSignIn('google', $this->googleSub, $this->googleToken($this->googleSub))->getStatusCode()
        );
        $this->assertSame(
            401,
            $this->socialSignIn('twitter', $this->googleSub, $this->googleToken($this->googleSub))->getStatusCode()
        );
    }

    /** @test */
    public function a_provider_outage_rejects_the_sign_in()
    {
        Http::preventStrayRequests();
        Http::fake([SocialTokenVerifier::GOOGLE_JWKS_URL => Http::response('unavailable', 503)]);

        $response = $this->socialSignIn('google', $this->googleSub, $this->googleToken($this->googleSub));

        $this->assertSame(401, $response->getStatusCode());
    }

    /** @test */
    public function with_verification_off_social_sign_in_works_as_before()
    {
        Http::preventStrayRequests();
        Http::fake();
        config(['social_signin.verify' => false]);

        $response = $this->socialSignIn('google', $this->googleSub, null);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->userAId, (int) $response->json('id'));

        // The old email fallback is back too (this is what verification closes).
        $new_sub = 'google-legacy-' . Str::lower(Str::random(16));
        $response = $this->socialSignIn('google', $new_sub, null, ['email' => $this->userBEmail]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->userBId, (int) $response->json('id'));

        Http::assertNothingSent();
    }

    /** @test */
    public function a_key_on_the_missing_token_list_signs_in_without_a_token_but_a_bad_token_is_still_rejected()
    {
        $this->fakeProviders();
        config(['social_signin.missing_token_keys' => 'other-listed-key, ' . $this->apiKey]);
        [$other_private_key] = $this->makeKeyPair(self::KEY_ID);

        $response = $this->socialSignIn('google', $this->googleSub, null);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->userAId, (int) $response->json('id'));

        $response = $this->socialSignIn('google', $this->googleSub, $this->googleToken($this->googleSub, [], $other_private_key));
        $this->assertSame(401, $response->getStatusCode(), 'A token that is sent is verified, also from a listed key.');
        $this->assertNull($response->json('api_token'));
    }

    /** @test */
    public function a_key_not_on_the_missing_token_list_gets_401_without_a_token()
    {
        $this->fakeProviders();
        config(['social_signin.missing_token_keys' => 'other-listed-key']);

        $response = $this->socialSignIn('google', $this->googleSub, null);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertNull($response->json('api_token'));

        // Taking the key off the list is a configuration change only: the same call is refused.
        config(['social_signin.missing_token_keys' => $this->apiKey]);
        $this->assertSame(200, $this->socialSignIn('google', $this->googleSub, null)->getStatusCode());
        config(['social_signin.missing_token_keys' => '']);
        $this->assertSame(401, $this->socialSignIn('google', $this->googleSub, null)->getStatusCode());
    }

    /** @test */
    public function a_social_sign_up_with_a_valid_token_stores_only_the_email_the_provider_confirms()
    {
        $this->fakeProviders();
        $confirmed_email = $this->newEmail();
        $request_email = $this->newEmail();
        $sub = 'google-signup-' . Str::lower(Str::random(16));

        $response = $this->socialSignUp('google', $sub, $this->googleToken($sub, [
            'email' => $confirmed_email,
            'email_verified' => true,
        ]), ['email' => $request_email]);

        $this->assertSame(200, $response->getStatusCode());
        $user = $this->accountUser('google', $sub);
        $this->assertNotNull($user, 'The user is created and the Google account is linked.');
        $this->assertSame($confirmed_email, $user->email);
        $this->assertFalse(DB::connection('dbp_users')->table('users')->where('email', $request_email)->exists());
    }

    /** @test */
    public function a_social_sign_up_without_a_confirmed_email_stores_no_email()
    {
        $this->fakeProviders();
        $request_email = $this->newEmail();

        // No email claim, and an email claim the provider marks as not verified.
        $no_claim_sub = 'google-signup-' . Str::lower(Str::random(16));
        $response = $this->socialSignUp('google', $no_claim_sub, $this->googleToken($no_claim_sub), [
            'email' => $request_email,
        ]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($this->accountUser('google', $no_claim_sub)->email);

        $unverified_sub = 'apple-signup-' . Str::lower(Str::random(16));
        $response = $this->socialSignUp('apple', $unverified_sub, $this->appleToken($unverified_sub, [
            'email' => $request_email,
            'email_verified' => false,
        ]), ['email' => $request_email]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($this->accountUser('apple', $unverified_sub)->email);

        $this->assertFalse(DB::connection('dbp_users')->table('users')->where('email', $request_email)->exists());
    }

    /** @test */
    public function a_social_sign_up_with_a_refused_token_returns_401_and_creates_nothing()
    {
        $this->fakeProviders();
        [$other_private_key] = $this->makeKeyPair(self::KEY_ID);
        $sub = 'google-signup-' . Str::lower(Str::random(16));
        $email = $this->newEmail();

        $cases = [
            'bad signature' => $this->googleToken($sub, [], $other_private_key),
            'wrong audience' => $this->googleToken($sub, ['aud' => 'someone-else.apps.googleusercontent.com']),
            'expired' => $this->googleToken($sub, ['iat' => time() - 7200, 'exp' => time() - 3600]),
            'subject mismatch' => $this->googleToken('google-other-' . Str::random(8)),
            'missing token' => null,
            'empty token' => '',
            'not a jwt' => 'not-a-token',
        ];

        $users_before = $this->countRows('users');
        $accounts_before = $this->countRows('user_accounts');

        foreach ($cases as $case => $token) {
            $response = $this->socialSignUp('google', $sub, $token, ['email' => $email]);
            $this->assertSame(401, $response->getStatusCode(), $case . ' is rejected.');
            $this->assertNull($response->json('data.api_token') ?? $response->json('api_token'), $case . ' gives no user token.');
        }

        $this->assertSame($users_before, $this->countRows('users'), 'No user is created.');
        $this->assertSame($accounts_before, $this->countRows('user_accounts'), 'No account is linked.');
    }

    /** @test */
    public function a_social_sign_up_without_a_token_works_only_from_a_key_on_the_missing_token_list()
    {
        $this->fakeProviders();

        // Not on the list: 401, nothing is created.
        config(['social_signin.missing_token_keys' => 'other-listed-key']);
        $refused_sub = 'google-signup-' . Str::lower(Str::random(16));
        $users_before = $this->countRows('users');
        $response = $this->socialSignUp('google', $refused_sub, null, ['email' => $this->newEmail()]);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame($users_before, $this->countRows('users'));
        $this->assertNull($this->accountUser('google', $refused_sub));

        // On the list: the old way, with the request email.
        config(['social_signin.missing_token_keys' => $this->apiKey]);
        $listed_sub = 'google-signup-' . Str::lower(Str::random(16));
        $email = $this->newEmail();
        $response = $this->socialSignUp('google', $listed_sub, null, ['email' => $email]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($email, $this->accountUser('google', $listed_sub)->email);

        // A token that is sent is still verified from a listed key.
        [$other_private_key] = $this->makeKeyPair(self::KEY_ID);
        $bad_token_sub = 'google-signup-' . Str::lower(Str::random(16));
        $response = $this->socialSignUp('google', $bad_token_sub, $this->googleToken($bad_token_sub, [], $other_private_key));
        $this->assertSame(401, $response->getStatusCode());
        $this->assertNull($this->accountUser('google', $bad_token_sub));
    }

    /** @test */
    public function a_social_sign_up_whose_confirmed_email_belongs_to_another_user_is_refused()
    {
        $this->fakeProviders();
        $sub = 'google-signup-' . Str::lower(Str::random(16));
        $users_before = $this->countRows('users');

        $response = $this->socialSignUp('google', $sub, $this->googleToken($sub, [
            'email' => $this->userBEmail,
            'email_verified' => true,
        ]), ['email' => $this->newEmail()]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame($users_before, $this->countRows('users'), 'No second user with that email is created.');
        $this->assertNull($this->accountUser('google', $sub), 'The Google account is not linked.');
    }

    /** @test */
    public function a_grace_link_for_another_user_cannot_be_used_to_sign_in_as_that_user()
    {
        $this->fakeProviders();
        config([
            'auth.compat_users.api_keys.user_data_access' => $this->apiKey,
            'auth.user_token_grace.account_link' => $this->apiKey,
        ]);

        // The attacker's own Google account, confirmed by Google, with the attacker's own email.
        $attacker_sub = 'google-attacker-' . Str::lower(Str::random(12));
        $attacker_token = $this->googleToken($attacker_sub, [
            'email' => $this->newEmail(),
            'email_verified' => true,
        ]);

        // Linking it to user B without user B's token is refused, so no link is written.
        $response = $this->callWithoutController('POST', 'v4_internal_user_accounts.store', [
            'user_id' => $this->userBId,
            'project_id' => $this->projectId,
            'provider_id' => 'google',
            'provider_user_id' => $attacker_sub,
            'provider_token' => $attacker_token,
        ]);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertFalse(
            DB::connection('dbp_users')->table('user_accounts')->where('provider_user_id', $attacker_sub)->exists()
        );

        // The attacker's valid token then signs in only as the attacker, never as user B.
        $response = $this->socialSignIn('google', $attacker_sub, $attacker_token);
        $this->assertNotSame($this->userBId, (int) $response->json('id'));
        $this->assertFalse(
            DB::connection('dbp_users')->table('user_accounts')
                ->where('user_id', $this->userBId)->where('provider_user_id', $attacker_sub)->exists()
        );

        // A grace link with a token Google confirms for user B's own email is still accepted.
        $user_b_sub = 'google-b-' . Str::lower(Str::random(12));
        $response = $this->callWithoutController('POST', 'v4_internal_user_accounts.store', [
            'user_id' => $this->userBId,
            'project_id' => $this->projectId,
            'provider_id' => 'google',
            'provider_user_id' => $user_b_sub,
            'provider_token' => $this->googleToken($user_b_sub, ['email' => $this->userBEmail, 'email_verified' => true]),
        ]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(
            DB::connection('dbp_users')->table('user_accounts')
                ->where('user_id', $this->userBId)->where('provider_user_id', $user_b_sub)->exists()
        );
    }

    private function callWithoutController(string $method, string $route_name, array $data): TestResponse
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        return $this->callApi($method, $route_name, [], $data);
    }

    /**
     * POST /users (sign-up) with a social provider. Users it creates are deleted after the test.
     */
    private function socialSignUp(string $provider, string $provider_user_id, ?string $token, array $extra = []): TestResponse
    {
        $data = array_merge([
            'social_provider_id' => $provider,
            'social_provider_user_id' => $provider_user_id,
            'project_id' => $this->projectId,
            'name' => 'Social sign-up test',
        ], $extra);
        if ($token !== null) {
            $data['social_provider_token'] = $token;
        }
        if (isset($data['email'])) {
            $this->requestEmails[] = $data['email'];
        }

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Auth::forgetGuards();

        $response = $this->json('POST', route('v4_internal_user.store', ['v' => 4, 'key' => $this->apiKey]), $data);

        // A user created without an email cannot be found by email in tearDown: find it by its account.
        $created_ids = DB::connection('dbp_users')->table('user_accounts')
            ->where('provider_id', $provider)
            ->where('provider_user_id', $provider_user_id)
            ->whereNotIn('user_id', [$this->userAId, $this->userBId, $this->developerId])
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->createdUserIds = array_values(array_unique(array_merge($this->createdUserIds, $created_ids)));

        return $response;
    }

    private function accountUser(string $provider, string $provider_user_id): ?object
    {
        $user_id = DB::connection('dbp_users')->table('user_accounts')
            ->where('provider_id', $provider)
            ->where('provider_user_id', $provider_user_id)
            ->value('user_id');

        return $user_id ? DB::connection('dbp_users')->table('users')->where('id', $user_id)->first() : null;
    }

    private function socialSignIn(string $provider, string $provider_user_id, ?string $token, array $extra = []): TestResponse
    {
        $data = array_merge([
            'social_provider_id' => $provider,
            'social_provider_user_id' => $provider_user_id,
            'project_id' => $this->projectId,
        ], $extra);
        if ($token !== null) {
            $data['social_provider_token'] = $token;
        }
        if (isset($data['email'])) {
            $this->requestEmails[] = $data['email'];
        }

        // Each call is a separate request: route controllers are not reused between calls, so a
        // status code set by one call cannot leak into the next.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Auth::forgetGuards();

        $response = $this->json('POST', route('v4_internal_user.login', ['v' => 4, 'key' => $this->apiKey]), $data);

        // A user the API created without an email cannot be found by email in tearDown.
        $user_id = (int) $response->json('id');
        if ($response->getStatusCode() === 200 && $user_id > 0
            && !in_array($user_id, [$this->userAId, $this->userBId, $this->developerId], true)
        ) {
            $this->createdUserIds[] = $user_id;
        }

        return $response;
    }

    /**
     * Serves the test key set for Google, Apple and Facebook Limited Login, and the Facebook Graph
     * answers. No request leaves the test.
     */
    private function fakeProviders(?array $facebook_debug_data = null): void
    {
        Http::preventStrayRequests();
        Http::fake([
            SocialTokenVerifier::GOOGLE_JWKS_URL => Http::response($this->jwks),
            SocialTokenVerifier::APPLE_JWKS_URL => Http::response($this->jwks),
            SocialTokenVerifier::FACEBOOK_JWKS_URL => Http::response($this->jwks),
            SocialTokenVerifier::FACEBOOK_GRAPH_URL . '/debug_token*' => Http::response([
                'data' => $facebook_debug_data ?? ['is_valid' => false],
            ]),
            SocialTokenVerifier::FACEBOOK_GRAPH_URL . '/me*' => Http::response([
                'id' => $this->facebookSub,
            ]),
        ]);
    }

    private function googleToken(string $sub, array $overrides = [], ?string $private_key = null, string $kid = self::KEY_ID): string
    {
        $claims = array_merge($this->claims('https://accounts.google.com', self::GOOGLE_CLIENT_ID, $sub), $overrides);

        return $this->signedToken($claims, $private_key ?? $this->privateKey, $kid);
    }

    private function appleToken(string $sub, array $overrides = []): string
    {
        $claims = array_merge($this->claims('https://appleid.apple.com', self::APPLE_CLIENT_ID, $sub), $overrides);

        return $this->signedToken($claims, $this->privateKey, self::KEY_ID);
    }

    private function claims(string $issuer, string $audience, string $sub): array
    {
        return [
            'iss' => $issuer,
            'aud' => $audience,
            'sub' => $sub,
            'iat' => time(),
            'exp' => time() + 3600,
        ];
    }

    private function signedToken(array $claims, string $private_key, string $kid): string
    {
        return JWT::encode(array_filter($claims, fn ($value) => $value !== null), $private_key, 'RS256', $kid);
    }

    /**
     * @return array{0: string, 1: array} a PEM private key and the JWKS with its public key
     */
    private function makeKeyPair(string $kid): array
    {
        $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($resource, $private_key);
        $details = openssl_pkey_get_details($resource);

        $jwks = ['keys' => [[
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => $kid,
            'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
            'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
        ]]];

        return [$private_key, $jwks];
    }

    private function linkAccount(int $user_id, string $provider, string $provider_user_id): void
    {
        DB::connection('dbp_users')->table('user_accounts')->insert([
            'user_id' => $user_id,
            'project_id' => $this->projectId,
            'provider_id' => $provider,
            'provider_user_id' => $provider_user_id,
        ]);
    }

    private function newEmail(): string
    {
        $email = 'social-signin-test-' . Str::lower(Str::random(12)) . '@example.test';
        $this->requestEmails[] = $email;

        return $email;
    }

    private function countRows(string $table): int
    {
        return DB::connection('dbp_users')->table($table)->count();
    }
}
