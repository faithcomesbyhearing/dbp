<?php

namespace App\Http\Controllers\Playlist;

use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Spatie\Fractalistic\ArraySerializer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use App\Traits\AccessControlAPI;
use App\Http\Controllers\APIController;
use App\Models\Bible\Bible;
use App\Models\Bible\BibleFile;
use App\Models\Bible\BibleFileset;
use App\Models\Bible\BibleFileTimestamp;
use App\Models\Language\Language;
use App\Models\Plan\UserPlan;
use App\Models\Playlist\Playlist;
use App\Models\Playlist\PlaylistFollower;
use App\Models\Playlist\PlaylistItems;
use App\Models\User\Study\Note;
use App\Models\User\Study\Highlight;
use App\Models\User\Study\Bookmark;
use App\Traits\CallsBucketsTrait;
use App\Traits\CheckProjectMembership;
use App\Transformers\PlaylistTransformer;
use App\Transformers\PlaylistItemsTransformer;
use App\Transformers\PlaylistNotesTransformer;
use App\Transformers\PlaylistHighlightsTransformer;
use App\Transformers\PlaylistBookmarksTransformer;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Database\QueryException;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use App\Services\Plans\PlaylistService;
use App\Services\Plans\BiblebrainStreamService;
use App\Services\Bibles\BibleFilesetService;
use App\Exceptions\MySQLErrorCode;

class PlaylistsController extends APIController
{
    use AccessControlAPI;
    use CheckProjectMembership;
    use CallsBucketsTrait;

    protected $items_limit = 1000;
    private $playlist_service;
    private $biblebrain_service;

    public function __construct()
    {
        parent::__construct();
        $this->playlist_service = new PlaylistService();
        $this->biblebrain_service = new BiblebrainStreamService();
    }

    /**
     * Display a listing of the resource.
     *
     * @OA\Get(
     *     path="/playlists",
     *     tags={"Playlists"},
     *     summary="List a user's playlists",
     *     operationId="v4_internal_playlists.index",
     *     @OA\Parameter(
     *          name="featured",
     *          in="query",
     *          @OA\Schema(ref="#/components/schemas/Playlist/properties/featured"),
     *          description="Return featured playlists"
     *     ),
     *     @OA\Parameter(
     *          name="show_details",
     *          in="query",
     *          @OA\Schema(type="boolean"),
     *          description="Give full details of the playlist"
     *     ),
     *     @OA\Parameter(
     *          name="show_text",
     *          in="query",
     *          @OA\Schema(type="boolean"),
     *          description="Enable the full details of the playlist and retrieve the text of the items"
     *     ),
     *     @OA\Parameter(
     *          name="iso",
     *          in="query",
     *          @OA\Schema(ref="#/components/schemas/Language/properties/iso"),
     *          description="The iso code to filter plans by. For a complete list see the `iso` field in the `/languages` route"
     *     ),
     *     security={{"api_token":{}}},
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/page"),
     *     @OA\Parameter(ref="#/components/parameters/sort_by"),
     *     @OA\Parameter(ref="#/components/parameters/sort_dir"),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_playlist_index"))
     *     )
     * )
     *
     * @param $user_id
     *
     * @return mixed
     *
     *
     * @OA\Schema (
     *   type="object",
     *   schema="v4_playlist_index",
     *   description="The v4 playlist index response.",
     *   title="User playlists",
     *   allOf={
     *      @OA\Schema(ref="#/components/schemas/pagination"),
     *   },
     *   @OA\Property(
     *      property="data",
     *      type="array",
     *      @OA\Items(ref="#/components/schemas/v4_playlist")
     *   )
     * )
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // Validate Project / User Connection
        if (!empty($user) && !$this->compareProjects($user->id, $this->key)) {
            return $this
                ->setStatusCode(Response::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $sort_by    = checkParam('sort_by') ?? 'name';
        $sort_dir   = checkParam('sort_dir') ?? 'asc';
        $iso = checkParam('iso');

        $featured = checkBoolean('featured') || empty($user);
        $limit    = (int) (checkParam('limit') ?? 25);

        $show_details = checkBoolean('show_details');
        $show_text = checkBoolean('show_text');
        if ($show_text) {
            $show_details = $show_text;
        }

        $language_id = null;
        if ($iso !== null) {
            $language_id = cacheRemember('v4_language_id_from_iso', [$iso], now()->addDay(), function () use ($iso) {
                return optional(Language::where('iso', $iso)->select('id')->first())->id;
            });
        }
        
        if ($featured) {
            $cache_params = [$show_details, $featured, $sort_by, $sort_dir, $limit, $show_text, $language_id];
            $playlists = cacheRemember(
                'v4_playlist_index',
                $cache_params,
                now()->addDay(),
                function () use (
                    $show_details,
                    $user,
                    $featured,
                    $sort_by,
                    $sort_dir,
                    $limit,
                    $show_text,
                    $language_id
                ) {
                    return $this->getPlaylists(
                        $show_details,
                        $user,
                        $featured,
                        $sort_by,
                        $sort_dir,
                        $limit,
                        $show_text,
                        $language_id
                    );
                }
            );
            return $this->reply(fractal(
                $playlists->getCollection(),
                new PlaylistTransformer(
                    [
                        'user' => $user,
                        'v' => $this->v,
                        'key' => $this->key,
                    ]
                )
            )->paginateWith(new IlluminatePaginatorAdapter($playlists)));
        }

        $playlists = $this->getPlaylists(
            $show_details,
            $user,
            $featured,
            $sort_by,
            $sort_dir,
            $limit,
            $show_text,
            $language_id
        );

        return $this->reply(fractal(
            $playlists->getCollection(),
            new PlaylistTransformer(
                [
                    'user' => $user,
                    'v' => $this->v,
                    'key' => $this->key,
                ]
            )
        )->paginateWith(new IlluminatePaginatorAdapter($playlists)));
    }

    private function getPlaylists(
        $show_details,
        $user,
        $featured,
        $sort_by,
        $sort_dir,
        $limit,
        $show_text,
        $language_id
    ) {
        $has_user = !empty($user);
        $user_id = $has_user ? $user->id : null;
        $featured = $featured || !$has_user;

        $select = ['user_playlists.*'];

        $following_playlists = [];
        if ($has_user) {
            $following_playlists = PlaylistFollower::where('user_id', $user_id)->pluck('playlist_id', 'playlist_id');
        }

        $playlist_ids = Playlist::getFeaturedListIds($featured, $limit, $user_id, $language_id, $following_playlists);
        $unique_filesets = PlaylistItems::getUniqueFilesetsByPlaylistIds($playlist_ids);
        $valid_filesets = BibleFilesetService::getValidFilesets($unique_filesets);

        $playlists = Playlist::with('user')
            ->when($show_details, function ($query) use ($user, $valid_filesets) {
                $query->with(['items' => function ($qitems) use ($user, $valid_filesets) {
                    if (!empty($user)) {
                        $qitems->withPlaylistItemCompleted($user->id);
                    }
                    $qitems->with(['fileset' => function ($qfileset) {
                        $qfileset->with(['bible' => function ($qbible) {
                            $qbible->with(['translations', 'books.book']);
                        }]);
                    }])->whereIn('fileset_id', $valid_filesets);
                }]);
            })
            ->unless($show_details, function ($query) use ($user, $valid_filesets) {
                $query->with(['items' => function ($qitems) use ($user, $valid_filesets) {
                    if (!empty($user)) {
                        $qitems->withPlaylistItemCompleted($user->id);
                    }
                    $qitems
                        ->with('fileset')
                        ->whereIn('fileset_id', $valid_filesets);
                }]);
            })
            ->select($select)
            ->withFeaturedListIds($featured, $user_id, $language_id, $following_playlists)
            ->orderBy($sort_by, $sort_dir)->paginate($limit);

        $playlist_ids = [];

        foreach ($playlists->getCollection() as $playlist) {
            if ($show_text && isset($playlist->items)) {
                foreach ($playlist->items as $item) {
                    $item->verse_text = $item->getVerseText();
                }
            }

            $playlist->following = $following_playlists[$playlist->id] ?? false;
            $playlist_ids[] = $playlist->id;
        }

        if (!empty($playlist_ids)) {
            $duration_by_playlist = $this->playlist_service->getDurationByIds($playlist_ids);

            foreach ($playlists->getCollection() as $playlist) {
                if (isset($duration_by_playlist[$playlist->id])) {
                    $playlist->total_duration = $duration_by_playlist[$playlist->id]->duration;
                }
            }
        }

        return $playlists;
    }

    /**
     * Store a newly created playlist in storage.
     *
     *  @OA\Post(
     *     path="/playlists",
     *     tags={"Playlists"},
     *     summary="Crete a playlist",
     *     operationId="v4_internal_playlists.store",
     *     security={{"api_token":{}}},
     *     @OA\RequestBody(required=true, description="Fields for User Playlist Creation", @OA\MediaType(mediaType="application/json",
     *          @OA\Schema(
     *              @OA\Property(property="name",                  ref="#/components/schemas/Playlist/properties/name"),
     *              @OA\Property(property="draft",                 ref="#/components/schemas/Playlist/properties/draft"),
     *              @OA\Property(property="external_content",      ref="#/components/schemas/Playlist/properties/external_content"),
     *              @OA\Property(property="items",                 ref="#/components/schemas/v4_playlist_items")
     *          )
     *     )),
     *     @OA\Response(response=200, ref="#/components/responses/playlist")
     * )
     *
     * @return \Illuminate\Http\Response|array
     */
    public function store(Request $request)
    {
        // Validate Project / User Connection
        $user = $request->user();
        $user_is_member = $this->compareProjects($user->id, $this->key);

        if (!$user_is_member) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $name = checkParam('name', true);
        $items = checkParam('items');
        $draft = checkBoolean('draft');
        $external_content = checkParam('external_content');

        $playlist_data = [
            'user_id'           => $user->id,
            'name'              => $name,
            'featured'          => false,
            'draft'             => (bool) $draft
        ];

        if ($external_content) {
            $playlist_data['external_content'] = $external_content;
        }

        $playlist = Playlist::create($playlist_data);

        if ($items) {
            $this->createNewPlaylistItems($playlist, $items);
        }

        return $this->show($request, $playlist->id);
    }

    private function createNewPlaylistItems($playlist, $playlist_items)
    {
        $new_items_size = sizeof($playlist_items);

        if ($new_items_size > $this->items_limit) {
            $allowed_size = $this->items_limit;
            $playlist_items = array_slice($playlist_items, 0, $allowed_size);
        }

        $playlist_items_object = [];

        foreach ($playlist_items as $playlist_item) {
            $playlist_items_object[] = (object) $playlist_item;
        }

        return $this->playlist_service->createPlaylistItems($playlist->id, $playlist_items_object);
    }

    /**
     *
     * @OA\Get(
     *     path="/playlists/{playlist_id}/text",
     *     tags={"Playlists"},
     *     summary="A user's playlist text",
     *     operationId="v4_internal_playlists.show_text",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(
     *          name="playlist_id",
     *          in="path",
     *          required=true,
     *          @OA\Schema(ref="#/components/schemas/Playlist/properties/id"),
     *          description="The playlist id"
     *     ),
     *     @OA\Response(response=200, ref="#/components/responses/playlist")
     * )
     *
     * @param $playlist_id
     *
     * @return mixed
     *
     *
     */
    public function showText(Request $request, $playlist_id)
    {
        $user = $request->user();

        // Validate Project / User Connection
        if (!empty($user) && !$this->compareProjects($user->id, $this->key)) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $playlist = $this->getPlaylist($user, $playlist_id);

        if (!$playlist || (isset($playlist->original) && $playlist->original['error'])) {
            return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Playlist Not Found');
        }

        if (!$playlist->isVisibleTo(!empty($user) ? (int) $user->id : null)) {
            return $this->notPublishedPlaylistError();
        }

        if (isset($playlist->items)) {
            foreach ($playlist->items as $item) {
                $item->verse_text = $item->getVerseText();
            }
        }

        return $this->reply($playlist->items->pluck('verse_text', 'id'));
    }
    /**
     *
     * @OA\Get(
     *     path="/playlists/{playlist_id}",
     *     tags={"Playlists"},
     *     summary="A user's playlist",
     *     operationId="v4_internal_playlists.show",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(
     *          name="playlist_id",
     *          in="path",
     *          required=true,
     *          @OA\Schema(ref="#/components/schemas/Playlist/properties/id"),
     *          description="The playlist id"
     *     ),
     *     @OA\Parameter(
     *          name="show_text",
     *          in="query",
     *          @OA\Schema(type="boolean"),
     *          description="Enable the full details of the playlist and retrieve the text of the items"
     *     ),
     *     @OA\Response(response=200, ref="#/components/responses/playlist")
     * )
     *
     * @param $playlist_id
     *
     * @return mixed
     *
     *
     */
    public function show(Request $request, $playlist_id)
    {
        $user = $request->user();
        $show_text = checkBoolean('show_text');

        // Validate Project / User Connection
        if (!empty($user) && !$this->compareProjects($user->id, $this->key)) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $user_id = $user ? $user->id : 0;
        $playlist = Playlist::withUserAndItemsById($playlist_id, $user_id)->first();

        if (!$playlist || (isset($playlist->original) && $playlist->original['error'])) {
            return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Playlist Not Found');
        }

        if (!$playlist->isVisibleTo((int) $user_id)) {
            return $this->notPublishedPlaylistError();
        }

        if ($show_text && isset($playlist->items)) {
            $playlist_text_filesets = $this->getPlaylistTextFilesets((int) $playlist_id);

            foreach ($playlist->items as $item) {
                $item->verse_text = $item->getVerseText($playlist_text_filesets);
                $item->item_timestamps = $item->getTimestamps();
            }
        }

        $playlist->total_duration = $playlist->items->sum('duration');

        return $this->reply(fractal(
            $playlist,
            new PlaylistTransformer(
                [
                    'user' => $user,
                    'v' => $this->v,
                    'key' => $this->key
                ]
            ),
            new ArraySerializer()
        ));
    }

    /**
     * Update the specified playlist.
     *
     *  @OA\Put(
     *     path="/playlists/{playlist_id}",
     *     tags={"Playlists"},
     *     summary="Update a playlist",
     *     operationId="v4_playlist.update",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="playlist_id", in="path", required=true, @OA\Schema(ref="#/components/schemas/Playlist/properties/id")),
     *     @OA\Parameter(name="items", in="query", @OA\Schema(type="string"), description="Comma-separated ids of the playlist items to be sorted or deleted"),
     *     @OA\Parameter(name="delete_items", in="query",@OA\Schema(type="boolean"), description="Will delete all items"),
     *     @OA\RequestBody(required=true, @OA\MediaType(mediaType="application/json",
     *          @OA\Schema(
     *              @OA\Property(property="name", ref="#/components/schemas/Playlist/properties/name"),
     *              @OA\Property(property="external_content", type="string")
     *          )
     *     )),
     *     @OA\Response(response=200, ref="#/components/responses/playlist")
     * )
     *
     * @param  int $playlist_id
     *
     * @return array|\Illuminate\Http\Response
     */
    public function update(Request $request, $playlist_id)
    {
        // Validate Project / User Connection
        $user = $request->user();
        $user_is_member = $this->compareProjects($user->id, $this->key);

        if (!$user_is_member) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $playlist = Playlist::with('items')
            ->with('user')
            ->where('user_id', $user->id)
            ->where('id', $playlist_id)->first();

        if (!$playlist) {
            return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Playlist Not Found');
        }

        $update_values = [];

        $name = checkParam('name');
        if ($name) {
            $update_values['name'] = $name;
        }

        $external_content = checkParam('external_content');
        if ($external_content) {
            $update_values['external_content'] = $external_content;
        }

        $playlist->update($update_values);

        $items = checkParam('items');
        $delete_items = checkBoolean('delete_items');

        if ($items || $delete_items) {
            $items_ids = [];
            if (!$delete_items) {
                $items_ids = explode(',', $items);
                // Only this playlist's items are reordered, in the order sent; ids of other playlists' items are ignored.
                $own_items_ids = PlaylistItems::where('playlist_id', $playlist->id)->whereIn('id', $items_ids)
                    ->pluck('id')->all();
                PlaylistItems::setNewOrder(array_values(array_intersect(array_map('trim', $items_ids), $own_items_ids)));
            }
            $deleted_items = PlaylistItems::whereNotIn('id', $items_ids)->where('playlist_id', $playlist->id);
            $deleted_items->delete();
        }

        $playlist = $this->getPlaylist($user, $playlist_id);
        $playlist->total_duration = $playlist->items->sum('duration');

        return $this->reply(fractal(
            $playlist,
            new PlaylistTransformer(
                [
                    'user' => $user,
                    'v' => $this->v,
                    'key' => $this->key
                ]
            ),
            new ArraySerializer()
        ));
    }

    /**
     * Remove the specified playlist.
     *
     *  @OA\Delete(
     *     path="/playlists/{playlist_id}",
     *     tags={"Playlists"},
     *     summary="Delete a playlist",
     *     operationId="v4_internal_playlists.destroy",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="playlist_id", in="path", required=true, @OA\Schema(ref="#/components/schemas/Playlist/properties/id")),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(type="string"))
     *     )
     * )
     *
     * @param  int $playlist_id
     *
     * @return array|\Illuminate\Http\Response
     */
    public function destroy(Request $request, $playlist_id)
    {
        // Validate Project / User Connection
        $user = $request->user();
        $user_is_member = $this->compareProjects($user->id, $this->key);

        if (!$user_is_member) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $playlist = Playlist::where('user_id', $user->id)->where('id', $playlist_id)->first();

        if (!$playlist) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)
                ->replyWithError('Playlist Not Found');
        }

        $playlist->delete();

        return $this->reply('Playlist Deleted');
    }

    /**
     * Follow the specified playlist.
     *
     *  @OA\Post(
     *     path="/playlists/{playlist_id}/follow",
     *     tags={"Playlists"},
     *     summary="Follow a playlist",
     *     operationId="v4_internal_playlists.start",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="playlist_id", in="path", required=true, @OA\Schema(ref="#/components/schemas/Playlist/properties/id")),
     *     @OA\Parameter(name="follow", in="query", @OA\Schema(type="boolean")),
     *     @OA\Response(response=200, ref="#/components/responses/playlist")
     * )
     *
     * @param  int $playlist_id
     *
     * @return array|\Illuminate\Http\Response
     */
    public function follow(Request $request, $playlist_id)
    {
        // Validate Project / User Connection
        $user = $request->user();
        $user_is_member = $this->compareProjects($user->id, $this->key);

        if (!$user_is_member) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $playlist = Playlist::where('id', $playlist_id)->first();

        if (!$playlist) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)
                ->replyWithError('Playlist Not Found');
        }

        $follow = checkBoolean('follow');

        // A draft is not followed and its items are not shown to anyone but its owner.
        // A follower can still stop following a playlist that went back to draft.
        if (!$playlist->isVisibleTo((int) $user->id)) {
            if (!$follow) {
                PlaylistFollower::where('playlist_id', $playlist->id)->where('user_id', $user->id)->delete();
            }
            return $this->notPublishedPlaylistError();
        }

        if ($follow) {
            $follower = PlaylistFollower::firstOrNew([
                'user_id'     => $user->id,
                'playlist_id' => $playlist->id
            ]);
            $follower->save();
        } else {
            $follower = PlaylistFollower::where('playlist_id', $playlist->id)
                ->where('user_id', $user->id);
            $follower->delete();
        }

        $playlist = $this->getPlaylist($user, $playlist_id);

        $playlist->total_duration = $playlist->items->sum('duration');

        return $this->reply(fractal(
            $playlist,
            new PlaylistTransformer(
                [
                    'user' => $user,
                    'v' => $this->v,
                    'key' => $this->key
                ]
            ),
            new ArraySerializer()
        ));
    }

    /**
     * Store a newly created playlist item.
     *
     *  @OA\Post(
     *     path="/playlists/{playlist_id}/item",
     *     tags={"Playlists"},
     *     summary="Crete a playlist item",
     *     operationId="v4_internal_playlists_items.store",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="playlist_id", in="path", required=true, @OA\Schema(ref="#/components/schemas/Playlist/properties/id")),
     *     @OA\RequestBody(ref="#/components/requestBodies/PlaylistItems"),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_playlist_items"))
     *     )
     * )
     *
     * @OA\RequestBody(
     *     request="PlaylistItems",
     *     required=true,
     *     description="Fields for Playlist item creation",
     *     @OA\JsonContent(
     *         type="array",
     *         @OA\Items(
     *              @OA\Property(property="fileset_id", ref="#/components/schemas/PlaylistItems/properties/fileset_id"),
     *              @OA\Property(property="book_id", ref="#/components/schemas/PlaylistItems/properties/book_id"),
     *              @OA\Property(property="chapter_start", ref="#/components/schemas/PlaylistItems/properties/chapter_start"),
     *              @OA\Property(property="chapter_end", ref="#/components/schemas/PlaylistItems/properties/chapter_end"),
     *              @OA\Property(property="verse_start", ref="#/components/schemas/PlaylistItems/properties/verse_start"),
     *              @OA\Property(property="verse_end", ref="#/components/schemas/PlaylistItems/properties/verse_end")
     *         )
     *     )
     * )
     *
     * @OA\Schema (
     *   type="array",
     *   schema="v4_playlist_items",
     *   title="User created playlist items",
     *   description="The v4 playlist items creation response.",
     *   @OA\Items(ref="#/components/schemas/PlaylistItemDetail")
     * )
     * @return mixed
     */
    public function storeItem(Request $request, $playlist_id)
    {
        $user = $request->user();
        $user_is_member = $this->compareProjects($user->id, $this->key);

        if (!$user_is_member) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $playlist = Playlist::with('items')
            ->with('user')
            ->where('user_id', $user->id)
            ->where('id', $playlist_id)->first();

        if (!$playlist) {
            return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Playlist Not Found');
        }

        $playlist_items = json_decode($request->getContent());
        $single_item = checkParam('fileset_id');

        if (!$single_item && !is_array($playlist_items)) {
            return $this->setStatusCode(SymfonyResponse::HTTP_BAD_REQUEST)->replyWithError("fileset_id is required");
        }

        if ($single_item && !is_array($playlist_items)) {
            $playlist_items = [$playlist_items];
        }

        $created_playlist_items = !empty($playlist_items)
            ? $this->createPlaylistItems($playlist, $playlist_items)
            : [];

        $final_response = fractal(
            $created_playlist_items,
            new PlaylistItemsTransformer(),
            new ArraySerializer()
        );

        if ($single_item) {
            $final_response_array = $final_response->toArray();

            if (!empty($final_response_array)) {
                return $final_response_array[0];
            }
        }

        return $final_response;
    }

    private function createPlaylistItems($playlist, $playlist_items)
    {
        $current_items_size = sizeof($playlist->items);
        $new_items_size = sizeof($playlist_items);

        if ($current_items_size + $new_items_size > $this->items_limit) {
            $allowed_size = $this->items_limit - $current_items_size;
            $playlist_items = array_slice($playlist_items, 0, $allowed_size);
        }

        return $this->playlist_service->createPlaylistItems($playlist->id, $playlist_items);
    }

    /**
     * Complete a playlist item.
     *
     *  @OA\Post(
     *     path="/playlists/item/{item_id}/complete",
     *     tags={"Playlists"},
     *     summary="Complete a playlist item",
     *     operationId="v4_internal_playlists_items.complete",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="item_id", in="path", required=true, @OA\Schema(ref="#/components/schemas/PlaylistItems/properties/id")),
     *     @OA\Parameter(name="complete", in="query", @OA\Schema(type="boolean")),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_complete_playlist_item"))
     *     )
     * )
     *
     * @OA\Schema (
     *   schema="v4_complete_playlist_item",
     *   description="The v4 plan day complete response",
     *   @OA\Property(property="message", type="string"),
     *   @OA\Property(property="percentage_completed", ref="#/components/schemas/UserPlan/properties/percentage_completed")
     * )
     * @return mixed
     */
    public function completeItem(Request $request, $item_id)
    {
        $complete = checkParam('complete') ?? true;

        return DB::transaction(function () use ($request, $item_id, $complete) {
            // Validate Project / User Connection
            $user = $request->user();
            $user_is_member = $this->compareProjects($user->id, $this->key);

            if (!$user_is_member) {
                return $this
                    ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                    ->replyWithError(trans('api.projects_users_not_connected'));
            }

            $playlist_item = PlaylistItems::where('id', $item_id)->first();

            if (!$playlist_item) {
                return $this
                    ->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)
                    ->replyWithError('Playlist Item Not Found');
            }

            $user_plan = UserPlan::getByPlaylistIdAndUserId($playlist_item->playlist_id, $user->id);

            if (!$user_plan) {
                return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('User Plan Not Found');
            }

            $result = null;

            try {
                $complete = $complete && $complete !== 'false';

                if ($complete) {
                    $playlist_item->complete();
                } else {
                    $playlist_item->unComplete();
                }
            } catch(QueryException $e) {
                // Catch only the error code for a duplicate entry
                if ($e->getCode() == MySQLErrorCode::DUPLICATE_ENTRY) {
                    Log::info("Exception to complete Playlist Item [user: {$user->id} item id: {$item_id}]");
                }  else {
                    throw $e;
                }
            }

            $result = $complete ? 'completed' : 'not completed';

            $user_plan->calculatePercentageCompleted()->save();

            return $this->reply([
                'percentage_completed' => (int) $user_plan->percentage_completed,
                'message' => 'Playlist Item ' . $result
            ]);
        });
    }

    /**
     *
     * @OA\Get(
     *     path="/playlists/{playlist_id}/translate",
     *     tags={"Playlists"},
     *     summary="Translate a user's playlist",
     *     operationId="v4_internal_playlists.translate",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(
     *          name="playlist_id",
     *          in="path",
     *          required=true,
     *          @OA\Schema(ref="#/components/schemas/Playlist/properties/id"),
     *          description="The playlist id"
     *     ),
     *     @OA\Parameter(
     *          name="bible_id",
     *          in="query",
     *          required=true,
     *          @OA\Schema(ref="#/components/schemas/Bible/properties/id"),
     *          description="The id of the bible that will be used to translate the playlist"
     *     ),
     *     @OA\Parameter(
     *          name="show_details",
     *          in="query",
     *          @OA\Schema(type="boolean"),
     *          description="Give full details of the playlist"
     *     ),
     *     @OA\Response(response=200, ref="#/components/responses/playlist")
     * )
     *
     * @param $playlist_id
     *
     * @return mixed
     *
     *
     */
    public function translate(Request $request, $playlist_id, $user = false, $compare_projects = true, $plan_id = 0)
    {
        $user = $user ? $user : $request->user();

        // Validate Project / User Connection
        if ($compare_projects && !empty($user) && !$this->compareProjects($user->id, $this->key)) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $show_details = checkBoolean('show_details');
        $bible_id = checkParam('bible_id', true);
        $bible = cacheRemember('bible_translate', [$bible_id], now()->addDay(), function () use ($bible_id) {
            return Bible::whereId($bible_id)->first();
        });

        if (!$bible) {
            return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Bible Not Found');
        }

        $playlist = Playlist::findOne((int) $playlist_id);

        if (!$playlist || (isset($playlist->original) && $playlist->original['error'])) {
            return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Playlist Not Found');
        }

        if (!$playlist->isVisibleTo(!empty($user) ? (int) $user->id : null)) {
            return $this->notPublishedPlaylistError();
        }

        $playlist = $this->playlist_service->translate($playlist_id, $bible, $user->id);

        if ($show_details && isset($playlist->items)) {
            foreach ($playlist->items as $item) {
                $item->verse_text = $item->getVerseText([]);
                $item->item_timestamps = $item->getTimestamps();
            }
        }

        return $this->reply(fractal(
            $playlist,
            new PlaylistTransformer(
                [
                    'user' => $user,
                    'v' => $this->v,
                    'key' => $this->key
                ]
            ),
            new ArraySerializer()
        ));
    }

    /**
     *  @OA\Post(
     *     path="/playlists/{playlist_id}/draft",
     *     tags={"Playlists"},
     *     summary="Change draft status in a playlist.",
     *     operationId="v4_internal_playlists.draft",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="playlist_id", in="path", required=true, @OA\Schema(ref="#/components/schemas/Playlist/properties/id")),
     *     @OA\Parameter(name="draft", in="query", @OA\Schema(type="boolean")),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(type="string"))
     *     )
     * )
     */
    public function draft(Request $request, $playlist_id)
    {
        // Validate Project / User Connection
        $user = $request->user();
        $user_is_member = $this->compareProjects($user->id, $this->key);

        if (!$user_is_member) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $playlist = Playlist::where('user_id', $user->id)->where('id', $playlist_id)->first();

        if (!$playlist) {
            return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Playlist Not Found');
        }

        $draft = checkBoolean('draft');
        $playlist->draft = $draft;

        $playlist->save();

        return $this->reply('Playlist draft status changed');
    }

    public function getFileset($filesets, $type, $size)
    {
        return $this->playlist_service->getFileset($filesets, $type, $size);
    }

    /**
     *  @OA\Post(
     *     path="/playlists/{fileset_id}-{book_id}-{chapter}-{verse_start}-{verse_end}/item-hls",
     *     path="/playlists/{playlist_item_id}/item-hls",
     *     tags={"Playlists"},
     *     summary="Get item hls.",
     *     operationId="v4_internal_playlists_item.hls",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="fileset_id", in="path", required=true, @OA\Schema(ref="#/components/schemas/BibleFileset/properties/id")),
     *     @OA\Parameter(name="book_id", in="path", @OA\Schema(ref="#/components/schemas/Book/properties/id")),
     *     @OA\Parameter(name="chapter", in="path", @OA\Schema(ref="#/components/schemas/BibleFile/properties/chapter_start")),
     *     @OA\Parameter(name="verse_start", in="path", @OA\Schema(ref="#/components/schemas/BibleFile/properties/verse_start")),
     *     @OA\Parameter(name="verse_end", in="path", @OA\Schema(ref="#/components/schemas/BibleFile/properties/verse_end")),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(type="string"))
     *     )
     * )
     */
    public function itemHls(
        Response $response,
        $playlist_item_id,
        $book_id = null,
        $chapter = null,
        $verse_start = null,
        $verse_end = null
    ) {
        $download = checkBoolean('download');

        $playlist_item = $this->getPlaylistItemFromLocation(
            $playlist_item_id,
            $book_id,
            $chapter,
            $verse_start,
            $verse_end
        );
        if (!$playlist_item) {
            return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Playlist Item Not Found');
        }

        // An item of a user's playlist (not the fileset-location form, which is public Bible content) is served
        // only when its playlist is visible to the caller.
        if (!$book_id) {
            $playlist = Playlist::findOne((int) $playlist_item->playlist_id);
            if (!$playlist) {
                return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Playlist Item Not Found');
            }
            if (!$playlist->isVisibleTo($this->tokenUserId())) {
                return $this->notPublishedPlaylistError();
            }
        }

        try {
            $hls_playlist = $this->getHlsPlaylist([$playlist_item], $download);
        } catch (\Exception $e) {
            \Log::channel('errorlog')->error("Exception getting HLS playlist for item {$playlist_item->id}: " . $e->getMessage());
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_INTERNAL_SERVER_ERROR)
                ->replyWithError('Error generating HLS playlist');
        }

        if ($download) {
            return $this->reply(
                ['hls' => $hls_playlist['file_content'], 'signed_files' => $hls_playlist['signed_files']]
            );
        }

        return response($hls_playlist['file_content'], SymfonyResponse::HTTP_OK, [
            'Content-Disposition' => 'attachment; filename="item_' . $playlist_item->id . '.m3u8"',
            'Content-Type'        => 'application/x-mpegURL'
        ]);
    }

    private function getPlaylistItemFromLocation($playlist_item_id, $book_id, $chapter, $verse_start, $verse_end)
    {
        if (!$book_id) {
            return PlaylistItems::whereId($playlist_item_id)->first();
        }

        $fileset_id = $playlist_item_id;

        $fileset = cacheRemember('fileset', [$fileset_id], now()->addHours(12), function () use ($fileset_id) {
            return BibleFileset::whereId($fileset_id)->first();
        });

        $playlist_item = [
            'id' => implode('-', [$fileset_id, $book_id, $chapter, $verse_start, $verse_end]),
            'fileset' => $fileset,
            'book_id' => $book_id,
            'chapter_start' => $chapter,
            'chapter_end' => $chapter,
            'verse_start' => strtolower($verse_start) === 'null' ? null : $verse_start,
            'verse_end' => strtolower($verse_end) === 'null' ? null : $verse_end,
        ];

        return (object) $playlist_item;
    }

    /**
     * @OA\Get(
     *     path="/playlists/{playlist_id}/hls",
     *     tags={"Playlists"},
     *     summary="Get HLS playlist",
     *     operationId="v4_internal_playlists.hls",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(name="playlist_id", in="path", required=true, @OA\Schema(ref="#/components/schemas/Playlist/properties/id")),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json", @OA\Schema(type="string"))
     *     )
     * )
     */
    public function hls($playlist_id)
    {
        $download = checkBoolean('download');
        $playlist = Playlist::with(['items' => function ($query) {
            $query->with('fileset');
        }])->find($playlist_id);
        if (!$playlist) {
            return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Playlist Not Found');
        }

        if (!$playlist->isVisibleTo($this->tokenUserId())) {
            return $this->notPublishedPlaylistError();
        }

        try {
            if ($this->biblebrain_service->isEnabled()) {
                $hls_playlist = $this->biblebrain_service->getHlsPlaylist($playlist->items, $download);
            } else {
                $hls_playlist = $this->getHlsPlaylist($playlist->items, $download);
            }
        } catch (\Exception $e) {
            \Log::channel('errorlog')->error("Exception getting HLS playlist for playlist {$playlist_id}: " . $e->getMessage());
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_INTERNAL_SERVER_ERROR)
                ->replyWithError('Error generating HLS playlist');
        }

        if ($download) {
            return $this->reply([
                'hls' => $hls_playlist['file_content'],
                'signed_files' => $hls_playlist['signed_files']
            ]);
        }

        return response($hls_playlist['file_content'], SymfonyResponse::HTTP_OK, [
            'Content-Disposition' => 'attachment; filename="' . $playlist_id . '.m3u8"',
            'Content-Type'        => 'application/x-mpegURL'
        ]);
    }

    private function processHLSAudio($bible_files, $signed_files, $transaction_id, $item, $download)
    {
        $durations = [];
        $hls_items = '';
        foreach ($bible_files as $bible_file) {
            if (isset($bible_file->streamBandwidth) && isset($bible_file->fileset)) {
                $currentBandwidth = $bible_file->streamBandwidth->first();
                $transportStream = $currentBandwidth->transportStreamBytes &&
                    sizeof($currentBandwidth->transportStreamBytes) > 0
                    ? $currentBandwidth->transportStreamBytes
                    : $currentBandwidth->transportStreamTS;
    
                // Fix verse audio stream starting from different initial verses causing audio missmatch
                if (isset($item->verse_end) && isset($item->verse_start)) {
                    if (isset($transportStream[0]->timestamp)) {
                        $timestamps_count = BibleFileTimestamp::where(
                            'bible_file_id',
                            $transportStream[0]->timestamp->bible_file_id
                        )->count();
                        if ($timestamps_count === $transportStream->count() &&
                            (int) $transportStream[0]->timestamp->verse_start !== 0
                        ) {
                            $transportStream->prepend((object)[]);
                        }
                    }

                    if ($this->hasTransportStreamVerseRange($transportStream)) {
                        $transportStream = $this->fillVerseRangeOnTransportStream($transportStream);
                    }

                    $transportStream = PlaylistItems::processVersesOnTransportStream(
                        $item->chapter_start,
                        $item->chapter_end,
                        (int) $item->verse_start,
                        (int) $item->verse_end,
                        $transportStream,
                        $bible_file
                    );
                }
    
                $fileset = $bible_file->fileset;
                $hls_file_path_map = [];

                foreach ($transportStream as $stream) {
                    // Start building the HLS item stream
                    $hls_items_stream = "\n#EXTINF:$stream->runtime,$item->id";

                    if (isset($stream->timestamp)) {
                        $hls_items_stream .= "\n#EXT-X-BYTERANGE:$stream->bytes@$stream->offset";
                        $fileset = $stream->timestamp->bibleFile->fileset;
                        $stream->file_name = $stream->timestamp->bibleFile->file_name;
                    }
                    // Get the bible path from the first bible in the collection
                    $bible_path = $fileset->bible->first()->id;

                    // Construct the file path
                    $file_path = "audio/$bible_path/{$fileset->id}/{$stream->file_name}";

                    // Check if the file path has already been signed
                    if (!isset($signed_files[$file_path])) {
                        $signed_files[$file_path] = $this->signedUrl($file_path, $fileset->asset_id, $transaction_id);
                    }
                    $hls_file_path = $download ? $file_path : $signed_files[$file_path];

                    // Generate a unique key to check for duplicate streams
                    $key = json_encode([
                        'stream_id' => $stream->id,
                        'runtime' => $stream->runtime,
                        'item_id' => $item->id,
                        'bytes' => $stream->bytes,
                        'offset' => $stream->offset,
                        'file_path' => $file_path,
                        'asset_id' => $fileset->asset_id,
                        'transaction_id' => $transaction_id
                    ]);

                    if (!isset($hls_file_path_map[$key])) {
                        $hls_items_stream .= "\n" . $hls_file_path;
                        $hls_items .= $hls_items_stream;
                        $durations[] = $stream->runtime;
                        $hls_file_path_map[$key] = true;
                    }
                }
            }
        }

        return (object) ['hls_items' => $hls_items, 'signed_files' => $signed_files, 'durations' => $durations];
    }

    private function processMp3Audio($bible_files, $signed_files, $transaction_id, $download, $item)
    {
        $durations = [];
        $hls_items = '';
        foreach ($bible_files as $bible_file) {
            if ($bible_file) {
                $default_duration = $bible_file->duration ?? 180;
                $durations[] = $default_duration;
                if (isset($item->id)) {
                    $hls_items .= "\n#EXTINF:$default_duration," . $item->id;
                }
    
                if (isset($bible_file->fileset)) {
                    $bible_data = $bible_file->fileset->bible->first();
    
                    if ($bible_data) {
                        $bible_path = $bible_data->id;
                        $file_path = 'audio/' . $bible_path . '/' . $bible_file->fileset->id . '/' . $bible_file->file_name;
                        $hls_items .= "\n";
                    }
                  
                    if (!isset($signed_files[$file_path])) {
                        $signed_files[$file_path] = $this->signedUrl($file_path, $bible_file->fileset->asset_id, $transaction_id);
                    }
                }
                $hls_file_path = $download ? $file_path : $signed_files[$file_path];
                $hls_items .= "\n" . $hls_file_path;
            }
        }

        return (object) ['hls_items' => $hls_items, 'signed_files' => $signed_files, 'durations' => $durations];
    }

    /**
     * The function returns the result of a comparison between the "verse_start" and "verse_end" properties of
     * the "timestamp" that belongs to a transport_stream record. If they are not equal, the function returns
     * true, indicating that the transport stream has a range of verses. If they are equal, the function returns
     * false, indicating that the transport stream has a single verse.
     *
     * @param Collection $transport_stream
     *
     * @return bool
     */
    private function hasTransportStreamVerseRange(Collection $transport_stream) : bool
    {
        return $transport_stream->search(function ($stream) {
            // To ensure accurate processing, it is important to validate the
            // stream object as it may be an empty object that has been included
            // to imitate a transport stream linked with a timestamp with
            // verse_start set to 0
            $timestamp = optional($stream)->timestamp;
            return $timestamp &&
                !is_null($timestamp->verse_end) &&
                (int)$timestamp->verse_start !== (int)$timestamp->verse_end;
        });
    }

    private function fillVerseRangeOnTransportStream(Collection $transport_stream) : Collection
    {
        $new_transport_stream = collect();

        foreach ($transport_stream as $stream_idx => $stream) {
            $new_transport_stream->push($stream);
            $timestamp = optional($stream)->timestamp;
            $next_timestamp = optional($transport_stream->get($stream_idx + 1))->timestamp;

            if ($timestamp && $next_timestamp) {
                $current_verse_start = (int)$timestamp->verse_start;
                $next_timestamp_verse_start = (int)$next_timestamp->verse_start;
                $diff_between_verses = $next_timestamp_verse_start - $current_verse_start;

                if ($diff_between_verses > 1) {
                    for ($idx = 1; $idx < $diff_between_verses; $idx++) {
                        // To fill the gap, it will utilize the current transport_stream record
                        // as it is likely that the transport_stream for the current timestamp
                        // includes both the audio of the current and missed timestamps
                        $new_transport_stream->push($stream);
                    }
                }
            }
        }

        return $new_transport_stream;
    }

    private function getHlsPlaylist($items, $download)
    {
        $signed_files = [];
        $transaction_id = random_int(0, 10000000);

        $durations = [];
        $hls_items = [];

        foreach ($items as $item) {
            if (isset($item->fileset)) {
                $fileset = $item->fileset;

                if (!Str::contains($fileset->set_type_code, 'audio')) {
                    continue;
                }
                $bible_files = BibleFile::with('streamBandwidth.transportStreamTS')
                ->with('streamBandwidth.transportStreamBytes.timestamp.bibleFile')
                ->where([
                    'hash_id' => $fileset->hash_id,
                    'book_id' => $item->book_id,
                ])
                    ->where('chapter_start', '>=', $item->chapter_start)
                    ->where('chapter_start', '<=', $item->chapter_end)
                    ->get();
    
                if ($fileset->set_type_code === 'audio_stream' || $fileset->set_type_code === 'audio_drama_stream') {
                    $result = $this->processHLSAudio($bible_files, $signed_files, $transaction_id, $item, $download);
                    $hls_items[] = $result->hls_items;
                    $signed_files = $result->signed_files;
                    $durations[] = collect($result->durations)->sum();
                } else {
                    $result = $this->processMp3Audio($bible_files, $signed_files, $transaction_id, $download, $item);
                    $hls_items[] = $result->hls_items;
                    $signed_files = $result->signed_files;
                    $durations[] = collect($result->durations)->sum();
                }
            }
        }
        $hls_items = join("\n" . '#EXT-X-DISCONTINUITY', $hls_items);
        $current_file = "#EXTM3U\n";
        $current_file .= '#EXT-X-TARGETDURATION:' . ceil(collect($durations)->sum()) . "\n";
        $current_file .= "#EXT-X-VERSION:4\n";
        $current_file .= '#EXT-X-MEDIA-SEQUENCE:0';
        $current_file .= $hls_items;
        $current_file .= "\n#EXT-X-ENDLIST";

        return ['signed_files' => $signed_files, 'file_content' => $current_file];
    }

    /**
     * @OA\Schema (
     *   type="object",
     *   schema="PlaylistItemDetail",
     *   @OA\Property(property="id", ref="#/components/schemas/PlaylistItems/properties/id"),
     *   @OA\Property(property="bible_id", ref="#/components/schemas/Bible/properties/id"),
     *   @OA\Property(property="fileset_id", ref="#/components/schemas/PlaylistItems/properties/fileset_id"),
     *   @OA\Property(property="book_id", ref="#/components/schemas/PlaylistItems/properties/book_id"),
     *   @OA\Property(property="chapter_start", ref="#/components/schemas/PlaylistItems/properties/chapter_start"),
     *   @OA\Property(property="chapter_end", ref="#/components/schemas/PlaylistItems/properties/chapter_end"),
     *   @OA\Property(property="verse_start", ref="#/components/schemas/PlaylistItems/properties/verse_start"),
     *   @OA\Property(property="verse_end", ref="#/components/schemas/PlaylistItems/properties/verse_end"),
     *   @OA\Property(property="duration", ref="#/components/schemas/PlaylistItems/properties/duration"),
     *   @OA\Property(property="completed", ref="#/components/schemas/PlaylistItems/properties/completed")
     * )
     * @OA\Schema (
     *   type="object",
     *   schema="v4_playlist",
     *   @OA\Property(property="id", ref="#/components/schemas/Playlist/properties/id"),
     *   @OA\Property(property="name", ref="#/components/schemas/Playlist/properties/name"),
     *   @OA\Property(property="featured", ref="#/components/schemas/Playlist/properties/featured"),
     *   @OA\Property(property="created_at", ref="#/components/schemas/Playlist/properties/created_at"),
     *   @OA\Property(property="updated_at", ref="#/components/schemas/Playlist/properties/updated_at"),
     *   @OA\Property(property="external_content", ref="#/components/schemas/Playlist/properties/external_content"),
     *   @OA\Property(property="following", ref="#/components/schemas/Playlist/properties/following"),
     *   @OA\Property(property="user", ref="#/components/schemas/v4_playlist_index_user"),
     * )
     *
     * @OA\Schema (
     *   type="object",
     *   schema="v4_playlist_index_user",
     *   description="The user who created the playlist",
     *   @OA\Property(property="id", type="integer"),
     *   @OA\Property(property="name", type="string")
     * )
     *
     * @OA\Schema (
     *   type="object",
     *   schema="v4_playlist_detail",
     *   allOf={
     *      @OA\Schema(ref="#/components/schemas/v4_playlist"),
     *   },
     *   @OA\Property(property="items",type="array",@OA\Items(ref="#/components/schemas/PlaylistItemDetail"))
     * )
     *
     * @OA\Response(
     *   response="playlist",
     *   description="Playlist Object",
     *   @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/v4_playlist_detail"))
     * )
     */

    /**
     * The id of the user whose token came with the request (APIToken middleware without check), or null.
     */
    private function tokenUserId() : ?int
    {
        $user = request()->user();

        return !empty($user) ? (int) $user->id : null;
    }

    private function notPublishedPlaylistError()
    {
        return $this
            ->setStatusCode(SymfonyResponse::HTTP_FORBIDDEN)
            ->replyWithError('This playlist is not published.');
    }

    public function getPlaylist($user, $playlist_id)
    {
        $user_id = empty($user) ? 0 : $user->id;

        $playlist = Playlist::withUserAndItemsById($playlist_id, $user_id)->first();

        if (!$playlist) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)
                ->replyWithError('No playlist could be found for: ' . $playlist_id);
        }

        return $playlist;
    }

    public function getPlaylistTextFilesets(int $playlist_id) : Array
    {
        // Step 1: Fetch distinct fileset IDs from playlist items
        $fileset_ids = PlaylistItems::getUniqueFilesetsByPlaylistIds([$playlist_id]);

        // Step 2: Fetch filesets with their hash IDs and size codes
        $filesets_hashes = BibleFilesetService::getFilesetsByIds($fileset_ids);

        // Step 3: Fetch bible IDs associated with the fileset hash IDs
        $bible_hashes = BibleFilesetService::getBibleFilesetConnectionByHashIds($filesets_hashes->pluck('hash_id'));

        // Step 4: Fetch text filesets that are not archived and have content loaded
        $text_filesets = BibleFilesetService::getTextFilesetsByBibleIds($bible_hashes->pluck('bible_id'));

        // Step 5: Match filesets with text filesets based on size code
        $bible_hash = $bible_hashes->pluck('bible_id', 'hash_id');

        return $filesets_hashes->isNotEmpty() && $text_filesets->isNotEmpty()
            ? BibleFilesetService::matchFilesetsByTextSize($filesets_hashes, $text_filesets, $bible_hash)
            : [];
    }

    public function itemMetadata()
    {
        $fileset_id = checkParam('fileset_id', true);
        $book_id = checkParam('book_id', true);
        $chapter = checkParam('chapter', true);
        $verse_start = checkParam('verse_start') ?? null;
        $verse_end = checkParam('verse_end') ?? null;
        $fileset = BibleFileset::whereId($fileset_id)->first();

        if (!$fileset) {
            return $this->setStatusCode(SymfonyResponse::HTTP_NOT_FOUND)->replyWithError('Fileset Not Found');
        }

        $playlist_item = new PlaylistItems();
        $playlist_item->setRelation('fileset', $fileset);
        $playlist_item->setAttribute('id', rand());
        $playlist_item->setAttribute('fileset_id', $fileset_id);
        $playlist_item->setAttribute('book_id', $book_id);
        $playlist_item->setAttribute('chapter_start', $chapter);
        $playlist_item->setAttribute('chapter_end', $chapter);
        $playlist_item->setAttribute('verse_start', $verse_start);
        $playlist_item->setAttribute('verse_end', $verse_end);
        $playlist_item->calculateVerses();
        $playlist_item->calculateDuration();

        return $this->reply([
            'metadata' => $playlist_item->metadata,
            'verses' => $playlist_item->verses,
            'duration' => $playlist_item->duration,
            'timestamps' => $playlist_item->getTimestamps(),
        ]);
    }

    /**
     *
     * @OA\Get(
     *     path="/playlists/{playlist_id}/{book_id}/notes",
     *     tags={"Playlists", "Notes"},
     *     summary="Get Note records related to playlist and book",
     *     operationId="v4_internal_playlists.notes",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(
     *          name="playlist_id",
     *          in="path",
     *          required=true,
     *          @OA\Schema(ref="#/components/schemas/Playlist/properties/id")
     *     ),
     *     @OA\Parameter(
     *          name="bookd_id",
     *          in="path",
     *          required=true,
     *          @OA\Schema(ref="#/components/schemas/Book/properties/id")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(
     *              mediaType="application/json",
     *              @OA\Schema(ref="#/components/schemas/v4_internal_playlist_user_notes")
     *         )
     *     ),
     * )
     *
     * @param Request $request
     * @param int $playlist_id
     * @param string $book_id
     *
     * @return JsonResponse
     */
    public function notes(Request $request, int $playlist_id, string $book_id) : JsonResponse
    {
        $user = $request->user();
        $user_is_member = $this->compareProjects($user->id, $this->key);

        if (!$user_is_member) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $notes = Note::select([
            'user_notes.id',
            'user_notes.user_id',
            'user_notes.bible_id',
            'user_notes.book_id',
            'user_notes.chapter',
            'user_notes.verse_start',
            'user_notes.verse_sequence',
            'user_notes.verse_end',
            'user_notes.notes',
        ])
        ->whereBelongPlaylistAndBook($playlist_id, $book_id)
        ->where('user_notes.user_id', $user->id)
        ->with('tags')
        ->get();

        return $this->reply(fractal(
            $notes,
            new PlaylistNotesTransformer(),
        ));
    }

    /**
     * @OA\Get(
     *     path="/playlists/{playlist_id}/{book_id}/highlights",
     *     tags={"Playlists", "Highlights"},
     *     summary="Get Highlight records related to playlist and book",
     *     operationId="v4_internal_playlists.highlights",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(
     *          name="playlist_id",
     *          in="path",
     *          required=true,
     *          @OA\Schema(ref="#/components/schemas/Playlist/properties/id")
     *     ),
     *     @OA\Parameter(
     *          name="bookd_id",
     *          in="path",
     *          required=true,
     *          @OA\Schema(ref="#/components/schemas/Book/properties/id")
     *     ),
     *     @OA\Parameter(
     *          name="prefer_color",
     *          in="query",
     *          @OA\Schema(type="string",default="rgba",enum={"hex","rgba","rgb","full"}),
     *          description="Choose the format that highlighted colors will be returned in. If no color
     *          is not specified than the default is a six letter hexadecimal color."
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(
     *              mediaType="application/json",
     *              @OA\Schema(ref="#/components/schemas/v4_internal_playlist_user_highlights")
     *         )
     *     )
     * )
     *
     * @param Request $request
     * @param int $playlist_id
     * @param string $book_id
     *
     * @return JsonResponse
     */
    public function highlights(Request $request, int $playlist_id, string $book_id) : JsonResponse
    {
        $user = $request->user();
        $user_is_member = $this->compareProjects($user->id, $this->key);

        if (!$user_is_member) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $notes = Highlight::select([
            'user_highlights.id',
            'user_highlights.user_id',
            'user_highlights.bible_id',
            'user_highlights.book_id',
            'user_highlights.chapter',
            'user_highlights.verse_start',
            'user_highlights.verse_end',
            'user_highlights.verse_sequence',
            'user_highlights.highlight_start',
            'user_highlights.highlighted_words',
            'user_highlights.highlighted_color',
        ])
        ->whereBelongPlaylistAndBook($playlist_id, $book_id)
        ->where('user_highlights.user_id', $user->id)
        ->with(['tags', 'color'])
        ->get();

        return $this->reply(fractal(
            $notes,
            new PlaylistHighlightsTransformer()
        ));
    }

    /**
     * @OA\Get(
     *     path="/playlists/{playlist_id}/{book_id}/bookmarks",
     *     tags={"Playlists"},
     *     summary="Get Bookmarks records related to playlist and book",
     *     operationId="v4_internal_playlists.bookmarks",
     *     security={{"api_token":{}}},
     *     @OA\Parameter(
     *          name="playlist_id",
     *          in="path",
     *          required=true,
     *          @OA\Schema(ref="#/components/schemas/Playlist/properties/id")
     *     ),
     *     @OA\Parameter(
     *          name="bookd_id",
     *          in="path",
     *          required=true,
     *          @OA\Schema(ref="#/components/schemas/Book/properties/id")
     *     ),
     *     @OA\Parameter(
     *          name="prefer_color",
     *          in="query",
     *          @OA\Schema(type="string",default="rgba",enum={"hex","rgba","rgb","full"}),
     *          description="Choose the format that highlighted colors will be returned in. If no color
     *          is not specified than the default is a six letter hexadecimal color."
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(
     *              mediaType="application/json",
     *              @OA\Schema(ref="#/components/schemas/v4_internal_playlist_user_bookmarks")
     *         )
     *     ),
     * )
     *
     * @param Request $request
     * @param int $playlist_id
     * @param string $book_id
     *
     * @return JsonResponse
     */
    public function bookmarks(Request $request, int $playlist_id, string $book_id) : JsonResponse
    {
        $user = $request->user();
        $user_is_member = $this->compareProjects($user->id, $this->key);

        if (!$user_is_member) {
            return $this
                ->setStatusCode(SymfonyResponse::HTTP_UNAUTHORIZED)
                ->replyWithError(trans('api.projects_users_not_connected'));
        }

        $notes = Bookmark::select([
            'user_bookmarks.id',
            'user_bookmarks.user_id',
            'user_bookmarks.bible_id',
            'user_bookmarks.book_id',
            'user_bookmarks.chapter',
            'user_bookmarks.verse_start',
            'user_bookmarks.verse_sequence',
        ])
        ->whereBelongPlaylistAndBook($playlist_id, $book_id)
        ->where('user_bookmarks.user_id', $user->id)
        ->with('tags')
        ->get();

        return $this->reply(fractal(
            $notes,
            new PlaylistBookmarksTransformer()
        ));
    }
}
