<?php

namespace Loupekit\Loupe\Http\Controllers\Concerns;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Conditional GETs for the endpoints the widget polls.
 *
 * The widget re-reads the page's comments and the inbox every few seconds while its tab is visible. Most of
 * those reads return exactly what the tab already has, yet each one loaded and serialized every row. Here the
 * response carries an ETag built from a cheap marker of the data (counts and the newest timestamps of the same
 * filtered query), and `Cache-Control: private, no-cache` makes the browser revalidate it on every poll. When
 * the marker is unchanged the answer is an empty 304 and the rows are never loaded; the browser hands the
 * cached body back to fetch(), so the SDK needs no change.
 *
 * The ETag also carries the current minute. A change the marker cannot see (a raw query-builder write that
 * leaves the timestamps alone) therefore still reaches the widget within a minute, with a full read at most
 * once a minute per tab instead of on every poll.
 */
trait ConditionalReads
{
    /**
     * @param  array<int|string, mixed>  $marker  cheap facts that change whenever the body would
     * @param  Closure(): mixed  $body  builds the response data; only called when the client is stale
     */
    protected function conditionalJson(Request $request, array $marker, Closure $body): JsonResponse
    {
        $response = new JsonResponse;
        $response->setEtag(sha1(json_encode([
            $request->fullUrl(),
            $marker,
            intdiv(Carbon::now()->getTimestamp(), 60),
        ]) ?: ''));
        $response->headers->set('Cache-Control', 'private, no-cache');

        if ($response->isNotModified($request)) {
            return $response;
        }

        return $response->setData($body());
    }
}
