<?php

namespace Tests\Feature;

use App\Mail\EmailPasswordReset;
use App\Services\Auth\SignInLimiter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\UserOwnershipFixtures;
use Tests\TestCase;

/**
 * @group signin_limits
 */
class SignInLimitsTest extends TestCase
{
    use UserOwnershipFixtures;

    private const MAX_FAILED_SIGNINS = 3;
    private const RESET_EXPIRE_MINUTES = 30;
    private const USER_A_PASSWORD = 'signin-limit-test-password-a';
    private const USER_B_PASSWORD = 'signin-limit-test-password-b';

    /** @var string[] rate limiter keys used by the test */
    private array $limiterKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $language_id = (int) DB::connection('dbp')->table('languages')->where('iso', 'eng')->value('id');
        if ($language_id === 0) {
            $this->markTestSkipped('Needs the English language row (iso eng) in the dbp database.');
        }

        $this->createUserOwnershipFixtures();

        $users = DB::connection('dbp_users')->table('users');
        $users->clone()->where('id', $this->userAId)->update(['password' => bcrypt(self::USER_A_PASSWORD)]);
        $users->clone()->where('id', $this->userBId)->update(['password' => bcrypt(self::USER_B_PASSWORD)]);

        config([
            'auth.signin_limit.max_failed_attempts' => self::MAX_FAILED_SIGNINS,
            'auth.signin_limit.lockout_minutes' => 15,
            'auth.password_reset_limit.max_requests_per_email' => 2,
            'auth.password_reset_limit.max_requests_per_ip' => 20,
            'auth.password_reset_limit.decay_minutes' => 60,
            'auth.passwords.users.expire' => self::RESET_EXPIRE_MINUTES,
        ]);

        Mail::fake();
    }

    protected function tearDown(): void
    {
        foreach (array_unique($this->limiterKeys) as $key) {
            RateLimiter::clear($key);
        }
        $this->deleteUserOwnershipFixtures();

        parent::tearDown();
    }

    /** @test */
    public function a_password_reset_request_over_the_limit_returns_429()
    {
        $this->rememberResetKeys($this->userAEmail, '10.20.0.1');

        foreach ([1, 2] as $attempt) {
            $response = $this->requestPasswordReset($this->userAEmail, '10.20.0.1');
            $this->assertSame(200, $response->getStatusCode(), 'Reset request ' . $attempt . ' is within the limit.');
        }

        $response = $this->requestPasswordReset($this->userAEmail, '10.20.0.1');
        $this->assertSame(429, $response->getStatusCode());
        $this->assertNotEmpty($response->headers->get('Retry-After'));
        $this->assertSame(429, $response->json('error.status_code'));

        // A new IP does not lift the per-email limit.
        $this->rememberResetKeys($this->userAEmail, '10.20.0.2');
        $this->assertSame(429, $this->requestPasswordReset($this->userAEmail, '10.20.0.2')->getStatusCode());

        Mail::assertSent(EmailPasswordReset::class, 2);
    }

    /** @test */
    public function the_web_reset_request_form_over_the_limit_returns_429_with_the_message()
    {
        $this->rememberResetKeys($this->userAEmail, '10.20.2.1');
        $data = ['email' => $this->userAEmail, 'project_id' => $this->projectId];

        foreach ([1, 2] as $attempt) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => '10.20.2.1'])->post(route('password.email'), $data);
            $this->assertSame(200, $response->getStatusCode(), 'Web reset request ' . $attempt . ' is within the limit.');
        }

        $response = $this->withServerVariables(['REMOTE_ADDR' => '10.20.2.1'])->post(route('password.email'), $data);
        $this->assertSame(429, $response->getStatusCode());
        $this->assertNotEmpty($response->headers->get('Retry-After'));
        $response->assertSee('Too many password reset requests.');

        Mail::assertSent(EmailPasswordReset::class, 2);
    }

    /** @test */
    public function password_reset_requests_from_one_ip_over_the_limit_return_429()
    {
        config(['auth.password_reset_limit.max_requests_per_ip' => 2]);
        $this->rememberResetKeys($this->userAEmail, '10.20.1.1');
        $this->rememberResetKeys($this->userBEmail, '10.20.1.1');

        $this->assertSame(200, $this->requestPasswordReset($this->userAEmail, '10.20.1.1')->getStatusCode());
        $this->assertSame(200, $this->requestPasswordReset($this->userBEmail, '10.20.1.1')->getStatusCode());
        $this->assertSame(429, $this->requestPasswordReset($this->userBEmail, '10.20.1.1')->getStatusCode());

        Mail::assertSent(EmailPasswordReset::class, 2);
    }

    /** @test */
    public function password_reset_requests_from_a_trusted_proxy_are_not_counted_per_ip()
    {
        config([
            'auth.password_reset_limit.max_requests_per_ip' => 2,
            'app.ip_trusted_no_rate_limit' => '10.20.2.1',
        ]);

        // Users behind one trusted proxy: past the per-IP limit of 2, none is refused. Unknown emails
        // are counted like known ones (the limit is checked before the lookup), and get 404.
        $this->rememberResetKeys($this->userAEmail, '10.20.2.1');
        $this->assertSame(200, $this->requestPasswordReset($this->userAEmail, '10.20.2.1')->getStatusCode());
        foreach ($this->unknownEmails(3) as $email) {
            $this->rememberResetKeys($email, '10.20.2.1');
            $this->assertSame(404, $this->requestPasswordReset($email, '10.20.2.1')->getStatusCode(), 'Not refused by the per-IP limit.');
        }

        // The per-email limit (2) still applies to requests from the trusted proxy.
        $this->assertSame(200, $this->requestPasswordReset($this->userAEmail, '10.20.2.1')->getStatusCode());
        $this->assertSame(429, $this->requestPasswordReset($this->userAEmail, '10.20.2.1')->getStatusCode());
        Mail::assertSent(EmailPasswordReset::class, 2);

        // The trusted proxy is matched on the address the load balancer appends (the last entry of
        // X-Forwarded-For), not on one a client puts in front of it.
        config(['app.ip_trusted_no_rate_limit' => '10.20.2.9']);
        $forged = ['X-Forwarded-For' => '10.20.2.9, 10.20.3.1'];
        $statuses = [];
        foreach ($this->unknownEmails(3) as $email) {
            $this->rememberResetKeys($email, '10.20.3.1');
            $statuses[] = $this->requestPasswordReset($email, '10.20.3.1', $forged)->getStatusCode();
        }
        $this->assertSame([404, 404, 429], $statuses, 'A forged first entry does not skip the per-IP limit.');
    }

    /** @test */
    public function failed_sign_ins_lock_the_account_whatever_the_ip()
    {
        $this->limiterKeys[] = $this->signInKey($this->userAEmail);
        $this->limiterKeys[] = $this->signInKey($this->userBEmail);

        for ($attempt = 1; $attempt <= self::MAX_FAILED_SIGNINS; $attempt++) {
            $response = $this->signIn($this->userAEmail, 'wrong-password-' . $attempt, '10.30.0.' . $attempt, [
                'X-Forwarded-For' => '172.16.0.' . $attempt,
            ]);
            $this->assertSame(401, $response->getStatusCode(), 'Failed sign-in ' . $attempt . ' is refused as before.');
        }

        // The correct password from a new IP is refused while the account is locked.
        $response = $this->signIn($this->userAEmail, self::USER_A_PASSWORD, '10.30.1.1', [
            'X-Forwarded-For' => '172.16.1.1',
        ]);
        $this->assertSame(429, $response->getStatusCode());
        $this->assertNotEmpty($response->headers->get('Retry-After'));
        $this->assertSame(429, $response->json('error.status_code'));

        // The same email in other letter case is the same account.
        $this->assertSame(
            429,
            $this->signIn(strtoupper($this->userAEmail), self::USER_A_PASSWORD, '10.30.1.2')->getStatusCode()
        );

        // Another account is not affected.
        $response = $this->signIn($this->userBEmail, self::USER_B_PASSWORD, '10.30.0.1');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($this->userBId, (int) $response->json('id'));
    }

    /** @test */
    public function a_locked_account_stays_locked_for_email_spellings_the_lookup_treats_as_equal()
    {
        $this->limiterKeys[] = $this->signInKey($this->userAEmail);
        $variants = $this->emailVariants($this->userAEmail);

        // The lookup really reaches user A with each spelling (users.email collation).
        foreach ($variants as $variant) {
            $this->assertSame(
                $this->userAId,
                (int) DB::connection('dbp_users')->table('users')->where('email', $variant)->value('id'),
                'The variant ' . json_encode($variant) . ' finds user A.'
            );
            $this->limiterKeys[] = 'signin-failed:' . sha1('email:' . strtolower(trim($variant)));
        }

        for ($attempt = 1; $attempt <= self::MAX_FAILED_SIGNINS; $attempt++) {
            $this->assertSame(401, $this->signIn($this->userAEmail, 'wrong-password', '10.35.0.' . $attempt)->getStatusCode());
        }

        $index = 0;
        foreach ($variants as $variant) {
            $index++;
            $response = $this->signIn($variant, self::USER_A_PASSWORD, '10.35.1.' . $index);
            $this->assertSame(429, $response->getStatusCode(), 'The variant ' . json_encode($variant) . ' is locked too.');
        }
    }

    /** @test */
    public function failures_with_email_spellings_the_lookup_treats_as_equal_count_for_one_account()
    {
        $this->limiterKeys[] = $this->signInKey($this->userAEmail);
        $variants = array_values($this->emailVariants($this->userAEmail));

        for ($attempt = 1; $attempt <= self::MAX_FAILED_SIGNINS; $attempt++) {
            $variant = $variants[($attempt - 1) % count($variants)];
            $this->assertSame(401, $this->signIn($variant, 'wrong-password', '10.36.0.' . $attempt)->getStatusCode());
        }

        $this->assertSame(429, $this->signIn($this->userAEmail, self::USER_A_PASSWORD, '10.36.1.1')->getStatusCode());
    }

    /** @test */
    public function an_attempt_is_counted_before_the_password_check()
    {
        $key = $this->signInKey($this->userAEmail);
        $this->limiterKeys[] = $key;

        // Requests that are still checking their password have already been counted: once they
        // fill the limit, the next request is refused without a password check, even the right one.
        for ($attempt = 1; $attempt <= self::MAX_FAILED_SIGNINS; $attempt++) {
            RateLimiter::hit($key, 15 * 60);
        }

        $this->assertSame(429, $this->signIn($this->userAEmail, self::USER_A_PASSWORD, '10.37.0.1')->getStatusCode());

        // The limiter itself: attempts up to the limit pass, the next one is refused.
        RateLimiter::clear($key);
        $limiter = app(SignInLimiter::class);
        for ($attempt = 1; $attempt <= self::MAX_FAILED_SIGNINS; $attempt++) {
            $this->assertTrue($limiter->attempt($key), 'Attempt ' . $attempt . ' is within the limit.');
        }
        $this->assertFalse($limiter->attempt($key));
    }

    /** @test */
    public function the_per_email_reset_limit_covers_email_spellings_the_lookup_treats_as_equal()
    {
        $this->rememberResetKeys($this->userAEmail, '10.21.0.1');
        $index = 0;
        foreach ($this->emailVariants($this->userAEmail) as $variant) {
            $index++;
            $this->limiterKeys[] = 'password-reset:' . sha1('email:' . strtolower(trim($variant)));
            $this->limiterKeys[] = 'password-reset-ip:10.21.1.' . $index;
        }

        foreach ([1, 2] as $attempt) {
            $this->assertSame(200, $this->requestPasswordReset($this->userAEmail, '10.21.0.1')->getStatusCode());
        }

        $index = 0;
        foreach ($this->emailVariants($this->userAEmail) as $variant) {
            $index++;
            $response = $this->requestPasswordReset($variant, '10.21.1.' . $index);
            $this->assertSame(429, $response->getStatusCode(), 'The variant ' . json_encode($variant) . ' is limited too.');
        }

        Mail::assertSent(EmailPasswordReset::class, 2);
    }

    /** @test */
    public function a_successful_sign_in_clears_the_failed_count()
    {
        $this->limiterKeys[] = $this->signInKey($this->userAEmail);

        for ($attempt = 1; $attempt < self::MAX_FAILED_SIGNINS; $attempt++) {
            $this->assertSame(401, $this->signIn($this->userAEmail, 'wrong-password', '10.40.0.1')->getStatusCode());
        }
        $this->assertSame(200, $this->signIn($this->userAEmail, self::USER_A_PASSWORD, '10.40.0.1')->getStatusCode());

        // The count starts again: the account takes the full number of failures before it locks.
        for ($attempt = 1; $attempt < self::MAX_FAILED_SIGNINS; $attempt++) {
            $this->assertSame(401, $this->signIn($this->userAEmail, 'wrong-password', '10.40.0.1')->getStatusCode());
        }
        $this->assertSame(200, $this->signIn($this->userAEmail, self::USER_A_PASSWORD, '10.40.0.1')->getStatusCode());
    }

    /** @test */
    public function unknown_emails_are_counted_like_known_ones()
    {
        $unknown_email = 'signin-limit-unknown-' . Str::lower(Str::random(12)) . '@example.test';
        $this->limiterKeys[] = $this->signInKey($unknown_email);

        for ($attempt = 1; $attempt <= self::MAX_FAILED_SIGNINS; $attempt++) {
            $this->assertSame(401, $this->signIn($unknown_email, 'any-password', '10.50.0.1')->getStatusCode());
        }
        $this->assertSame(429, $this->signIn($unknown_email, 'any-password', '10.50.0.2')->getStatusCode());
    }

    /**
     * Since #98969 the v2 sign-in (POST /users/login) returns 410 Gone before it reaches the
     * controller, so it cannot be used to guess a password around the v4 limit.
     *
     * @test
     */
    public function the_v2_sign_in_is_gone_and_cannot_be_used_around_the_limit()
    {
        $this->limiterKeys[] = $this->signInKey($this->userAEmail);
        config(['services.bibleIs.key' => 'signin-limit-test-key', 'services.bibleIs.secret' => 'signin-limit-test-secret']);
        $hash = md5(date('m/d/Y') . 'signin-limit-test-key' . 'signin-limit-test-secret');

        // More attempts than the limit, with a valid hash: each one is 410, the right password too.
        for ($attempt = 1; $attempt <= self::MAX_FAILED_SIGNINS + 1; $attempt++) {
            $response = $this->signInV2($this->userAEmail, 'wrong-password', $hash, '10.60.0.' . $attempt);
            $this->assertSame(410, $response->getStatusCode(), 'v2 sign-in ' . $attempt . ' returns 410.');
        }
        $response = $this->signInV2($this->userAEmail, self::USER_A_PASSWORD, $hash, '10.60.1.1');
        $this->assertSame(410, $response->getStatusCode());
        $this->assertNull($response->json('id'), 'The v2 sign-in gives no user data.');

        // The v4 sign-in is the one that counts: v2 calls left no failed attempts behind.
        $this->assertSame(200, $this->signIn($this->userAEmail, self::USER_A_PASSWORD, '10.60.1.2')->getStatusCode());
    }

    /** @test */
    public function wrong_old_passwords_on_password_reset_count_and_a_locked_account_gets_429()
    {
        $this->limiterKeys[] = $this->signInKey($this->userAEmail);
        $password_before = $this->passwordHash($this->userAId);

        for ($attempt = 1; $attempt <= self::MAX_FAILED_SIGNINS; $attempt++) {
            $response = $this->resetPasswordWithOldPassword($this->userAEmail, 'wrong-old-password', 'taken-over-password');
            $this->assertSame(401, $response->getStatusCode(), 'Wrong old password ' . $attempt . ' is refused as before.');
        }

        // The account is locked: the right old password gets 429 and the password stays.
        $response = $this->resetPasswordWithOldPassword($this->userAEmail, self::USER_A_PASSWORD, 'taken-over-password');
        $this->assertSame(429, $response->getStatusCode());
        $this->assertNotEmpty($response->headers->get('Retry-After'));
        $this->assertSame($password_before, $this->passwordHash($this->userAId));

        // The sign-in shares the same count.
        $this->assertSame(429, $this->signIn($this->userAEmail, self::USER_A_PASSWORD, '10.80.0.1')->getStatusCode());
    }

    /** @test */
    public function an_account_locked_on_sign_in_gets_429_on_password_reset_with_old_password()
    {
        $this->limiterKeys[] = $this->signInKey($this->userAEmail);
        $password_before = $this->passwordHash($this->userAId);

        for ($attempt = 1; $attempt <= self::MAX_FAILED_SIGNINS; $attempt++) {
            $this->assertSame(401, $this->signIn($this->userAEmail, 'wrong-password', '10.80.1.1')->getStatusCode());
        }

        $response = $this->resetPasswordWithOldPassword($this->userAEmail, self::USER_A_PASSWORD, 'taken-over-password');
        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame($password_before, $this->passwordHash($this->userAId));
    }

    /** @test */
    public function the_right_old_password_still_changes_the_password_and_clears_the_count()
    {
        $this->limiterKeys[] = $this->signInKey($this->userAEmail);

        $this->resetPasswordWithOldPassword($this->userAEmail, 'wrong-old-password', 'new-password-a')->assertStatus(401);
        $response = $this->resetPasswordWithOldPassword($this->userAEmail, self::USER_A_PASSWORD, 'new-password-a');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(\Hash::check('new-password-a', $this->passwordHash($this->userAId)));
        $this->assertSame(0, RateLimiter::attempts($this->signInKey($this->userAEmail)));
    }

    /** @test */
    public function the_admin_sign_in_shares_the_per_account_limit()
    {
        $this->limiterKeys[] = $this->signInKey($this->userAEmail);

        for ($attempt = 1; $attempt <= self::MAX_FAILED_SIGNINS; $attempt++) {
            $response = $this->adminSignIn($this->userAEmail, 'wrong-password', '10.90.0.' . $attempt);
            $this->assertSame(302, $response->getStatusCode(), 'Failed admin sign-in ' . $attempt . ' goes back to the form.');
            $this->assertFalse(Auth::guard('web')->check());
        }

        $response = $this->adminSignIn($this->userAEmail, self::USER_A_PASSWORD, '10.90.1.1');
        $this->assertSame(429, $response->getStatusCode());
        $this->assertNotEmpty($response->headers->get('Retry-After'));
        $this->assertFalse(Auth::guard('web')->check());

        // And the API sign-in is locked by the admin failures too.
        $this->assertSame(429, $this->signIn($this->userAEmail, self::USER_A_PASSWORD, '10.90.1.2')->getStatusCode());
    }

    /** @test */
    public function an_email_that_is_not_a_string_is_refused_without_a_server_error()
    {
        $response = $this->send('POST', 'v4_internal_user.login', ['v' => 4], [
            'email' => [$this->userAEmail],
            'password' => self::USER_A_PASSWORD,
        ], '10.95.0.1');
        $this->assertSame(401, $response->getStatusCode());

        $this->limiterKeys[] = 'password-reset-ip:10.95.0.2';
        $response = $this->send('POST', 'v4_internal_user.password_email', ['v' => 4], [
            'email' => [$this->userAEmail],
            'project_id' => $this->projectId,
        ], '10.95.0.2');
        $this->assertSame(422, $response->getStatusCode());
        Mail::assertNothingSent();
    }

    /** @test */
    public function an_expired_reset_token_is_refused_and_the_password_stays()
    {
        $token = $this->createResetToken($this->userAEmail, Carbon::now()->subMinutes(self::RESET_EXPIRE_MINUTES + 1));
        $password_before = $this->passwordHash($this->userAId);

        $response = $this->resetPassword($this->userAEmail, $token, 'new-password-after-expiry');

        $this->assertSame(401, $response->getStatusCode());
        $response->assertJson(['error' => ['message' => trans('auth.no_matching_token'), 'status_code' => 401]]);
        $this->assertSame($password_before, $this->passwordHash($this->userAId));
        $this->assertFalse(
            DB::connection('dbp_users')->table('password_resets')->where('token', $token)->exists(),
            'The expired token is removed.'
        );
    }

    /** @test */
    public function a_reset_token_removed_after_validation_is_refused_and_the_password_stays()
    {
        $token = $this->createResetToken($this->userAEmail, Carbon::now()->subMinutes(self::RESET_EXPIRE_MINUTES + 1));
        $password_before = $this->passwordHash($this->userAId);

        // A parallel request with the same token removes the row between the validator's check and
        // the expiry check: right after the validator's query on password_resets, the row is deleted.
        $removed = false;
        DB::connection('dbp_users')->listen(function ($query) use ($token, &$removed) {
            if (!$removed && str_contains($query->sql, 'password_resets') && str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $removed = true;
                DB::connection('dbp_users')->table('password_resets')->where('token', $token)->delete();
            }
        });

        $response = $this->resetPassword($this->userAEmail, $token, 'new-password-after-removal');

        $this->assertTrue($removed, 'The row was removed after the validator read it.');
        $this->assertSame(401, $response->getStatusCode());
        $response->assertJson(['error' => ['message' => trans('auth.no_matching_token'), 'status_code' => 401]]);
        $this->assertSame($password_before, $this->passwordHash($this->userAId), 'The password stays.');
    }

    /** @test */
    public function a_fresh_reset_token_still_changes_the_password()
    {
        $token = $this->createResetToken($this->userAEmail, Carbon::now()->subMinutes(self::RESET_EXPIRE_MINUTES - 5));
        $password_before = $this->passwordHash($this->userAId);

        $response = $this->resetPassword($this->userAEmail, $token, 'new-password-fresh-token');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotSame($password_before, $this->passwordHash($this->userAId));
        $this->assertTrue(\Hash::check('new-password-fresh-token', $this->passwordHash($this->userAId)));
        $this->assertFalse(DB::connection('dbp_users')->table('password_resets')->where('token', $token)->exists());
    }

    /** @test */
    public function a_reset_token_id_that_is_not_a_string_is_refused_and_the_password_stays()
    {
        $tokens = [
            'fresh' => $this->createResetToken($this->userAEmail, Carbon::now()->subMinutes(self::RESET_EXPIRE_MINUTES - 5)),
            'expired' => $this->createResetToken($this->userAEmail, Carbon::now()->subMinutes(self::RESET_EXPIRE_MINUTES + 1)),
        ];
        $password_before = $this->passwordHash($this->userAId);

        foreach ($tokens as $row => $token) {
            foreach (['0' => 0, '[0]' => [0]] as $label => $token_id) {
                $response = $this->send('POST', 'v4_internal_user.password_reset', ['v' => 4], [
                    'email' => $this->userAEmail,
                    'project_id' => $this->projectId,
                    'token_id' => $token_id,
                    'new_password' => 'new-password-' . $row,
                    'new_password_confirmation' => 'new-password-' . $row,
                ], '10.70.2.1');

                $this->assertSame(401, $response->getStatusCode(), 'token_id ' . $label . ' with a ' . $row . ' row is refused.');
                $this->assertSame($password_before, $this->passwordHash($this->userAId), 'token_id ' . $label . ' with a ' . $row . ' row: the password stays.');
            }
            $this->assertTrue(
                DB::connection('dbp_users')->table('password_resets')->where('token', $token)->exists(),
                'The ' . $row . ' row is left as it was.'
            );
        }
    }

    /** @test */
    public function a_signed_in_user_always_confirms_the_old_password()
    {
        $this->limiterKeys[] = $this->signInKey($this->userAEmail);
        $password_before = $this->passwordHash($this->userAId);

        foreach (['0' => 0, '"0"' => '0'] as $label => $old_password) {
            $response = $this->send('POST', 'v4_internal_user.password_reset', ['v' => 4], [
                'project_id' => $this->projectId,
                'old_password' => $old_password,
                'new_password' => 'taken-over-password',
                'new_password_confirmation' => 'taken-over-password',
            ], '10.70.3.1', ['Authorization' => 'Bearer ' . $this->userAToken]);

            $this->assertSame(401, $response->getStatusCode(), 'old_password ' . $label . ' is refused.');
            $this->assertSame($password_before, $this->passwordHash($this->userAId), 'old_password ' . $label . ': the password stays.');
        }

        // The right old password still changes it.
        $response = $this->send('POST', 'v4_internal_user.password_reset', ['v' => 4], [
            'project_id' => $this->projectId,
            'old_password' => self::USER_A_PASSWORD,
            'new_password' => 'new-password-signed-in',
            'new_password_confirmation' => 'new-password-signed-in',
        ], '10.70.3.1', ['Authorization' => 'Bearer ' . $this->userAToken]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(\Hash::check('new-password-signed-in', $this->passwordHash($this->userAId)));
    }

    /** @test */
    public function the_reset_form_for_an_expired_token_shows_the_no_matching_token_page()
    {
        $expired = $this->createResetToken($this->userAEmail, Carbon::now()->subMinutes(self::RESET_EXPIRE_MINUTES + 1));

        $response = $this->get(route('password.reset', ['reset_token' => $expired]));

        $response->assertSee(trans('auth.no_matching_token'));
        $response->assertSee(trans('auth.invalid_token_hint'));
    }

    /** @test */
    public function the_reset_token_expiry_falls_back_to_the_default_for_values_below_one()
    {
        config(['auth.passwords.users.expire' => 0]);
        $token = $this->createResetToken($this->userAEmail, Carbon::now()->subMinutes(30));
        $this->assertFalse(\App\Models\User\PasswordReset::where('token', $token)->first()->isExpired());

        $token_old = $this->createResetToken($this->userBEmail, Carbon::now()->subMinutes(61));
        $this->assertTrue(\App\Models\User\PasswordReset::where('token', $token_old)->first()->isExpired());
    }

    private function signIn(string $email, string $password, string $remote_addr, array $headers = []): TestResponse
    {
        return $this->send('POST', 'v4_internal_user.login', ['v' => 4], [
            'email' => $email,
            'password' => $password,
        ], $remote_addr, $headers);
    }

    private function signInV2(string $email, string $password, string $hash, string $remote_addr): TestResponse
    {
        return $this->send('POST', 'v2_user_login', ['v' => 2], [
            'email' => $email,
            'password' => $password,
            'hash' => $hash,
        ], $remote_addr);
    }

    private function requestPasswordReset(string $email, string $remote_addr, array $headers = []): TestResponse
    {
        return $this->send('POST', 'v4_internal_user.password_email', ['v' => 4], [
            'email' => $email,
            'project_id' => $this->projectId,
        ], $remote_addr, $headers);
    }

    /** @return string[] emails no user has */
    private function unknownEmails(int $count): array
    {
        $emails = [];
        for ($i = 0; $i < $count; $i++) {
            $emails[] = 'signin-limit-unknown-' . Str::lower(Str::random(12)) . '@example.test';
        }

        return $emails;
    }

    private function resetPassword(string $email, string $token, string $new_password): TestResponse
    {
        return $this->send('POST', 'v4_internal_user.password_reset', ['v' => 4], [
            'email' => $email,
            'project_id' => $this->projectId,
            'token_id' => $token,
            'new_password' => $new_password,
            'new_password_confirmation' => $new_password,
        ], '10.70.0.1');
    }

    private function resetPasswordWithOldPassword(string $email, string $old_password, string $new_password): TestResponse
    {
        return $this->send('POST', 'v4_internal_user.password_reset', ['v' => 4], [
            'email' => $email,
            'project_id' => $this->projectId,
            'old_password' => $old_password,
            'new_password' => $new_password,
            'new_password_confirmation' => $new_password,
        ], '10.70.1.1');
    }

    private function adminSignIn(string $email, string $password, string $remote_addr): TestResponse
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Auth::forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $remote_addr])
            ->post(route('api_key.login'), ['email' => $email, 'password' => $password]);
    }

    /**
     * Calls the API like a separate production request from the given IP: route controllers are
     * not reused between calls, so a status code set by one call cannot leak into the next.
     */
    private function send(
        string $method,
        string $route_name,
        array $route_params,
        array $data,
        string $remote_addr,
        array $headers = []
    ): TestResponse {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Auth::forgetGuards();

        $url = route($route_name, array_merge($route_params, ['key' => $this->apiKey]));

        return $this->withServerVariables(['REMOTE_ADDR' => $remote_addr])->json($method, $url, $data, $headers);
    }

    private function createResetToken(string $email, Carbon $created_at): string
    {
        // Starts with a letter, as most stored tokens do.
        $token = 't' . Str::random(63);
        // Inserted directly: the model always stamps created_at with the current time.
        DB::connection('dbp_users')->table('password_resets')->insert([
            'email' => $email,
            'token' => $token,
            'created_at' => $created_at->toDateTimeString(),
        ]);
        $this->recordCreatedRow('dbp_users', 'password_resets', $token, 'token');

        return $token;
    }

    private function passwordHash(int $user_id): string
    {
        return (string) DB::connection('dbp_users')->table('users')->where('id', $user_id)->value('password');
    }

    private function signInKey(string $email): string
    {
        return app(SignInLimiter::class)->key($email);
    }

    private function rememberResetKeys(string $email, string $ip): void
    {
        $this->limiterKeys[] = 'password-reset:' . sha1(app(SignInLimiter::class)->accountIdentity($email));
        $this->limiterKeys[] = 'password-reset-ip:' . $ip;
    }

    /**
     * Spellings of the email that users.email (utf8mb4_unicode_ci) treats as equal to it.
     *
     * @return array<string, string>
     */
    private function emailVariants(string $email): array
    {
        return [
            'zero width space' => mb_substr($email, 0, 2) . "\u{200B}" . mb_substr($email, 2),
            'accented letter' => preg_replace('/o/', 'ö', $email, 1),
            'accented capitals' => strtoupper(mb_substr($email, 0, 1)) . preg_replace('/e/', 'É', mb_substr($email, 1), 1),
        ];
    }
}
