<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\UserOwnershipFixtures;
use Tests\TestCase;

class UserAnnotationsOwnershipTest extends TestCase
{
    use UserOwnershipFixtures;

    private const FORBIDDEN_MESSAGE = 'This user token does not belong to the requested user.';

    private string $bibleId;
    private string $bookId;
    private int $colorId;

    /** @var array{note: int, bookmark: int, highlight: int} */
    private array $userARows;
    /** @var array{note: int, bookmark: int, highlight: int} */
    private array $userBRows;

    protected function setUp(): void
    {
        parent::setUp();

        $language_id = (int) DB::connection('dbp')->table('languages')->where('iso', 'eng')->value('id');
        if ($language_id === 0) {
            $this->markTestSkipped('Needs the English language row (iso eng) in the dbp database.');
        }

        $this->createUserOwnershipFixtures();
        $this->createBibleAndBook($language_id);

        $this->colorId = (int) DB::connection('dbp_users')->table('user_highlight_colors')->insertGetId([
            'color' => 'ownership_test_' . Str::lower(Str::random(8)),
            'hex' => 'a1b2c3',
            'red' => 161,
            'green' => 178,
            'blue' => 195,
            'opacity' => 1,
        ]);
        $this->recordCreatedRow('dbp_users', 'user_highlight_colors', $this->colorId);

        $this->userARows = $this->createAnnotations($this->userAId, 'note of user A');
        $this->userBRows = $this->createAnnotations($this->userBId, 'note of user B');
    }

    protected function tearDown(): void
    {
        $this->deleteUserOwnershipFixtures();

        parent::tearDown();
    }

    /**
     * @group user_ownership
     * @test
     */
    public function annotation_calls_without_a_user_token_are_unauthorized(): void
    {
        $calls = $this->annotationCalls($this->userAId, $this->userARows);
        foreach ($calls as $label => [$method, $route, $params, $data]) {
            $response = $this->callApi($method, $route, $params, $data);

            $this->assertSame(401, $response->getStatusCode(), $label . ' without a user token must return 401.');
            $response->assertJson(['status_code' => 401]);
        }

        $this->assertAnnotationsUnchanged($this->userAId, $this->userARows, 'note of user A');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function annotation_calls_with_another_users_token_are_forbidden(): void
    {
        $calls = $this->annotationCalls($this->userBId, $this->userBRows);
        foreach ($calls as $label => [$method, $route, $params, $data]) {
            $response = $this->callApi($method, $route, $params, $data, $this->userAToken);

            $this->assertSame(
                403,
                $response->getStatusCode(),
                $label . ' with the token of user A on user B must return 403.'
            );
            $response->assertJson([
                'error' => [
                    'message' => self::FORBIDDEN_MESSAGE,
                    'status_code' => 403,
                ],
            ]);
        }

        $this->assertAnnotationsUnchanged($this->userBId, $this->userBRows, 'note of user B');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_user_id_of_another_user_in_the_request_body_is_forbidden(): void
    {
        $response = $this->callApi(
            'PUT',
            'v4_internal_bookmarks.update',
            ['user_id' => $this->userAId, 'id' => $this->userARows['bookmark']],
            ['user_id' => $this->userBId, 'chapter' => 3],
            $this->userAToken
        );

        $response->assertStatus(403)->assertJson([
            'error' => [
                'message' => self::FORBIDDEN_MESSAGE,
                'status_code' => 403,
            ],
        ]);
        $this->assertDatabaseHas('user_bookmarks', [
            'id' => $this->userARows['bookmark'],
            'user_id' => $this->userAId,
            'chapter' => 1,
        ], 'dbp_users');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_user_manages_own_notes_with_own_token(): void
    {
        $user = ['user_id' => $this->userAId];
        $token = $this->userAToken;

        $this->callApi('GET', 'v4_internal_notes.index', $user, [], $token)
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $this->userARows['note']);

        $this->callApi('GET', 'v4_internal_notes.show', $user + ['id' => $this->userARows['note']], [], $token)
            ->assertStatus(200);

        $this->callApi('POST', 'v4_internal_notes.store', $user, [
            'bible_id' => $this->bibleId,
            'book_id' => $this->bookId,
            'chapter' => 2,
            'verse_start' => 3,
            'notes' => 'new note of user A',
        ], $token)->assertStatus(200);
        $this->assertSame(2, $this->countRowsOfUser('user_notes', $this->userAId));

        $this->callApi('PUT', 'v4_internal_notes.update', $user + ['id' => $this->userARows['note']], [
            'chapter' => 4,
        ], $token)->assertStatus(200);
        $this->assertDatabaseHas('user_notes', ['id' => $this->userARows['note'], 'chapter' => 4], 'dbp_users');

        $id = ['id' => $this->userARows['note']];
        $this->callApi('DELETE', 'v4_internal_notes.destroy', $user + $id, [], $token)
            ->assertStatus(200);
        $this->assertDatabaseMissing('user_notes', ['id' => $this->userARows['note']], 'dbp_users');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_user_manages_own_bookmarks_with_own_token(): void
    {
        $user = ['user_id' => $this->userAId];
        $token = $this->userAToken;

        $this->callApi('GET', 'v4_internal_bookmarks.index', $user, [], $token)
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $this->userARows['bookmark']);

        $this->callApi('POST', 'v4_internal_bookmarks.store', $user, [
            'bible_id' => $this->bibleId,
            'book_id' => $this->bookId,
            'chapter' => 2,
            'verse_start' => 3,
        ], $token)->assertStatus(200);
        $this->assertSame(2, $this->countRowsOfUser('user_bookmarks', $this->userAId));

        $this->callApi('PUT', 'v4_internal_bookmarks.update', $user + ['id' => $this->userARows['bookmark']], [
            'chapter' => 4,
            'verse_start' => 1,
        ], $token)->assertStatus(200);
        $this->assertDatabaseHas('user_bookmarks', ['id' => $this->userARows['bookmark'], 'chapter' => 4], 'dbp_users');

        $id = ['id' => $this->userARows['bookmark']];
        $this->callApi('DELETE', 'v4_internal_bookmarks.destroy', $user + $id, [], $token)
            ->assertStatus(200);
        $this->assertDatabaseMissing('user_bookmarks', ['id' => $this->userARows['bookmark']], 'dbp_users');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_user_manages_own_highlights_with_own_token(): void
    {
        $user = ['user_id' => $this->userAId];
        $token = $this->userAToken;

        $this->callApi('GET', 'v4_internal_highlights.index', $user, [], $token)
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $this->userARows['highlight']);

        $this->callApi('POST', 'v4_internal_highlights.store', $user, [
            'bible_id' => $this->bibleId,
            'book_id' => $this->bookId,
            'chapter' => 2,
            'verse_start' => 3,
            'verse_end' => 4,
            'highlight_start' => 0,
            'highlighted_words' => 5,
            'highlighted_color' => '#a1b2c3',
        ], $token)->assertStatus(200);
        $this->assertSame(2, $this->countRowsOfUser('user_highlights', $this->userAId));

        $this->callApi('PUT', 'v4_internal_highlights.update', $user + ['id' => $this->userARows['highlight']], [
            'chapter' => 4,
            'verse_start' => 1,
        ], $token)->assertStatus(200);
        $this->assertDatabaseHas(
            'user_highlights',
            ['id' => $this->userARows['highlight'], 'chapter' => 4],
            'dbp_users'
        );

        $id = ['id' => $this->userARows['highlight']];
        $this->callApi('DELETE', 'v4_internal_highlights.destroy', $user + $id, [], $token)
            ->assertStatus(200);
        $this->assertDatabaseMissing('user_highlights', ['id' => $this->userARows['highlight']], 'dbp_users');
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_user_downloads_own_annotations_with_own_token(): void
    {
        $this->callApi(
            'GET',
            'v4_users_download_annotations.index',
            ['user_id' => $this->userAId, 'bible_id' => $this->bibleId],
            [],
            $this->userAToken
        )->assertStatus(200);
    }

    /**
     * @group user_ownership
     * @test
     */
    public function a_user_cannot_delete_another_users_highlight_by_its_id(): void
    {
        $response = $this->callApi(
            'DELETE',
            'v4_internal_highlights.destroy',
            ['user_id' => $this->userAId, 'id' => $this->userBRows['highlight']],
            [],
            $this->userAToken
        );

        $response->assertStatus(404);
        $this->assertDatabaseHas('user_highlights', [
            'id' => $this->userBRows['highlight'],
            'user_id' => $this->userBId,
        ], 'dbp_users');
    }

    /**
     * Every annotation call on the given user, keyed by a label for assertion messages.
     *
     * @return array<string, array{0: string, 1: string, 2: array, 3: array}>
     */
    private function annotationCalls(int $user_id, array $rows): array
    {
        $user = ['user_id' => $user_id];
        $highlight = ['id' => $rows['highlight']];
        $new_annotation = [
            'bible_id' => $this->bibleId,
            'book_id' => $this->bookId,
            'chapter' => 5,
            'verse_start' => 1,
            'verse_end' => 2,
            'highlight_start' => 0,
            'highlighted_words' => 2,
            'highlighted_color' => '#a1b2c3',
            'notes' => 'written by another caller',
        ];
        $change = ['chapter' => 5, 'verse_start' => 1, 'notes' => 'changed by another caller'];

        return [
            'notes index' => ['GET', 'v4_internal_notes.index', $user, []],
            'notes show' => ['GET', 'v4_internal_notes.show', $user + ['id' => $rows['note']], []],
            'notes store' => ['POST', 'v4_internal_notes.store', $user, $new_annotation],
            'notes update' => ['PUT', 'v4_internal_notes.update', $user + ['id' => $rows['note']], $change],
            'notes destroy' => ['DELETE', 'v4_internal_notes.destroy', $user + ['id' => $rows['note']], []],
            'bookmarks index' => ['GET', 'v4_internal_bookmarks.index', $user, []],
            'bookmarks store' => ['POST', 'v4_internal_bookmarks.store', $user, $new_annotation],
            'bookmarks update' => ['PUT', 'v4_internal_bookmarks.update', $user + ['id' => $rows['bookmark']], $change],
            'bookmarks destroy' => ['DELETE', 'v4_internal_bookmarks.destroy', $user + ['id' => $rows['bookmark']], []],
            'highlights index' => ['GET', 'v4_internal_highlights.index', $user, []],
            'highlights store' => ['POST', 'v4_internal_highlights.store', $user, $new_annotation],
            'highlights update' => ['PUT', 'v4_internal_highlights.update', $user + $highlight, $change],
            'highlights destroy' => ['DELETE', 'v4_internal_highlights.destroy', $user + $highlight, []],
            'annotations download' => [
                'GET',
                'v4_users_download_annotations.index',
                $user + ['bible_id' => $this->bibleId],
                [],
            ],
        ];
    }

    private function countRowsOfUser(string $table, int $user_id): int
    {
        return DB::connection('dbp_users')->table($table)->where('user_id', $user_id)->count();
    }

    /**
     * The user still has exactly the rows made in setUp, with their original values.
     */
    private function assertAnnotationsUnchanged(int $user_id, array $rows, string $note_text): void
    {
        $users = DB::connection('dbp_users');

        $tables = ['user_notes' => 'note', 'user_bookmarks' => 'bookmark', 'user_highlights' => 'highlight'];
        foreach ($tables as $table => $row) {
            $this->assertSame(
                [$rows[$row]],
                $users->table($table)->where('user_id', $user_id)->pluck('id')->map(fn ($id) => (int) $id)->all(),
                $table . ' of user ' . $user_id . ' must keep exactly its own row.'
            );
            $this->assertSame(1, (int) $users->table($table)->where('id', $rows[$row])->value('chapter'));
        }

        $stored_note = $users->table('user_notes')->where('id', $rows['note'])->value('notes');
        $this->assertSame($note_text, decrypt($stored_note));
    }

    /**
     * @return array{note: int, bookmark: int, highlight: int}
     */
    private function createAnnotations(int $user_id, string $note_text): array
    {
        $users = DB::connection('dbp_users');
        $verse = [
            'user_id' => $user_id,
            'bible_id' => $this->bibleId,
            'book_id' => $this->bookId,
            'chapter' => 1,
            'verse_start' => '1',
            'verse_sequence' => 1,
        ];

        return [
            'note' => (int) $users->table('user_notes')->insertGetId($verse + [
                'v2_id' => 0,
                'verse_end' => '1',
                'notes' => encrypt($note_text),
                'bookmark' => 0,
            ]),
            'bookmark' => (int) $users->table('user_bookmarks')->insertGetId($verse),
            'highlight' => (int) $users->table('user_highlights')->insertGetId($verse + [
                'verse_end' => '1',
                'highlight_start' => 0,
                'highlighted_words' => 2,
                'highlighted_color' => $this->colorId,
            ]),
        ];
    }

    private function createBibleAndBook(int $language_id): void
    {
        $dbp = DB::connection('dbp');

        do {
            $this->bibleId = 'OWN' . Str::upper(Str::random(6));
        } while ($dbp->table('bibles')->where('id', $this->bibleId)->exists());
        $dbp->table('bibles')->insert([
            'id' => $this->bibleId,
            'language_id' => $language_id,
            'priority' => 0,
        ]);
        $this->recordCreatedRow('dbp', 'bibles', $this->bibleId);

        do {
            $this->bookId = 'Z' . Str::upper(Str::random(2));
        } while ($dbp->table('books')->where('id', $this->bookId)->exists());
        $dbp->table('books')->insert([
            'id' => $this->bookId,
            'id_usfx' => 'ZZ',
            'id_osis' => 'OwnTest',
            'book_testament' => 'NT',
            'book_group' => 'Test',
            'name' => 'Ownership test book',
            'notes' => '',
            'description' => '',
        ]);
        $this->recordCreatedRow('dbp', 'books', $this->bookId);

        // The annotation transformers read the book of the Bible.
        $dbp->table('bible_books')->insert([
            'bible_id' => $this->bibleId,
            'book_id' => $this->bookId,
            'name' => 'Ownership test book',
            'name_short' => 'Own',
            'chapters' => '1,2,3,4,5',
        ]);
        $this->recordCreatedRow('dbp', 'bible_books', $this->bibleId, 'bible_id');
    }
}
