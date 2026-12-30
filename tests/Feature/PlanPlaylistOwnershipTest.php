<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\UserOwnershipFixtures;
use Tests\TestCase;

class PlanPlaylistOwnershipTest extends TestCase
{
    use UserOwnershipFixtures;

    private const DELETE_DAYS_FORBIDDEN_MESSAGE = "Only the plan's owner can delete its days.";
    private const PLAYLIST_NOT_PUBLISHED_MESSAGE = 'This playlist is not published.';

    private string $bibleId;

    protected function setUp(): void
    {
        parent::setUp();

        $language_id = (int) DB::connection('dbp')->table('languages')->where('iso', 'eng')->value('id');
        if ($language_id === 0) {
            $this->markTestSkipped('Needs the English language row (iso eng) in the dbp database.');
        }

        $this->createUserOwnershipFixtures();
        $this->createBible($language_id);

        config([
            'auth.compat_users.api_keys.user_data_access' => $this->apiKey,
            // HLS is built locally; the external streaming service is never called by these tests.
            'services.biblebrain_services.enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        $this->deleteUserOwnershipFixtures();

        parent::tearDown();
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function a_subscriber_cannot_delete_the_days_of_a_saved_plan(): void
    {
        $plan_id = $this->createPlanThroughApi($this->userAToken, 3);
        $day_ids = $this->planDayIds($plan_id);
        $playlist_ids = $this->planPlaylistIds($plan_id);
        $this->assertCount(3, $day_ids);

        $this->request('POST', 'v4_internal_plans.save', ['plan_id' => $plan_id], [], $this->userBToken)
            ->assertStatus(200);

        // Saving a published plan as a subscriber keeps every day of the original plan.
        $this->assertSame($day_ids, $this->planDayIds($plan_id));
        $this->assertSame(3, $this->countLivePlaylists($playlist_ids));

        $this->request(
            'DELETE',
            'v4_internal_plans_days.delete',
            ['plan_id' => $plan_id, 'days' => implode(',', $day_ids)],
            [],
            $this->userBToken
        )->assertStatus(403)->assertJson([
            'error' => ['message' => self::DELETE_DAYS_FORBIDDEN_MESSAGE, 'status_code' => 403],
        ]);

        $this->assertSame($day_ids, $this->planDayIds($plan_id));
        $this->assertSame(3, $this->countLivePlaylists($playlist_ids));

        // The owner still deletes days of the own plan.
        $this->request(
            'DELETE',
            'v4_internal_plans_days.delete',
            ['plan_id' => $plan_id, 'days' => (string) $day_ids[0]],
            [],
            $this->userAToken
        )->assertStatus(200);

        $this->assertSame(array_slice($day_ids, 1), $this->planDayIds($plan_id));
        $this->assertSame(2, $this->countLivePlaylists($playlist_ids));
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function delete_days_needs_a_user_token_and_an_existing_plan(): void
    {
        $plan_id = $this->createPlanThroughApi($this->userAToken, 1);
        $day_ids = $this->planDayIds($plan_id);

        $this->request('DELETE', 'v4_internal_plans_days.delete', [
            'plan_id' => $plan_id,
            'days' => (string) $day_ids[0],
        ])->assertStatus(401);

        $this->request('DELETE', 'v4_internal_plans_days.delete', [
            'plan_id' => $this->unusedId('plans'),
            'days' => (string) $day_ids[0],
        ], [], $this->userBToken)->assertStatus(404);

        $this->assertSame($day_ids, $this->planDayIds($plan_id));
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function a_draft_plan_is_hidden_from_everyone_but_its_owner(): void
    {
        $plan_id = $this->createPlanThroughApi($this->userAToken, 2);
        $this->request('POST', 'v4_internal_plans.draft', ['plan_id' => $plan_id, 'draft' => 'true'], [], $this->userAToken)
            ->assertStatus(200);
        $this->assertSame(1, (int) DB::connection('dbp_users')->table('plans')->where('id', $plan_id)->value('draft'));

        // The owner sees and starts the own draft as before.
        $this->request('GET', 'v4_internal_plans.show', ['plan_id' => $plan_id], [], $this->userAToken)
            ->assertStatus(200)
            ->assertJsonPath('id', $plan_id);
        $this->request(
            'POST',
            'v4_internal_plans.start',
            ['plan_id' => $plan_id, 'start_date' => '2026-11-20'],
            [],
            $this->userAToken
        )->assertStatus(200);

        $not_found = ['error' => ['message' => 'Plan Not Found', 'status_code' => 404]];

        $this->request('GET', 'v4_internal_plans.show', ['plan_id' => $plan_id], [], $this->userBToken)
            ->assertStatus(404)->assertJson($not_found);
        $this->request('GET', 'v4_internal_plans.show', ['plan_id' => $plan_id])
            ->assertStatus(404)->assertJson($not_found);
        $this->request(
            'GET',
            'v4_internal_plans.translate',
            ['plan_id' => $plan_id, 'bible_id' => $this->bibleId],
            [],
            $this->userBToken
        )->assertStatus(404)->assertJson($not_found);
        $this->request(
            'POST',
            'v4_internal_plans.start',
            ['plan_id' => $plan_id, 'start_date' => '2026-11-20'],
            [],
            $this->userBToken
        )->assertStatus(404)->assertJson($not_found);

        $users = DB::connection('dbp_users');
        $this->assertFalse($users->table('user_plans')->where('plan_id', $plan_id)->where('user_id', $this->userBId)->exists());
        // No copy was made for user B by the refused translate.
        $this->assertSame(0, $users->table('plans')->where('user_id', $this->userBId)->count());

        // Published again, the plan is visible to others as before.
        $this->request('POST', 'v4_internal_plans.draft', ['plan_id' => $plan_id, 'draft' => 'false'], [], $this->userAToken)
            ->assertStatus(200);
        $this->request('GET', 'v4_internal_plans.show', ['plan_id' => $plan_id], [], $this->userBToken)
            ->assertStatus(200)
            ->assertJsonPath('id', $plan_id);
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function unsave_returns_nothing_of_another_users_draft_plan(): void
    {
        $plan_id = $this->createPlanThroughApi($this->userAToken, 2);
        $users = DB::connection('dbp_users');
        $record_of_b = fn () => $users->table('user_plans')->where('plan_id', $plan_id)->where('user_id', $this->userBId);
        $not_found = ['error' => ['message' => 'Plan Not Found', 'status_code' => 404]];

        // User B saves the published plan, then user A turns it back into a draft.
        $this->request('POST', 'v4_internal_plans.save', ['plan_id' => $plan_id], [], $this->userBToken)->assertStatus(200);
        $this->request('POST', 'v4_internal_plans.draft', ['plan_id' => $plan_id, 'draft' => 'true'], [], $this->userAToken)
            ->assertStatus(200);

        // User B can still remove the record, but gets nothing of the draft back.
        $response = $this->request('DELETE', 'v4_internal_plans.unsave', ['plan_id' => $plan_id], [], $this->userBToken);
        $response->assertStatus(404)->assertJson($not_found);
        $this->assertArrayNotHasKey('days', (array) $response->json(), 'No days of the draft are returned.');
        $this->assertFalse($record_of_b()->exists(), 'The record of user B is removed.');
        $this->request('DELETE', 'v4_internal_plans.unsave', ['plan_id' => $plan_id], [], $this->userBToken)
            ->assertStatus(404)->assertJson($not_found);

        // A started record of the draft is kept, and its state is not shown either (404, not 409).
        $users->table('user_plans')->insert([
            'user_id' => $this->userBId,
            'plan_id' => $plan_id,
            'start_date' => '2026-11-20 00:00:00',
            'percentage_completed' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->request('DELETE', 'v4_internal_plans.unsave', ['plan_id' => $plan_id], [], $this->userBToken)
            ->assertStatus(404)->assertJson($not_found);
        $this->assertTrue($record_of_b()->exists(), 'A started record is not removed.');
        $record_of_b()->delete();

        // The owner gets the same answers as before.
        $this->request('DELETE', 'v4_internal_plans.unsave', ['plan_id' => $plan_id], [], $this->userAToken)->assertStatus(409);

        // Published again, unsave returns the plan to user B as before.
        $this->request('POST', 'v4_internal_plans.draft', ['plan_id' => $plan_id, 'draft' => 'false'], [], $this->userAToken)
            ->assertStatus(200);
        $this->request('POST', 'v4_internal_plans.save', ['plan_id' => $plan_id], [], $this->userBToken)->assertStatus(200);
        $this->request('DELETE', 'v4_internal_plans.unsave', ['plan_id' => $plan_id], [], $this->userBToken)
            ->assertStatus(200)
            ->assertJsonPath('id', $plan_id);
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function the_compatibility_check_does_not_read_another_users_draft_plan(): void
    {
        $plan_id = $this->createPlanThroughApi($this->userAToken, 2);
        $this->request('POST', 'v4_internal_plans.draft', ['plan_id' => $plan_id, 'draft' => 'true'], [], $this->userAToken)
            ->assertStatus(200);
        $check = fn (?string $token) => $this->request('POST', 'v4_internal_plans.compatibility', [], [
            'plan_ids' => [$plan_id],
            'bible_ids' => [$this->bibleId],
        ], $token);

        foreach (['user B' => $this->userBToken, 'no user token' => null] as $caller => $token) {
            $response = $check($token);
            $response->assertStatus(200);
            $this->assertContains($plan_id, $response->json('meta.not_found.plan_ids'), $caller . ': the draft is not found.');
            $this->assertNotContains($plan_id, array_column((array) $response->json('data'), 'plan_id'), $caller . ': no entry for the draft.');
        }

        $response = $check($this->userAToken);
        $response->assertStatus(200);
        $this->assertNotContains($plan_id, $response->json('meta.not_found.plan_ids'), 'The owner can check the own draft.');
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function a_draft_playlist_is_forbidden_to_everyone_but_its_owner(): void
    {
        $playlist_id = $this->createPlaylist($this->userAId, true);
        $item_id = $this->createPlaylistItem($playlist_id);

        // The owner, with the own token, sees no change.
        $this->request('GET', 'v4_internal_playlists.show', ['playlist_id' => $playlist_id], [], $this->userAToken)
            ->assertStatus(200)
            ->assertJsonPath('id', $playlist_id);
        $this->request('GET', 'v4_internal_playlists.show_text', ['playlist_id' => $playlist_id], [], $this->userAToken)
            ->assertStatus(200);
        $this->assertNotForbidden(
            $this->request('GET', 'v4_internal_playlists.hls', ['playlist_id' => $playlist_id, 'api_token' => $this->userAToken]),
            'Playlist HLS for the owner'
        );
        $this->assertNotForbidden(
            $this->request('GET', 'v4_internal_playlists_item.hls', [
                'playlist_item_id' => $item_id,
                'api_token' => $this->userAToken,
            ]),
            'Playlist item HLS for the owner'
        );

        $calls = [
            'show' => ['v4_internal_playlists.show', ['playlist_id' => $playlist_id]],
            'text' => ['v4_internal_playlists.show_text', ['playlist_id' => $playlist_id]],
            'hls' => ['v4_internal_playlists.hls', ['playlist_id' => $playlist_id]],
            'item-hls' => ['v4_internal_playlists_item.hls', ['playlist_item_id' => $item_id]],
            'translate' => ['v4_internal_playlists.translate', ['playlist_id' => $playlist_id, 'bible_id' => $this->bibleId]],
        ];
        foreach ($calls as $label => [$route, $params]) {
            $this->assertNotPublished(
                $this->request('GET', $route, $params, [], $this->userBToken),
                'Draft playlist ' . $label . ' with the token of user B'
            );
        }

        $this->assertNotPublished(
            $this->request('GET', 'v4_internal_playlists.hls', ['playlist_id' => $playlist_id]),
            'Draft playlist hls without a user token'
        );
        $this->assertNotPublished(
            $this->request('GET', 'v4_internal_playlists_item.hls', ['playlist_item_id' => $item_id]),
            'Draft playlist item-hls without a user token'
        );
        $this->assertNotPublished(
            $this->request('GET', 'v4_internal_playlists.show', ['playlist_id' => $playlist_id]),
            'Draft playlist show without a user token'
        );

        // No copy was made for user B by the refused translate.
        $this->assertSame(0, DB::connection('dbp_users')->table('user_playlists')->where('user_id', $this->userBId)->count());

        // An unknown playlist is still 404.
        $this->request('GET', 'v4_internal_playlists.show', ['playlist_id' => $this->unusedId('user_playlists')], [], $this->userBToken)
            ->assertStatus(404);
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function following_a_draft_playlist_is_forbidden_to_everyone_but_its_owner(): void
    {
        $playlist_id = $this->createPlaylist($this->userAId, true);
        $this->createPlaylistItem($playlist_id);
        $followers = function (int $user_id) use ($playlist_id) {
            return DB::connection('dbp_users')->table('playlists_followers')
                ->where('playlist_id', $playlist_id)->where('user_id', $user_id)->count();
        };

        foreach (['follow' => 'true', 'unfollow' => 'false'] as $label => $follow) {
            $response = $this->request(
                'POST',
                'v4_internal_playlists.follow',
                ['playlist_id' => $playlist_id, 'follow' => $follow],
                [],
                $this->userBToken
            );
            $this->assertNotPublished($response, 'Draft playlist ' . $label . ' with the token of user B');
            $this->assertArrayNotHasKey('items', (array) $response->json(), 'No items of the draft are returned.');
        }
        $this->assertSame(0, $followers($this->userBId), 'User B does not follow the draft.');

        // A follower of a playlist that went back to draft can still stop following it.
        DB::connection('dbp_users')->table('playlists_followers')->insert([
            'playlist_id' => $playlist_id,
            'user_id' => $this->userBId,
        ]);
        $this->assertNotPublished(
            $this->request('POST', 'v4_internal_playlists.follow', ['playlist_id' => $playlist_id, 'follow' => 'false'], [], $this->userBToken),
            'Unfollowing a draft playlist with the token of user B'
        );
        $this->assertSame(0, $followers($this->userBId), 'The follower record of user B is removed.');

        // The owner sees no change.
        $this->request('POST', 'v4_internal_playlists.follow', ['playlist_id' => $playlist_id, 'follow' => 'false'], [], $this->userAToken)
            ->assertStatus(200)
            ->assertJsonPath('id', $playlist_id);

        // A published playlist can still be followed by other users.
        $published_id = $this->createPlaylist($this->userAId, false);
        $this->request('POST', 'v4_internal_playlists.follow', ['playlist_id' => $published_id, 'follow' => 'true'], [], $this->userBToken)
            ->assertStatus(200)
            ->assertJsonPath('id', $published_id);
        $this->assertSame(
            1,
            DB::connection('dbp_users')->table('playlists_followers')
                ->where('playlist_id', $published_id)->where('user_id', $this->userBId)->count()
        );
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function a_published_playlist_is_readable_by_other_users(): void
    {
        $playlist_id = $this->createPlaylist($this->userAId, false);
        $item_id = $this->createPlaylistItem($playlist_id);

        $this->request('GET', 'v4_internal_playlists.show', ['playlist_id' => $playlist_id], [], $this->userBToken)
            ->assertStatus(200)
            ->assertJsonPath('id', $playlist_id);
        $this->request('GET', 'v4_internal_playlists.show_text', ['playlist_id' => $playlist_id], [], $this->userBToken)
            ->assertStatus(200);
        $this->assertNotForbidden(
            $this->request('GET', 'v4_internal_playlists.hls', ['playlist_id' => $playlist_id]),
            'Published playlist HLS without a user token'
        );
        $this->assertNotForbidden(
            $this->request('GET', 'v4_internal_playlists_item.hls', ['playlist_item_id' => $item_id]),
            'Published playlist item HLS without a user token'
        );
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function a_draft_flagged_day_playlist_of_a_published_plan_is_readable(): void
    {
        $plan_id = $this->createPlanThroughApi($this->userAToken, 1);
        $playlist_id = $this->planPlaylistIds($plan_id)[0];
        DB::connection('dbp_users')->table('user_playlists')->where('id', $playlist_id)->update(['draft' => 1]);

        $this->request('GET', 'v4_internal_playlists.show', ['playlist_id' => $playlist_id], [], $this->userBToken)
            ->assertStatus(200)
            ->assertJsonPath('id', $playlist_id);

        // Once the plan itself is a draft, its day playlists are private too.
        DB::connection('dbp_users')->table('plans')->where('id', $plan_id)->update(['draft' => 1]);
        $this->assertNotPublished(
            $this->request('GET', 'v4_internal_playlists.show', ['playlist_id' => $playlist_id], [], $this->userBToken),
            'Day playlist of a draft plan with the token of user B'
        );
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function updating_a_plan_with_a_foreign_day_id_does_not_reorder_the_other_plan(): void
    {
        $plan_a = $this->createPlanThroughApi($this->userAToken, 3);
        $plan_b = $this->createPlanThroughApi($this->userBToken, 2);
        $days_a = $this->planDayIds($plan_a);
        $days_b = $this->planDayIds($plan_b);
        $order_b_before = $this->dayOrder($plan_b);

        $sent = [$days_b[1], $days_a[2], $days_a[0], $days_a[1]];
        $this->request(
            'PUT',
            'v4_internal_plans.update',
            ['plan_id' => $plan_a, 'days' => implode(',', $sent)],
            [],
            $this->userAToken
        )->assertStatus(200);

        $this->assertSame($order_b_before, $this->dayOrder($plan_b));
        $this->assertSame($days_b, $this->planDayIds($plan_b));
        // The owner's days follow the order sent, numbered from 1.
        $this->assertSame([
            $days_a[0] => 2,
            $days_a[1] => 3,
            $days_a[2] => 1,
        ], $this->dayOrder($plan_a));
    }

    /**
     * @group plan_playlist_ownership
     * @test
     */
    public function updating_a_playlist_with_a_foreign_item_id_does_not_reorder_the_other_playlist(): void
    {
        $playlist_a = $this->createPlaylist($this->userAId, false);
        $playlist_b = $this->createPlaylist($this->userBId, false);
        $items_a = [$this->createPlaylistItem($playlist_a, 1), $this->createPlaylistItem($playlist_a, 2)];
        $item_b = $this->createPlaylistItem($playlist_b, 7);

        $this->request(
            'PUT',
            'v4_internal_playlists.update',
            ['playlist_id' => $playlist_a, 'items' => implode(',', [$item_b, $items_a[1], $items_a[0]])],
            [],
            $this->userAToken
        )->assertStatus(200);

        $items = DB::connection('dbp_users')->table('playlist_items');
        $this->assertSame(7, (int) $items->clone()->where('id', $item_b)->value('order_column'));
        $this->assertSame($playlist_b, (int) $items->clone()->where('id', $item_b)->value('playlist_id'));
        $this->assertSame(1, (int) $items->clone()->where('id', $items_a[1])->value('order_column'));
        $this->assertSame(2, (int) $items->clone()->where('id', $items_a[0])->value('order_column'));
    }

    /**
     * Calls the API like a separate production request: route controllers are not reused between calls,
     * so a status code set by one call cannot leak into the next.
     */
    private function request(
        string $method,
        string $route_name,
        array $route_params = [],
        array $data = [],
        ?string $user_token = null
    ): TestResponse {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        return $this->callApi($method, $route_name, $route_params, $data, $user_token);
    }

    private function assertNotPublished(TestResponse $response, string $label): void
    {
        $this->assertSame(403, $response->getStatusCode(), $label . ' must return 403.');
        $response->assertJson([
            'error' => ['message' => self::PLAYLIST_NOT_PUBLISHED_MESSAGE, 'status_code' => 403],
        ]);
    }

    private function assertNotForbidden(TestResponse $response, string $label): void
    {
        $this->assertNotContains($response->getStatusCode(), [401, 403, 404], $label . ' must not be refused.');
    }

    private function createPlanThroughApi(string $user_token, int $days): int
    {
        $response = $this->request('POST', 'v4_internal_plans.store', [], [
            'name' => 'Ownership test plan ' . Str::random(6),
            'days' => $days,
        ], $user_token);
        $response->assertStatus(200);

        $plan_id = (int) $response->json('id');
        $this->assertGreaterThan(0, $plan_id);

        return $plan_id;
    }

    /**
     * @return int[]
     */
    private function planDayIds(int $plan_id): array
    {
        return DB::connection('dbp_users')->table('plan_days')
            ->where('plan_id', $plan_id)
            ->orderBy('id')
            ->pluck('id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();
    }

    /**
     * @return int[]
     */
    private function planPlaylistIds(int $plan_id): array
    {
        return DB::connection('dbp_users')->table('plan_days')
            ->where('plan_id', $plan_id)
            ->orderBy('id')
            ->pluck('playlist_id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();
    }

    /**
     * @param int[] $playlist_ids
     */
    private function countLivePlaylists(array $playlist_ids): int
    {
        return DB::connection('dbp_users')->table('user_playlists')
            ->whereIn('id', $playlist_ids)
            ->whereNull('deleted_at')
            ->count();
    }

    /**
     * @return array<int, int> order_column by plan day id
     */
    private function dayOrder(int $plan_id): array
    {
        return DB::connection('dbp_users')->table('plan_days')
            ->where('plan_id', $plan_id)
            ->orderBy('id')
            ->pluck('order_column', 'id')
            ->map(function ($order) {
                return (int) $order;
            })
            ->all();
    }

    /**
     * The fixture cleanup deletes every playlist of users A and B with its items.
     */
    private function createPlaylist(int $user_id, bool $draft): int
    {
        return (int) DB::connection('dbp_users')->table('user_playlists')->insertGetId([
            'name' => 'Ownership test playlist ' . Str::random(6),
            'featured' => 0,
            'user_id' => $user_id,
            'draft' => $draft ? 1 : 0,
            'external_content' => '',
            'plan_id' => 0,
        ]);
    }

    private function createPlaylistItem(int $playlist_id, int $order = 1): int
    {
        return (int) DB::connection('dbp_users')->table('playlist_items')->insertGetId([
            'playlist_id' => $playlist_id,
            'fileset_id' => 'OWNTEST',
            'book_id' => 'MAT',
            'chapter_start' => 1,
            'chapter_end' => 1,
            'verse_start' => '1',
            'verse_end' => '2',
            'verses' => 2,
            'duration' => 0,
            'order_column' => $order,
        ]);
    }

    private function createBible(int $language_id): void
    {
        $dbp = DB::connection('dbp');
        do {
            $this->bibleId = 'OWP' . Str::upper(Str::random(6));
        } while ($dbp->table('bibles')->where('id', $this->bibleId)->exists());

        $dbp->table('bibles')->insert([
            'id' => $this->bibleId,
            'language_id' => $language_id,
            'priority' => 0,
        ]);
        $this->recordCreatedRow('dbp', 'bibles', $this->bibleId);
    }

    private function unusedId(string $table): int
    {
        return (int) DB::connection('dbp_users')->table($table)->max('id') + 100000;
    }
}
