<?php

namespace App\Traits;

use Symfony\Component\HttpFoundation\Response as HttpResponse;
use App\Services\Arclight\ArclightService;

use Exception;

trait ArclightConnection
{
    /**
     * Get an Arclight resource.
     *
     * @return mixed|null the decoded resource (its _embedded part when there is one), or null when Arclight
     *                    could not be reached or sent a body that is empty or unreadable. Callers that cache the
     *                    result must not cache null: cacheRemember() skips it.
     */
    private function fetchArclight($path, $language_id = null, $include_refs = false, $parameters = '')
    {
        $new_path = ArclightService::createPath($path, $language_id, $include_refs, $parameters);

        try {
            $ctx = stream_context_create(array('http'=>
                array('timeout' =>  (int) config('services.arclight.service_timeout'))
            ));
            $body = file_get_contents($new_path, false, $ctx);
        } catch (Exception $e) {
            \Log::channel('errorlog')->error([
                "Arclight Connection Error: '" . ArclightService::redactUrl($e->getMessage()) . "'"
            ]);
            return null;
        }

        $results = ArclightService::decodeBody($body === false ? null : $body);

        if ($results === null) {
            ArclightService::logUnreadableBody($new_path, $body);
            return null;
        }

        if (isset($results->_embedded)) {
            return $results->_embedded;
        }

        return $results;
    }

    /**
     * Log a cacheRemember() call for Arclight data that threw.
     *
     * An Arclight cache callback returns null when Arclight fails, so nothing is cached. In production a request
     * that waited on the cache lock then finds no value, and getCacheValueWithLock() throws. The callers catch it
     * and answer as if Arclight had no data, instead of HTTP 500 (PBI 109684).
     */
    private function logArclightCacheFailure(string $cache_key, Exception $e) : void
    {
        \Log::channel('errorlog')->error([
            'Arclight - Cache read failed',
            'cache_key' => $cache_key,
            'exception' => get_class($e),
            'error'     => ArclightService::redactUrl($e->getMessage()),
        ]);
    }

    /**
     * Log an Arclight endpoint that caught an exception and answered with an empty result.
     *
     * The catch covers the whole endpoint, so the cause is not only an empty cache (see logArclightCacheFailure()):
     * it can also be a database or routing error.
     */
    private function logArclightRequestFailure(string $endpoint, Exception $e) : void
    {
        \Log::channel('errorlog')->error([
            'Arclight - Request failed, answered empty',
            'endpoint'  => $endpoint,
            'exception' => get_class($e),
            'error'     => ArclightService::redactUrl($e->getMessage()),
        ]);
    }

    private function fetchLocal($path)
    {
        return json_decode(file_get_contents(storage_path("/data/jfm/$path")), true);
    }

    public function sync()
    {
        if (!file_exists(storage_path('data/jfm/languages'))) {
            mkdir(storage_path('data/jfm/languages'), 0777, true);
        }
        if (!file_exists(storage_path('data/jfm/feature-films'))) {
            mkdir(storage_path('data/jfm/feature-films'), 0777, true);
        }

        $this->syncLanguages();
        $this->syncTypes();
    }

    private function syncTypes()
    {
        $media_components = $this->fetch('media-components');
        foreach ($media_components->mediaComponents as $component) {
            $output[$component->subType][$component->mediaComponentId] = $component->title;
        }
        file_put_contents(storage_path('/data/jfm/types.json'), json_encode(collect($output), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private function syncLanguages()
    {
        $languages = collect($this->fetch('media-languages')->mediaLanguages)->pluck('languageId', 'iso3');
        file_put_contents(storage_path('/data/jfm/languages.json'), json_encode(collect($languages), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private function getIdReferences() : array
    {
        return ArclightService::getIdReferences();
    }
}
