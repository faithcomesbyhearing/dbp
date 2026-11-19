<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Counts failed email sign-ins per account, whatever the IP.
 *
 * The key holds only a hash of the email, so the count is shared by every IP and every
 * API host that uses the same cache. Unknown emails are counted the same way as known
 * ones, so the limit does not tell which accounts exist.
 */
class SignInLimiter
{
    private const DEFAULT_MAX_FAILED_ATTEMPTS = 10;
    private const DEFAULT_LOCKOUT_MINUTES = 15;

    public function tooManyAttempts(string $email): bool
    {
        return RateLimiter::tooManyAttempts($this->key($email), $this->maxFailedAttempts());
    }

    /**
     * Seconds until the account accepts sign-ins again.
     */
    public function availableIn(string $email): int
    {
        return max(1, RateLimiter::availableIn($this->key($email)));
    }

    public function hit(string $email): void
    {
        RateLimiter::hit($this->key($email), $this->lockoutMinutes() * 60);
    }

    public function clear(string $email): void
    {
        RateLimiter::clear($this->key($email));
    }

    public function key(string $email): string
    {
        return 'signin-failed:' . sha1(strtolower(trim($email)));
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
