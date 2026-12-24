<?php

namespace Tests\Feature;

use App\Rules\NoLineBreaks;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class NoLineBreaksRuleTest extends TestCase
{
    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function values(): array
    {
        return [
            'normal email' => ['user@example.test', true],
            'quoted email with a space' => ['"john smith"@example.test', true],
            'CRLF inside quotes' => ["\"x\r\nBcc: attacker@example.test\"@example.test", false],
            'LF inside quotes' => ["\"x\nBcc: attacker@example.test\"@example.test", false],
            'CR inside quotes' => ["\"x\rBcc: attacker@example.test\"@example.test", false],
            'LF without quotes' => ["x\n@example.test", false],
            'tab' => ["x\t@example.test", true],
            'not a string' => [['a', 'b'], true],
        ];
    }

    /**
     * @group account_email_line_breaks
     * @test
     * @dataProvider values
     */
    public function it_refuses_only_values_with_a_line_break($value, bool $passes): void
    {
        $validator = Validator::make(['email' => $value], ['email' => [new NoLineBreaks()]]);

        $this->assertSame($passes, $validator->passes());
        $this->assertSame(!$passes, NoLineBreaks::hasLineBreak($value));
        if (!$passes) {
            $this->assertSame('The email must not contain line breaks.', $validator->errors()->first('email'));
        }
    }
}
