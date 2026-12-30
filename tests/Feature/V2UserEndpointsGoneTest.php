<?php

namespace Tests\Feature;

use App\Http\Middleware\Cors;
use Tests\TestCase;

/**
 * 98969 (H-02): v2 user endpoints are switched off. A 410 response carries no
 * password, confirmation code, or account token, and it does not return another
 * user's record.
 */
class V2UserEndpointsGoneTest extends TestCase
{
    /**
     * @group V2
     * @test
     */
    public function userLookupLoginBookmarksAndAnnotationsAreGone()
    {
        $calls = [
            ['GET', '/users/user', ['v' => 2, 'id' => 1123, 'key' => 'test-key']],
            ['POST', '/users/user', ['v' => 2, 'email' => 'a@example.com', 'password' => 'secret-value', 'username' => 'a']],
            ['POST', '/users/login', ['v' => 2, 'email' => 'a@example.com', 'password' => 'secret-value']],
            ['PUT', '/users/login', ['v' => 2, 'email' => 'a@example.com', 'password' => 'secret-value']],
            ['GET', '/annotations/list', ['v' => 2, 'user_id' => 1123, 'key' => 'test-key']],
            ['GET', '/annotations/bookmark', ['v' => 2, 'user_id' => 1123, 'key' => 'test-key']],
            ['GET', '/annotations/note', ['v' => 2, 'user_id' => 1123, 'key' => 'test-key']],
            ['GET', '/annotations/highlight', ['v' => 2, 'user_id' => 1123, 'key' => 'test-key']],
        ];

        foreach ($calls as [$method, $uri, $query]) {
            $response = $this->call($method, $uri, $query);
            $response->assertStatus(410);

            $body = $response->getContent();
            $this->assertStringNotContainsString('secret-value', $body);
            $this->assertStringNotContainsString('confirmation_code', $body);
            $this->assertStringNotContainsString('"password"', $body);
        }
    }

    /**
     * 109978: OPTIONS on the v2 user lookup and login returns 204 from the Cors
     * middleware and carries no user data.
     *
     * @group V2
     * @test
     */
    public function userLookupAndLoginOptionsReturnNoContentAndNoUserData()
    {
        foreach ($this->optionsCalls() as [$method, $uri, $query]) {
            $response = $this->call($method, $uri, $query);
            $response->assertStatus(204);
            $this->assertNoUserData($response->getContent());
        }
    }

    /**
     * 109978: without the Cors middleware, the OPTIONS routes for the v2 user
     * lookup and login return 410 and never reach the old sign-in.
     *
     * @group V2
     * @test
     */
    public function userLookupAndLoginOptionsRoutesAreGone()
    {
        $this->withoutMiddleware(Cors::class);

        foreach ($this->optionsCalls() as [$method, $uri, $query]) {
            $response = $this->call($method, $uri, $query);
            $response->assertStatus(410);
            $this->assertNoUserData($response->getContent());
        }
    }

    private function optionsCalls(): array
    {
        return [
            ['OPTIONS', '/users/user', ['v' => 2, 'id' => 1123, 'key' => 'test-key']],
            ['OPTIONS', '/users/login', ['v' => 2, 'email' => 'a@example.com', 'password' => 'secret-value']],
        ];
    }

    private function assertNoUserData(string $body): void
    {
        $this->assertStringNotContainsString('secret-value', $body);
        $this->assertStringNotContainsString('confirmation_code', $body);
        $this->assertStringNotContainsString('"password"', $body);
        $this->assertStringNotContainsString('user_data', $body);
    }
}
