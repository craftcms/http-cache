<?php

declare(strict_types=1);

namespace CraftCms\HttpCache\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\ResponseCacheability;
use FOS\HttpCache\TagHeaderFormatter\TagHeaderFormatter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends the response's tags in the header set by `tags.formatter`, for caches that read one.
 *
 * Only successful responses get the header. Craft decides which requests have tags: it collects them for GET and HEAD
 * requests outside the control panel, and other responses have none. Without a formatter, it does nothing.
 */
readonly class SendTagHeader
{
    public function __construct(
        private ResponseCacheability $cacheability,
        private ?TagHeaderFormatter $formatter = null,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        if (
            $this->formatter === null
            || ! $response instanceof Response
            || ! $response->isSuccessful()
        ) {
            return $response;
        }

        $tags = $this->cacheability->getTags();

        if ($tags !== []) {
            $response->headers->set(
                $this->formatter->getTagsHeaderName(),
                $this->formatter->getTagsHeaderValue($tags),
                false,
            );
        }

        return $response;
    }
}
