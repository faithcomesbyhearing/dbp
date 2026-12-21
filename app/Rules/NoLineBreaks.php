<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses a value that contains a carriage return or a line feed anywhere, quoted part included.
 *
 * An account email with a line break ends up as-is in mail headers and in the SMTP command
 * (CVE-2026-45067, symfony/mime before 7.4.12), so emails the API sends could get extra
 * recipients or changed text. Only line breaks are checked here: the email format check of
 * #98543 is meant to be added next to this rule, and any address it accepts has no line break.
 */
class NoLineBreaks implements ValidationRule
{
    public static function hasLineBreak($value): bool
    {
        return is_string($value) && strpbrk($value, "\r\n") !== false;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::hasLineBreak($value)) {
            $fail('The :attribute must not contain line breaks.');
        }
    }
}
