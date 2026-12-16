<?php

namespace Tests\Feature;

use App\Services\Arclight\ArclightService;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for ArclightService::decodeBody() and ::redactUrl() (PBI 109684).
 *
 * Since December 16, 2026 Arclight sends its JSON gzipped twice: Symfony HttpClient strips one layer and
 * file_get_contents() none, so json_decode() returned null and an empty language list was cached.
 *
 * Runs without a database or the Laravel application.
 *
 * @group arclight
 */
class ArclightDecodeBodyTest extends TestCase
{
    private const JSON = '{"page":1,"_embedded":{"mediaLanguages":[{"languageId":529,"iso3":"eng"}]}}';

    private function assertDecodesToTheLanguageList($decoded)
    {
        $this->assertIsObject($decoded);
        $this->assertSame(529, $decoded->_embedded->mediaLanguages[0]->languageId);
        $this->assertSame('eng', $decoded->_embedded->mediaLanguages[0]->iso3);
    }

    public function testPlainJsonIsDecoded()
    {
        $this->assertDecodesToTheLanguageList(ArclightService::decodeBody(self::JSON));
    }

    public function testOneGzipLayerIsDecoded()
    {
        $this->assertDecodesToTheLanguageList(ArclightService::decodeBody(gzencode(self::JSON)));
    }

    public function testTwoGzipLayersAreDecoded()
    {
        // What Arclight sends since December 16, 2026 to a client that does not decompress.
        $this->assertDecodesToTheLanguageList(ArclightService::decodeBody(gzencode(gzencode(self::JSON))));
    }

    public function testAnEmptyBodyIsNull()
    {
        $this->assertNull(ArclightService::decodeBody(''));
        $this->assertNull(ArclightService::decodeBody(null));
    }

    public function testABodyThatIsNotJsonIsNull()
    {
        $this->assertNull(ArclightService::decodeBody('<html>Bad gateway</html>'));
        $this->assertNull(ArclightService::decodeBody(gzencode('<html>Bad gateway</html>')));
    }

    public function testACorruptGzipBodyIsNull()
    {
        $this->assertNull(ArclightService::decodeBody("\x1f\x8b" . 'not really gzip'));
        $this->assertNull(ArclightService::decodeBody(substr(gzencode(gzencode(self::JSON)), 0, 20)));
    }

    public function testRedactUrlHidesTheApiKey()
    {
        $url = 'https://api.arclight.org/v2/media-languages?_format=json&apiKey=secret123&limit=3000&iso3=eng';

        $this->assertSame(
            'https://api.arclight.org/v2/media-languages?_format=json&apiKey=***&limit=3000&iso3=eng',
            ArclightService::redactUrl($url)
        );
    }

    public function testRedactUrlHidesAnApiKeyAtTheEnd()
    {
        $this->assertSame(
            'https://api.arclight.org/v2/media-languages?apiKey=***',
            ArclightService::redactUrl('https://api.arclight.org/v2/media-languages?apiKey=secret123')
        );
    }
}
