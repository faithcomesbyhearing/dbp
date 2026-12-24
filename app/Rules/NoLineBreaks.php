<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses a value that contains a carriage return or a line feed anywhere, quoted part included.
 *
 * An account email with a line break ends up as-is in mail headers and in the SMTP command
 * (CVE-2026-45067, symfony/mime before 7.4.12), so emails the API sends could get extra
 * recipients or changed text. Only line breaks are checked here. This rule is meant to sit
 * alongside a separate email-format check, not to replace it: an RFC-mode format check
 * (Laravel `email` or `email:rfc`) can still accept a quoted line break, so this rule stays on
 * every account-email path. A format check should use a mode that also refuses CR and LF
 * (for example `email:filter`).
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
