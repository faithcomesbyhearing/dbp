<?php

namespace Tests\Feature\Concerns;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Rows for the user ownership tests: a project, a developer user with an API key,
 * users A and B in the project, and a user token for each of them.
 *
 * Every row the fixtures insert is recorded and deleted by deleteUserOwnershipFixtures(),
 * together with the rows the API wrote for users A and B (notes, bookmarks, highlights,
 * accounts, plans, playlists, password resets and tokens).
 */
trait UserOwnershipFixtures
{
    protected string $apiKey;
    protected int $developerId;
    protected int $projectId;
    protected int $userAId;
    protected int $userBId;
    protected string $userAToken;
    protected string $userBToken;
    protected string $userAEmail;
    protected string $userBEmail;

    /**
     * Rows inserted by the fixtures, deleted in reverse order.
     *
     * @var array<int, array{connection: string, table: string, column: string, value: mixed}>
     */
    private array $createdRows = [];

    /** @var int[] */
    private array $createdUserIds = [];

    protected function createUserOwnershipFixtures(): void
    {
        $users = DB::connection('dbp_users');

        $developer_role_id = $this->roleIdForSlug('developer');
        $user_role_id = $this->roleIdForSlug('user');

        $this->projectId = $this->unusedProjectId();
        $users->table('projects')->insert([
            'id' => $this->projectId,
            'name' => 'User ownership test project ' . Str::random(8),
            'description' => 'Temporary project for user ownership feature tests.',
            'sensitive' => 0,
        ]);
        $this->recordCreatedRow('dbp_users', 'projects', $this->projectId);

        $this->developerId = $this->createUser('developer');
        $this->addProjectMember($this->developerId, $developer_role_id);

        $this->apiKey = 'user-owner-test-' . Str::lower(Str::random(24));
        $key_id = $users->table('user_keys')->insertGetId([
            'user_id' => $this->developerId,
            'key' => $this->apiKey,
            'name' => 'User ownership test key',
            'description' => 'Temporary API key for user ownership feature tests.',
        ]);
        $this->recordCreatedRow('dbp_users', 'user_keys', $key_id);

        $this->userAId = $this->createUser('a');
        $this->userBId = $this->createUser('b');
        $this->addProjectMember($this->userAId, $user_role_id);
        $this->addProjectMember($this->userBId, $user_role_id);
        $this->userAEmail = (string) $users->table('users')->where('id', $this->userAId)->value('email');
        $this->userBEmail = (string) $users->table('users')->where('id', $this->userBId)->value('email');

        $this->userAToken = $this->createUserToken($this->userAId);
        $this->userBToken = $this->createUserToken($this->userBId);
    }

    protected function deleteUserOwnershipFixtures(): void
    {
        $users = DB::connection('dbp_users');
        $user_ids = $this->createdUserIds;

        if (!empty($user_ids)) {
            $this->deleteUserWrittenRows($user_ids);
        }

        foreach (array_reverse($this->createdRows) as $row) {
            DB::connection($row['connection'])
                ->table($row['table'])
                ->where($row['column'], $row['value'])
                ->delete();
        }
        $this->createdRows = [];

        if (!empty($user_ids)) {
            $users->table('project_members')->whereIn('user_id', $user_ids)->delete();
            $users->table('user_api_tokens')->whereIn('user_id', $user_ids)->delete();
            $users->table('user_keys')->whereIn('user_id', $user_ids)->delete();
            $users->table('profiles')->whereIn('user_id', $user_ids)->delete();
            $users->table('users')->whereIn('id', $user_ids)->delete();
        }
        $this->createdUserIds = [];
    }

    /**
     * Records a row inserted by a test, so it is deleted after the test.
     */
    protected function recordCreatedRow(string $connection, string $table, $value, string $column = 'id'): void
    {
        $this->createdRows[] = [
            'connection' => $connection,
            'table' => $table,
            'column' => $column,
            'value' => $value,
        ];
    }

    /**
     * Calls a v4 route with the test API key and, when given, a user token as a Bearer token.
     */
    protected function callApi(
        string $method,
        string $route_name,
        array $route_params = [],
        array $data = [],
        ?string $user_token = null
    ): TestResponse {
        // The token guard keeps the user of the previous request; each call starts fresh.
        Auth::forgetGuards();

        $url = route($route_name, array_merge($route_params, ['v' => 4, 'key' => $this->apiKey]));
        $headers = $user_token !== null ? ['Authorization' => 'Bearer ' . $user_token] : [];

        return $this->json($method, $url, $data, $headers);
    }

    protected function createUser(string $label): int
    {
        $user_id = DB::connection('dbp_users')->table('users')->insertGetId([
            'v2_id' => 0,
            'name' => 'Ownership test ' . $label,
            'first_name' => 'Ownership',
            'last_name' => 'Test ' . $label,
            'email' => 'ownership-test-' . $label . '-' . Str::lower(Str::random(12)) . '@example.test',
            'password' => bcrypt(Str::random(20)),
            'activated' => 1,
            'token' => Str::random(24),
        ]);
        $this->createdUserIds[] = (int) $user_id;

        return (int) $user_id;
    }

    protected function createUserToken(int $user_id): string
    {
        $plain_token = Str::random(60);
        $token_id = DB::connection('dbp_users')->table('user_api_tokens')->insertGetId([
            'user_id' => $user_id,
            'api_token' => hash('sha256', $plain_token),
        ]);
        $this->recordCreatedRow('dbp_users', 'user_api_tokens', $token_id);

        return $plain_token;
    }

    private function addProjectMember(int $user_id, int $role_id): void
    {
        DB::connection('dbp_users')->table('project_members')->insert([
            'user_id' => $user_id,
            'project_id' => $this->projectId,
            'role_id' => $role_id,
            'subscribed' => 0,
        ]);
    }

    private function roleIdForSlug(string $slug): int
    {
        $roles = DB::connection('dbp_users')->table('roles');
        $role_id = (int) $roles->where('slug', $slug)->value('id');
        if ($role_id !== 0) {
            return $role_id;
        }

        // roles.id is a tinyint: an explicit id leaves the auto-increment counter alone, so repeated runs
        // that create and delete these roles do not use up the 255 ids.
        $role_id = (int) DB::connection('dbp_users')->table('roles')->max('id') + 1;
        DB::connection('dbp_users')->table('roles')->insert([
            'id' => $role_id,
            'name' => ucfirst($slug),
            'slug' => $slug,
            'description' => 'Created by the user ownership feature tests.',
            'level' => 1,
        ]);
        $this->recordCreatedRow('dbp_users', 'roles', $role_id);

        return $role_id;
    }

    private function unusedProjectId(): int
    {
        $projects = DB::connection('dbp_users')->table('projects');
        do {
            $project_id = random_int(60000, 65000);
        } while ($projects->clone()->where('id', $project_id)->exists());

        return $project_id;
    }

    /**
     * Deletes the rows the API wrote for the fixture users. Their ids exist only for this test.
     *
     * @param int[] $user_ids
     */
    private function deleteUserWrittenRows(array $user_ids): void
    {
        $users = DB::connection('dbp_users');
        $schema = Schema::connection('dbp_users');

        $highlight_color_ids = $users->table('user_highlights')
            ->whereIn('user_id', $user_ids)
            ->pluck('highlighted_color')
            ->all();

        $annotation_tables = [
            'note_id' => 'user_notes',
            'bookmark_id' => 'user_bookmarks',
            'highlight_id' => 'user_highlights',
        ];
        foreach ($annotation_tables as $column => $table) {
            $ids = $users->table($table)->whereIn('user_id', $user_ids)->pluck('id')->all();
            if (!empty($ids) && $schema->hasTable('user_annotation_tags')) {
                $users->table('user_annotation_tags')->whereIn($column, $ids)->delete();
            }
            $users->table($table)->whereIn('user_id', $user_ids)->delete();
        }

        // Colors the highlight store created for these highlights; colors other highlights use stay.
        if (!empty($highlight_color_ids)) {
            $used_color_ids = $users->table('user_highlights')
                ->whereIn('highlighted_color', $highlight_color_ids)
                ->pluck('highlighted_color')
                ->all();
            $users->table('user_highlight_colors')
                ->whereIn('id', array_diff($highlight_color_ids, $used_color_ids))
                ->where('color', 'like', 'generated\_%')
                ->delete();
        }

        $user_plan_ids = $users->table('plans')->whereIn('user_id', $user_ids)->pluck('id')->all();
        $user_playlist_ids = $users->table('user_playlists')->whereIn('user_id', $user_ids)->pluck('id')->all();
        if (!empty($user_plan_ids)) {
            $user_playlist_ids = array_merge(
                $user_playlist_ids,
                $users->table('plan_days')
                    ->whereIn('plan_id', $user_plan_ids)
                    ->whereNotNull('playlist_id')
                    ->pluck('playlist_id')
                    ->all()
            );
        }
        $user_playlist_ids = array_values(array_unique($user_playlist_ids));

        $users->table('user_plans')->whereIn('user_id', $user_ids)->delete();
        if (!empty($user_plan_ids)) {
            $users->table('user_plans')->whereIn('plan_id', $user_plan_ids)->delete();
            if ($schema->hasTable('plans_localization')) {
                $users->table('plans_localization')->whereIn('plan_id', $user_plan_ids)->delete();
            }
            $plan_day_ids = $users->table('plan_days')->whereIn('plan_id', $user_plan_ids)->pluck('id')->all();
            if (!empty($plan_day_ids)) {
                $users->table('plan_days_completed')->whereIn('plan_day_id', $plan_day_ids)->delete();
            }
            $users->table('plan_days')->whereIn('plan_id', $user_plan_ids)->delete();
            $users->table('plans')->whereIn('id', $user_plan_ids)->delete();
        }
        $users->table('plan_days_completed')->whereIn('user_id', $user_ids)->delete();

        if (!empty($user_playlist_ids)) {
            $item_ids = $users->table('playlist_items')->whereIn('playlist_id', $user_playlist_ids)->pluck('id')->all();
            if (!empty($item_ids)) {
                $users->table('playlist_items_completed')->whereIn('playlist_item_id', $item_ids)->delete();
            }
            $users->table('playlist_items')->whereIn('playlist_id', $user_playlist_ids)->delete();
            $users->table('playlists_followers')->whereIn('playlist_id', $user_playlist_ids)->delete();
            $users->table('user_playlists')->whereIn('id', $user_playlist_ids)->delete();
        }
        $users->table('playlist_items_completed')->whereIn('user_id', $user_ids)->delete();
        $users->table('playlists_followers')->whereIn('user_id', $user_ids)->delete();

        $users->table('user_accounts')->whereIn('user_id', $user_ids)->delete();

        $emails = $users->table('users')->whereIn('id', $user_ids)->pluck('email')->filter()->all();
        if (!empty($emails)) {
            $users->table('password_resets')->whereIn('email', $emails)->delete();
        }
    }
}
