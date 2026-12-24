<?php

namespace Tests\Feature;

use App\Models\User\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\UserOwnershipFixtures;
use Tests\TestCase;

/**
 * Covers the responses of the API key dashboard request actions.
 */
class ApiKeyDashboardTest extends TestCase
{
    use UserOwnershipFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createUserOwnershipFixtures();
    }

    protected function tearDown(): void
    {
        $this->deleteUserOwnershipFixtures();

        parent::tearDown();
    }

    /**
     * @group api_key_dashboard
     * @test
     */
    public function api_key_routes_return_the_check_response(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $this->actingAs(User::find($this->userAId));
        $email = 'api-key-dashboard-test-' . Str::lower(Str::random(12)) . '@example.test';
        $key = 'api-key-dashboard-test-' . Str::random(16);

        $routes = [
            'api_key.change_api_key_state' => ['key_request_id' => 0, 'state' => 2],
            'api_key.approve_api_key' => ['key_request_id' => 0, 'email' => $email, 'key' => $key],
            'api_key.delete_api_key' => ['key_request_id' => 0, 'key' => $key],
        ];
        foreach ($routes as $route => $data) {
            $this->post(route($route), $data)->assertStatus(403);
        }

        $this->assertFalse(DB::connection('dbp_users')->table('users')->where('email', $email)->exists());
        $this->assertFalse(DB::connection('dbp_users')->table('user_keys')->where('key', $key)->exists());
    }
}
