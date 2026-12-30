<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\User\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

/**
 * Covers the responses of the API key dashboard page and its request actions.
 */
class ApiKeyDashboardTest extends TestCase
{
    private int $adminId;
    private int $userId;
    private int $keyRequestId;
    private string $requestEmail;
    private string $temporaryKey;

    /** @var int[] */
    private array $createdUserIds = [];
    /** @var int[] */
    private array $createdRoleUserIds = [];
    private ?int $createdRoleId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $users = DB::connection('dbp_users');

        $this->adminId = $this->createUser('admin');
        $this->userId = $this->createUser('user');

        $admin_role_id = (int) $users->table('roles')->where('slug', 'admin')->value('id');
        if ($admin_role_id === 0) {
            $admin_role_id = (int) $users->table('roles')->max('id') + 1;
            $users->table('roles')->insert([
                'id' => $admin_role_id,
                'name' => 'Admin',
                'slug' => 'admin',
                'description' => 'Created by the API key dashboard tests.',
                'level' => 1,
            ]);
            $this->createdRoleId = $admin_role_id;
        }
        $this->createdRoleUserIds[] = (int) $users->table('role_user')->insertGetId([
            'role_id' => $admin_role_id,
            'user_id' => $this->adminId,
            'organization_id' => 0,
        ]);

        $this->requestEmail = 'api-key-dashboard-request-' . Str::lower(Str::random(12)) . '@example.test';
        $this->temporaryKey = Uuid::uuid4()->toString();
        $this->keyRequestId = (int) $users->table('user_key_requests')->insertGetId([
            'name' => 'API key dashboard test',
            'email' => $this->requestEmail,
            'description' => 'Temporary key request for the API key dashboard tests.',
            'temporary_key' => $this->temporaryKey,
            'state' => 1,
            'application_name' => 'API key dashboard test app',
            'application_url' => 'https://example.test',
        ]);
    }

    protected function tearDown(): void
    {
        $users = DB::connection('dbp_users');

        $users->table('user_key_requests')->where('id', $this->keyRequestId)->delete();

        // The approve action creates a user for the request email.
        $request_user_ids = $users->table('users')->where('email', $this->requestEmail)->pluck('id')->all();
        $user_ids = array_merge($this->createdUserIds, $request_user_ids);

        $key_ids = $users->table('user_keys')->whereIn('user_id', $user_ids)->pluck('id')->all();
        if (!empty($key_ids)) {
            $users->table('access_group_api_keys')->whereIn('key_id', $key_ids)->delete();
            $users->table('user_keys')->whereIn('id', $key_ids)->delete();
        }
        $users->table('role_user')->whereIn('id', $this->createdRoleUserIds)->delete();
        if ($this->createdRoleId !== null) {
            $users->table('roles')->where('id', $this->createdRoleId)->delete();
        }
        $users->table('users')->whereIn('id', $user_ids)->delete();

        parent::tearDown();
    }

    /**
     * @group api_key_dashboard
     * @test
     */
    public function dashboard_page_for_a_user(): void
    {
        $this->actingAs(User::find($this->userId));

        $response = $this->get(route('api_key.dashboard', ['search' => $this->requestEmail]));

        $response->assertStatus(403);
        $response->assertDontSee($this->requestEmail, false);
        $response->assertDontSee($this->temporaryKey, false);
    }

    /**
     * @group api_key_dashboard
     * @test
     */
    public function dashboard_page_for_an_admin(): void
    {
        $this->actingAs(User::find($this->adminId));

        $response = $this->get(route('api_key.dashboard', ['search' => $this->requestEmail]));

        $response->assertStatus(200);
        $response->assertSee($this->requestEmail, false);
    }

    /**
     * @group api_key_dashboard
     * @test
     */
    public function api_key_routes_for_a_user(): void
    {
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs(User::find($this->userId));
        $key = 'api-key-dashboard-test-' . Str::random(16);

        $routes = [
            'api_key.change_api_key_state' => ['key_request_id' => $this->keyRequestId, 'state' => 2],
            'api_key.approve_api_key' => [
                'key_request_id' => $this->keyRequestId,
                'email' => $this->requestEmail,
                'key' => $key,
            ],
            'api_key.delete_api_key' => [
                'key_request_id' => $this->keyRequestId,
                'email' => $this->requestEmail,
                'key' => $key,
            ],
        ];
        foreach ($routes as $route => $data) {
            $this->post(route($route), $data)->assertStatus(403);
        }

        $users = DB::connection('dbp_users');
        $this->assertSame(1, (int) $users->table('user_key_requests')->where('id', $this->keyRequestId)->value('state'));
        $this->assertFalse($users->table('users')->where('email', $this->requestEmail)->exists());
        $this->assertFalse($users->table('user_keys')->where('key', $key)->exists());
    }

    /**
     * @group api_key_dashboard
     * @test
     */
    public function api_key_routes_for_an_admin(): void
    {
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs(User::find($this->adminId));
        $users = DB::connection('dbp_users');
        $key = 'api-key-dashboard-test-' . Str::random(16);

        $this->post(route('api_key.change_api_key_state'), [
            'key_request_id' => $this->keyRequestId,
            'state' => 3,
        ])->assertStatus(200);
        $this->assertSame(3, (int) $users->table('user_key_requests')->where('id', $this->keyRequestId)->value('state'));

        $this->post(route('api_key.approve_api_key'), [
            'key_request_id' => $this->keyRequestId,
            'email' => $this->requestEmail,
            'name' => 'API key dashboard test',
            'key' => $key,
        ])->assertStatus(201);
        $this->assertSame(2, (int) $users->table('user_key_requests')->where('id', $this->keyRequestId)->value('state'));
        $this->assertTrue($users->table('user_keys')->where('key', $key)->exists());

        $this->post(route('api_key.delete_api_key'), [
            'key_request_id' => $this->keyRequestId,
            'email' => $this->requestEmail,
            'key' => $key,
        ])->assertStatus(200);
        $this->assertSame(3, (int) $users->table('user_key_requests')->where('id', $this->keyRequestId)->value('state'));
        $this->assertFalse($users->table('user_keys')->where('key', $key)->exists());
    }

    private function createUser(string $label): int
    {
        $user_id = (int) DB::connection('dbp_users')->table('users')->insertGetId([
            'v2_id' => 0,
            'name' => 'API key dashboard test ' . $label,
            'first_name' => 'API key dashboard',
            'last_name' => 'Test ' . $label,
            'email' => 'api-key-dashboard-' . $label . '-' . Str::lower(Str::random(12)) . '@example.test',
            'password' => bcrypt(Str::random(20)),
            'activated' => 1,
            'token' => Str::random(24),
        ]);
        $this->createdUserIds[] = $user_id;

        return $user_id;
    }
}
