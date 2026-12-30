<?php

namespace App\Http\Controllers\Bible;

use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

use Spatie\Fractalistic\ArraySerializer;
use App\Http\Controllers\APIController;
use App\Traits\ArclightConnection;
use App\Models\Bible\Book;
use App\Models\Language\LanguageCode;
use Exception;
use App\Services\Arclight\ArclightService;
use App\Transformers\JesusFilmChapterTransformer;
use Illuminate\Support\Collection;

class VideoStreamController extends APIController
{
    use ArclightConnection;

    /**
     * Get language collection filtered by ISO value
     *
     * @param string $iso
     * @return Collection
     */
    public function getLanguagesByISO(string $iso): Collection
    {
        try {
            $languages = cacheRemember('arclight_languages', [$iso], now()->addDay(), function () use ($iso) {
                $response = $this->fetchArclight('media-languages', false, false, 'iso3=' . $iso);

                // An unreadable response is not an empty language list: return null so it is not cached.
                if (!isset($response->mediaLanguages)) {
                    return null;
                }

                $languages = collect($response->mediaLanguages);

                $languages = $languages
                    ->where('counts.speakerCount.value', $languages->max('counts.speakerCount.value'))
                    ->keyBy('iso3')
                    ->map(function ($item) {
                        return $item->languageId;
                    });
                return $languages;
            });
        } catch (Exception $e) {
            $this->logArclightCacheFailure('arclight_languages', $e);
            return collect();
        }

        return $languages ?? collect();
    }

    // this endpoints retrieve jesus film by bible chapter i.e (book=MAT, chapter=1), not by the arclight chapter_id
    public function jesusFilmGetChapter(
        $iso = null,
        $book_id = null,
        $chapter = null
    ) {
        $book = Book::where('id', $book_id)->select('id_osis')->first();
        if (!$book) {
            return $this
                ->setStatusCode(HttpResponse::HTTP_NOT_FOUND)
                ->replyWithError('Book not found');
        }

        $languages = $this->getLanguagesByISO($iso);

        $has_language = $languages->contains(function ($value, $key) use ($iso) {
            return $key === $iso;
        });

        if (!$has_language) {
            return $this
                ->setStatusCode(HttpResponse::HTTP_NOT_FOUND)
                ->replyWithError('No language could be found for the iso code specified');
        }

        $arclight_id = $languages[$iso];
        try {
            $media_languages = cacheRemember(
                'arclight_chapters_language_tag',
                [$arclight_id],
                now()->addDay(),
                function () use ($arclight_id) {
                    return $this->fetchArclight('media-languages/' . $arclight_id);
                }
            );
        } catch (Exception $e) {
            // Without the language tag the metadata falls back to English ("en" is always requested below).
            $this->logArclightCacheFailure('arclight_chapters_language_tag', $e);
            $media_languages = null;
        }
        $metadata_language_tag = isset($media_languages->bcp47) ? $media_languages->bcp47 : '';
              
        $verses = $this->getIdReferences();

        $arclight_service = app(ArclightService::class);
        $streaming_component_responses = [];
        $verse_keys = [];

        foreach ($verses as $verse_key => $verse) {
            if ($verse && isset($verse[$book->id_osis][$chapter])) {
                $verse_keys[] = $verse_key;
            }
        }

        $media_components_response = $arclight_service->doRequest(
            'media-components',
            $arclight_id,
            false,
            'metadataLanguageTags=' . $metadata_language_tag . ',en&ids='.join(',', $verse_keys)
        );

        $streaming_component_responses_keys = [];
        foreach ($verses as $verse_key => $verse) {
            if ($verse && isset($verse[$book->id_osis][$chapter])) {
                $streaming_component_responses[$verse_key] = $arclight_service->doRequest(
                    'media-components/' . $verse_key . '/languages/' . $arclight_id,
                    $arclight_id,
                    false
                );
                $final_url = $streaming_component_responses[$verse_key]->getInfo('url');
                $streaming_component_responses_keys[$final_url] = $verse_key;
            }
        }

        try {
            $media_components = $arclight_service->getContent($media_components_response);
        } catch (Exception $e) {
            // The clip requests are still unread. Symfony HttpClient throws for an unread 3xx-5xx response when it
            // is destroyed, which would turn this empty answer into HTTP 500 (PBI 109865): cancel them first.
            foreach ($streaming_component_responses as $streaming_component_response) {
                $streaming_component_response->cancel();
            }
            $label = $e instanceof ServerException ? 'ServerException' : 'Exception';
            \Log::channel('errorlog')->error([
                "Arclight - {$label} Error (media-components): '" . ArclightService::redactUrl($e->getMessage())
            ]);
            return [];
        }
        $films = $this->getJesusFilmsFromMediaComponents($media_components, $verses, $book->id_osis, $chapter);

        foreach ($arclight_service->stream($streaming_component_responses) as $response => $chunk) {
            try {
                if ($chunk->isFirst()) {
                    // Pass 'false' to the getHeaders method in order to handle 300-599 status codes on our end
                    $response->getHeaders(false);
                } elseif ($chunk->isLast()) {
                    $url_key = $response->getInfo('url');
                    $verse_key = $streaming_component_responses_keys[$url_key] ?? null;

                    // Skip processing if we don't have a corresponding verse key
                    if (!$verse_key) {
                        continue;
                    }

                    // Pass 'false' to the getContent method in order to handle 300-599 status codes on our end.
                    $streaming_component = $arclight_service->getContent($response, false);

                    if (isset($streaming_component->streamingUrls->m3u8[0]->url) && isset($films[$verse_key])) {
                        $films[$verse_key]['meta']['file_name'] = $streaming_component->streamingUrls->m3u8[0]->url;
                    }
                }
            } catch (TransportExceptionInterface $e) {
                // A clip that timed out or lost its connection comes without file_name, like a clip Arclight
                // answered with an error. cancel() stops the response from being retried when it is destroyed.
                $response->cancel();
                \Log::channel('errorlog')->error([
                    "Arclight - Exception Error (media-components clip): '" . ArclightService::redactUrl($e->getMessage())
                ]);
            }
        }

        unset($media_components_response);
        unset($streaming_component_responses);

        return $this->reply(fractal($films, new JesusFilmChapterTransformer, new ArraySerializer()));
    }
    
    /**
     * Get the jesus films array according media components. It will be indexed by verse_key (mediaComponentId)
     * @param $media_components
     * @param Array $verses
     * @param string $book_id_osis
     * @param string $chapter
     *
     * @return Array
     */
    private function getJesusFilmsFromMediaComponents(
        $media_components,
        Array $verses,
        string $book_id_osis,
        string $chapter
    ) : Array {
        $films = [];

        foreach (optional($media_components)->mediaComponents ?? [] as $media_component) {
            if (isset($verses[$media_component->mediaComponentId][$book_id_osis][$chapter])) {
                $films[$media_component->mediaComponentId] = [
                    'component_id' => $media_component->mediaComponentId,
                    'verses' => $verses[$media_component->mediaComponentId][$book_id_osis][$chapter],
                    'meta' => [
                        'thumbnail' => $media_component->imageUrls->thumbnail,
                        'thumbnail_high' => $media_component->imageUrls->mobileCinematicHigh,
                        'title' => $media_component->title,
                        'shortDescription' => $media_component->shortDescription,
                        'longDescription' => $media_component->longDescription,
                    ]
                ];
            }
        }

        return $films;
    }

    /**
     * Description:
     * Display the languages available for jesus films for arclight.
     *
     * @OA\Get(
     *     path="/arclight/jesus-film/languages",
     *     tags={"Arclight"},
     *     summary="Returns detailed metadata for a single Bible arclight",
     *     description="Returns detailed metadata for a single Bible arclight",
     *     operationId="v4_video_jesus_film_languages",
     *     @OA\Parameter(name="show_detail",in="query"),
     *     @OA\Parameter(name="metadata_tag",in="query"),
     *     @OA\Parameter(name="iso",in="query"),
     *     @OA\Response(
     *         response=200,
     *         description="successful operation",
     *         @OA\MediaType(mediaType="application/json")
     *     )
     * )
     *
     * @param  string $id
     *
     * @return \Illuminate\Http\Response
     */
    public function jesusFilmsLanguages()
    {
        try {
            $show_detail = checkBoolean('show_detail');
            $iso  = checkParam('iso') ?? false;
            $language_code = false;

            if ($iso) {
                $language_code = optional(
                    LanguageCode::whereHas('language', function ($query) use ($iso) {
                        $query->where('iso', $iso);
                    })
                    ->where('source', 'arclight')
                    ->select('code')
                    ->first()
                )->code;

                if (!$language_code) {
                    return $this
                        ->setStatusCode(HttpResponse::HTTP_NOT_FOUND)
                        ->replyWithError(trans('api.languages_errors_404'));
                }
            }

            $cache_params = [$show_detail, $language_code, $iso];

            $languages = cacheRemember(
                'arclight_languages_detail',
                $cache_params,
                now()->addDay(),
                function () use ($language_code, $show_detail) {
                    $parameters = $language_code ? 'ids='.$language_code : '';

                    $languages =  $this->fetchArclight(
                        'media-languages',
                        false,
                        false,
                        $parameters
                    );

                    // An unreadable response is not an empty language list: return null so it is not cached.
                    if (!isset($languages->mediaLanguages)) {
                        return null;
                    }

                    $languages_collection = collect($languages->mediaLanguages);

                    if (!$show_detail) {
                        return $languages_collection
                            ->pluck('languageId', 'iso3')
                            ->toArray();
                    }

                    return $languages_collection->map(function ($language) {
                        return [
                            'jesus_film_id' => $language->languageId,
                            'iso' => $language->iso3,
                            'name' => $language->name,
                            'autonym' => $language->nameNative
                        ];
                    })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
                }
            );

            return $languages ?? [];
        } catch (Exception $e) {
            $this->logArclightRequestFailure('jesusFilmsLanguages', $e);
            return [];
        }
    }

    public function jesusFilmChapters($iso = null)
    {
        try {
            $iso = checkParam('iso') ?? $iso;

            if ($iso) {
                $languages = $this->getLanguagesByISO($iso);

                $has_language = $languages->contains(function ($value, $key) use ($iso) {
                    return $key === $iso;
                });

                if (!$has_language) {
                    return $this
                        ->setStatusCode(HttpResponse::HTTP_NOT_FOUND)
                        ->replyWithError('No language could be found for the iso code specified');
                }
                $arclight_id = $languages[$iso];
            } else {
                $arclight_id = checkParam('arclight_id', true);
            }

            $component = cacheRemember(
                'arclight_chapters',
                [$arclight_id],
                now()->addDay(),
                function () use ($arclight_id) {
                    return $this->fetchArclight('media-components/1_jf-0-0/languages/' . $arclight_id);
                }
            );

            if (!$component || empty($component)) {
                return $this
                    ->setStatusCode(HttpResponse::HTTP_NOT_FOUND)
                    ->replyWithError('Jesus Film component not found');
            }

            $media_languages = cacheRemember(
                'arclight_chapters_language_tag',
                [$arclight_id],
                now()->addDay(),
                function () use ($arclight_id) {
                    return $this->fetchArclight('media-languages/' . $arclight_id);
                }
            );

            $metadataLanguageTag = isset($media_languages->bcp47) ? $media_languages->bcp47 : '';
            $cache_params =  [$arclight_id, $metadataLanguageTag];
            
            $media_components = $this->fetchArclight(
                'media-components',
                $arclight_id,
                true,
                'metadataLanguageTags=' . $metadataLanguageTag . ',en'
            );

            $metadata = collect(optional($media_components)->mediaComponents)
                ->map(function ($component) use ($arclight_id) {
                    return [
                        'mediaComponentId' => $component->mediaComponentId,
                        'meta' => [
                            'thumbnail' => $component->imageUrls->thumbnail,
                            'thumbnail_high' => $component->imageUrls->mobileCinematicHigh,
                            'title' => $component->title,
                            'shortDescription' => $component->shortDescription,
                            'longDescription' => $component->longDescription,
                            'file_name' => route('v4_video_jesus_film_file', [
                                'chapter_id'  => $component->mediaComponentId,
                                'arclight_id' => $arclight_id,
                                'v'           => $this->v,
                                'key'         => $this->key
                            ])
                        ]
                    ];
                })->pluck('meta', 'mediaComponentId');

            return $this->reply([
                'verses'                   => $this->getIdReferences(),
                'meta'                     => $metadata,
                'duration_in_milliseconds' => $component->lengthInMilliseconds,
                'file_name' => route('v4_video_jesus_film_file', [
                    'chapter_id'  => $component->mediaComponentId,
                    'arclight_id' => $arclight_id,
                    'v'           => $this->v,
                    'key'         => $this->key
                ])
            ]);
        } catch (Exception $e) {
            $this->logArclightRequestFailure('jesusFilmChapters', $e);
            return $this->reply([
                'verses'                   => (object) [],
                'meta'                     => (object) [],
                'duration_in_milliseconds' => 0,
                'file_name' => ''
            ]);
        }
    }

    public function jesusFilmFile()
    {
        $language_id  = checkParam('arclight_id', true);
        $chapter_id   = checkParam('chapter_id') ?? '1_jf-0-0';

        $media_components = $this->fetchArclight(
            'media-components/' . $chapter_id . '/languages/' . $language_id,
            $language_id,
            false
        );

        if (empty($media_components) || !isset($media_components->streamingUrls)) {
            $stream_file = '';
        } else {
            $stream_file = file_get_contents($media_components->streamingUrls->m3u8[0]->url);
        }

        return response($stream_file, HttpResponse::HTTP_OK, [
            'Content-Disposition' => 'attachment',
            'Content-Type'        => 'application/x-mpegURL'
        ]);
    }
}
