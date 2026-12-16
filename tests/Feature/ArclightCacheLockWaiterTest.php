<?php

namespace Tests\Feature;

use App\Http\Controllers\Bible\VideoStreamController;
use App\Http\Controllers\Connections\ArclightController;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

/**
 * The Arclight callers of cacheRemember() when a request that waited on the cache lock finds no value (PBI 109684,
 * review of PR 1193).
 *
 * An Arclight cache callback returns null when Arclight fails, so nothing is cached. In production a request that
 * waited on the lock then reads null, and getCacheValueWithLock() throws. Without a guard that is HTTP 500 on v4
 * jesus-film, v2 video/jesusfilm (and .m3u8) and v2 library/volume. Off production cacheRemember() uses the array
 * store with no lock, so only app.env = prod reaches this path.
 *
 * The lock is taken by "another request" (acquire() fails, block() returns) and the cache stays empty, so no
 * callback runs: no Arclight call and no database.
 *
 * @group arclight
 */
class ArclightCacheLockWaiterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'prod']);

        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('acquire')->andReturn(false);
        $lock->shouldReceive('block')->andReturn(true);
        $lock->shouldReceive('release')->andReturn(true);

        Cache::shouldReceive('get')->andReturn(null);
        Cache::shouldReceive('lock')->andReturn($lock);
        Cache::shouldReceive('put')->never();
    }

    private function expectCacheFailureLogged(string $cache_key) : void
    {
        $this->expectErrorLogged('Arclight - Cache read failed', 'cache_key', $cache_key);
    }

    private function expectErrorLogged(string $text, string $field, string $value) : void
    {
        Log::shouldReceive('channel')->with('errorlog')->andReturnSelf();
        Log::shouldReceive('error')->once()->withArgs(function ($message) use ($text, $field, $value) {
            return is_array($message)
                && $message[0] === $text
                && $message[$field] === $value
                && $message['exception'] === \Exception::class;
        });
    }

    public function testTheLockWaiterThrowsWithoutAGuard()
    {
        // The path the guards cover: cacheRemember() itself throws when the waiter finds null.
        $this->expectException(\Exception::class);

        cacheRemember('arclight_languages', ['eng'], now()->addDay(), function () {
            $this->fail('The waiter must not run the callback');
        });
    }

    public function testGetLanguagesByIsoReturnsAnEmptyCollection()
    {
        $this->expectCacheFailureLogged('arclight_languages');

        $languages = (new VideoStreamController())->getLanguagesByISO('eng');

        $this->assertInstanceOf(Collection::class, $languages);
        $this->assertTrue($languages->isEmpty());
    }

    public function testV2IndexReturnsAnEmptyList()
    {
        $this->expectCacheFailureLogged('arclight');
        request()->merge(['dam_id' => 'ENGJFVS2DV', 'v' => '2']);

        $response = (new ArclightController())->index();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], json_decode($response->getContent(), true));
    }

    public function testV2ChapterReturnsAnEmptyList()
    {
        $this->expectCacheFailureLogged('arclight_media_components');
        request()->merge(['language_id' => '529']);

        $response = (new ArclightController())->chapter('1_jf6102-0-0');

        // Same answer as when Arclight has no stream for the chapter: Laravel sends the [] body as JSON.
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], json_decode($response->getContent(), true));
    }

    public function testV2VolumesReturnsAnEmptyList()
    {
        $this->expectCacheFailureLogged('media-languages');

        $this->assertSame([], (new ArclightController())->volumes('eng'));
    }

    public function testV4JesusFilmsLanguagesLogsAndReturnsAnEmptyList()
    {
        // Without iso: no database lookup, straight to the arclight_languages_detail cache.
        $this->expectErrorLogged('Arclight - Request failed, answered empty', 'endpoint', 'jesusFilmsLanguages');

        $this->assertSame([], (new VideoStreamController())->jesusFilmsLanguages());
    }

    public function testV4JesusFilmChaptersLogsAndReturnsAnEmptyChapter()
    {
        // With arclight_id and no iso, so getLanguagesByISO() does not catch it first.
        $this->expectErrorLogged('Arclight - Request failed, answered empty', 'endpoint', 'jesusFilmChapters');
        request()->merge(['arclight_id' => '529', 'v' => '4']);

        $response = (new VideoStreamController())->jesusFilmChapters();

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertSame(0, $body['duration_in_milliseconds']);
        $this->assertSame('', $body['file_name']);
    }
}
