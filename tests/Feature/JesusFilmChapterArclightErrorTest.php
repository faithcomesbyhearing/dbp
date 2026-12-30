<?php

namespace Tests\Feature;

use App\Http\Controllers\Bible\VideoStreamController;
use App\Services\Arclight\ArclightService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\TestCase;

/**
 * v4 jesus-film/{iso}/{book}/{chapter} when Arclight fails (PBI 109865).
 *
 * The route sends the media-components request and one request per clip at the same time, then reads them.
 * When the media-components request failed, the route returned early and left the clip requests unread. Symfony
 * HttpClient checks an unread response when it is destroyed and throws for 3xx-5xx, so a clip that also failed
 * turned the empty answer into HTTP 500.
 *
 * Arclight is a MockHttpClient. The language and the language tag come from the array cache, so the test makes no
 * network call. The LUK book row is added in a transaction that is rolled back.
 *
 * @group arclight
 */
class JesusFilmChapterArclightErrorTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['dbp'];

    private const ARCLIGHT_ID = '529';
    private const CLIP_ID = '1_jf6102-0-0';

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection('dbp')->table('books')->insertOrIgnore([
            'id' => 'LUK', 'id_usfx' => 'LK', 'id_osis' => 'Luke', 'book_testament' => 'NT',
            'book_group' => 'Gospels', 'chapters' => 24, 'name' => 'Luke', 'notes' => '', 'description' => '',
        ]);

        Cache::store('array')->put(
            generateCacheString('arclight_languages', ['eng']),
            collect(['eng' => self::ARCLIGHT_ID]),
            60
        );
        Cache::store('array')->put(
            generateCacheString('arclight_chapters_language_tag', [self::ARCLIGHT_ID]),
            (object) ['bcp47' => 'en'],
            60
        );
    }

    /**
     * @param callable(string $url): MockResponse $respond
     */
    private function useArclight(callable $respond) : void
    {
        $client = new MockHttpClient(function ($method, $url) use ($respond) {
            return $respond($url);
        });
        $this->app->instance(ArclightService::class, new ArclightService($client));
    }

    private function isClipRequest(string $url) : bool
    {
        return str_contains($url, '/media-components/' . self::CLIP_ID . '/languages/');
    }

    private function mediaComponents() : MockResponse
    {
        return new MockResponse(json_encode(['_embedded' => ['mediaComponents' => [[
            'mediaComponentId' => self::CLIP_ID,
            'imageUrls'        => ['thumbnail' => 'thumb.jpg', 'mobileCinematicHigh' => 'high.jpg'],
            'title'            => 'The Birth of Jesus Foretold',
            'shortDescription' => 'short',
            'longDescription'  => 'long',
        ]]]]));
    }

    /**
     * Every errorlog message, so a test can check that none carries the Arclight API key.
     *
     * @return \ArrayObject<int, mixed>
     */
    private function captureErrorLog() : \ArrayObject
    {
        $messages = new \ArrayObject();
        // Any channel: Laravel also logs PHP deprecations (channel "deprecations") while the reply is built.
        Log::shouldReceive('channel')->andReturnSelf();
        Log::shouldReceive('warning');
        Log::shouldReceive('error')->andReturnUsing(function ($message) use ($messages) {
            $messages[] = $message;
        });

        return $messages;
    }

    private function getChapter()
    {
        return (new VideoStreamController())->jesusFilmGetChapter('eng', 'LUK', '1');
    }

    /**
     * The films of a 200 answer (a JSON list), keyed by clip id.
     */
    private function films($response) : array
    {
        $this->assertSame(200, $response->getStatusCode());

        return collect(json_decode($response->getContent(), true))->keyBy('component_id')->all();
    }

    public function testMediaComponentsAndClipBothFailAnswersEmpty()
    {
        config(['services.arclight.key' => 'secret-arclight-key']);
        $log = $this->captureErrorLog();
        $this->useArclight(function () {
            return new MockResponse('', ['http_code' => 502]);
        });

        $this->assertSame([], $this->getChapter());

        $this->assertNotEmpty($log);
        $this->assertStringNotContainsString('secret-arclight-key', json_encode($log->getArrayCopy()));
    }

    public function testMediaComponentsTimesOutAndClipFailsAnswersEmpty()
    {
        $this->captureErrorLog();
        $this->useArclight(function ($url) {
            return $this->isClipRequest($url)
                ? new MockResponse('', ['http_code' => 502])
                : new MockResponse([''], ['error' => 'Idle timeout reached']);
        });

        $this->assertSame([], $this->getChapter());
    }

    public function testClipFailsTheFilmComesWithoutFileName()
    {
        config(['services.arclight.key' => 'secret-arclight-key']);
        $log = $this->captureErrorLog();
        $this->useArclight(function ($url) {
            return $this->isClipRequest($url)
                ? new MockResponse('', ['http_code' => 502])
                : $this->mediaComponents();
        });

        $films = $this->films($this->getChapter());
        $this->assertSame(self::CLIP_ID, $films[self::CLIP_ID]['component_id']);
        $this->assertArrayNotHasKey('file_name', $films[self::CLIP_ID]['meta']);

        $this->assertNotEmpty($log);
        $this->assertStringNotContainsString('secret-arclight-key', json_encode($log->getArrayCopy()));
    }

    public function testClipTimesOutTheFilmComesWithoutFileName()
    {
        $this->captureErrorLog();
        $this->useArclight(function ($url) {
            return $this->isClipRequest($url)
                ? new MockResponse([''], ['error' => 'Idle timeout reached'])
                : $this->mediaComponents();
        });

        $films = $this->films($this->getChapter());
        $this->assertArrayNotHasKey('file_name', $films[self::CLIP_ID]['meta']);
    }

    public function testClipWithoutStreamsTheFilmComesWithoutFileName()
    {
        $this->useArclight(function ($url) {
            return $this->isClipRequest($url)
                ? new MockResponse(json_encode(['streamingUrls' => ['m3u8' => []]]))
                : $this->mediaComponents();
        });

        $films = $this->films($this->getChapter());
        $this->assertArrayNotHasKey('file_name', $films[self::CLIP_ID]['meta']);
    }

    public function testClipAnswersTheFilmComesWithFileName()
    {
        $this->useArclight(function ($url) {
            return $this->isClipRequest($url)
                ? new MockResponse(json_encode(['streamingUrls' => ['m3u8' => [['url' => 'https://x/luke1.m3u8']]]]))
                : $this->mediaComponents();
        });

        $films = $this->films($this->getChapter());
        $this->assertSame('https://x/luke1.m3u8', $films[self::CLIP_ID]['meta']['file_name']);
    }
}
