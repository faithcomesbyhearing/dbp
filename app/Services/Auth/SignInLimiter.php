<?php

namespace App\Services\Auth;

use App\Models\User\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Counts email sign-in attempts per account, whatever the IP.
 *
 * The key is built from the stored account, not from the email as typed: users.email uses a
 * collation that treats accented letters, letter case and ignorable characters (such as U+200B)
 * as equal, so many spellings reach the same user and must share one count. An email with no
 * user is counted under its normalized spelling, so the limit does not tell which accounts exist.
 *
 * An attempt is counted before the password is checked, so parallel requests cannot all pass the
 * check before the first failure is stored. A successful sign-in clears the count.
 */
class SignInLimiter
{
    private const DEFAULT_MAX_FAILED_ATTEMPTS = 10;
    private const DEFAULT_LOCKOUT_MINUTES = 15;

    /**
     * Counts one attempt for the key. Returns false when the account is over the limit;
     * the password must not be checked then.
     */
    public function attempt(string $key): bool
    {
        $max_attempts = $this->maxFailedAttempts();
        if (RateLimiter::tooManyAttempts($key, $max_attempts)) {
            return false;
        }

        return RateLimiter::hit($key, $this->lockoutMinutes() * 60) <= $max_attempts;
    }

    /**
     * Seconds until the account accepts sign-ins again.
     */
    public function availableIn(string $key): int
    {
        return max(1, RateLimiter::availableIn($key));
    }

    public function clear(string $key): void
    {
        RateLimiter::clear($key);
    }

    /**
     * The limiter key for the account the email signs in to.
     */
    public function key(string $email): string
    {
        return 'signin-failed:' . sha1($this->accountIdentity($email));
    }

    /**
     * The account the email reaches: the user id when a user matches the email the way the
     * sign-in lookup does, otherwise the email trimmed and in lower case.
     */
    public function accountIdentity(string $email): string
    {
        $user_id = trim($email) === '' ? null : User::where('email', $email)->value('id');

        return $user_id ? 'user:' . $user_id : 'email:' . strtolower(trim($email));
    }

    private function maxFailedAttempts(): int
    {
        return self::positiveConfig('auth.signin_limit.max_failed_attempts', self::DEFAULT_MAX_FAILED_ATTEMPTS);
    }

    private function lockoutMinutes(): int
    {
        return self::positiveConfig('auth.signin_limit.lockout_minutes', self::DEFAULT_LOCKOUT_MINUTES);
    }

    /**
     * Reads a limit from the configuration; a missing value or one below 1 falls back to the default.
     */
    public static function positiveConfig(string $key, int $default): int
    {
        $value = (int) config($key, $default);

        return $value < 1 ? $default : $value;
    }
}
