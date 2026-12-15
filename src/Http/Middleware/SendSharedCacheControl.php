<?php

declare(strict_types=1);

namespace CraftCms\HttpCache\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\ResponseCacheability;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells a shared cache, such as a CDN, how long it may store a response, in the header set by
 * `shared_cache_control.header`, such as `CDN-Cache-Control` (RFC 9213). Without a header, this middleware does nothing.
 *
 * The lifetime comes from a shared-cache header the page set itself, or else its `s-maxage`, `max-age` or `Expires`,
 * with `stale-while-revalidate` and `stale-if-error`. Pages that set no cache policy of their own get
 * `shared_cache_control.default_max_age`, if it's set, except actions and responses to `Authorization` requests.
 * Every lifetime is capped at the earliest collected expiry. The page's `Cache-Control` header isn't changed.
 *
 * Responses that {@see ResponseCacheability::isCacheable()} rejects, such as `no-store`, `no-cache` or `private`
 * responses and responses that set cookies, get `no-store`, so the cache doesn't fall back to a public `Cache-Control`
 * meant for browsers. Other unsuccessful responses get no header.
 */
readonly class SendSharedCacheControl
{
    private const array RESTRICTIONS = ['no-store', 'no-cache', 'private'];

    private const array DIRECTIVES = ['stale-while-revalidate', 'stale-if-error'];

    public function __construct(
        private ResponseCacheability $cacheability,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);
        $header = config('http-cache.shared_cache_control.header');

        if (! is_string($header) || ! $response instanceof Response) {
            return $response;
        }

        $policy = $this->policy($request, $response, $header);

        if ($policy === null || ! $this->cacheability->isCacheable($policy)) {
            $response->headers->set($header, 'no-store');
        } elseif ($response->isSuccessful()) {
            $response->headers->set($header, $this->directives($policy));
        }

        return $response;
    }

    /**
     * The response as the shared cache would store it, or null if it may not store it.
     *
     * That's a copy with the page's shared-cache header as its `Cache-Control`, or with the default lifetime if it set
     * no cache policy of its own. Otherwise it's the response itself.
     */
    private function policy(Request $request, Response $response, string $header): ?Response
    {
        // Symfony reports `no-cache, private` for responses without a policy. Adding `public` to a copy leaves only the
        // directives the response set itself.
        $explicit = clone $response->headers;
        $explicit->addCacheControlDirective('public');

        if (array_any(self::RESTRICTIONS, $explicit->hasCacheControlDirective(...))) {
            return null;
        }

        $own = $response->headers->get($header);

        if ($own !== null) {
            // It's for shared caches, so Symfony's `private` default doesn't apply.
            $directives = new HeaderBag(['Cache-Control' => $own]);

            if (! $directives->hasCacheControlDirective('private')) {
                $directives->addCacheControlDirective('public');
            }

            $policy = clone $response;
            $policy->headers->set('Cache-Control', $directives->get('Cache-Control'));

            return $policy;
        }

        if ($response->getMaxAge() !== null) {
            return $response;
        }

        $maxAge = config('http-cache.shared_cache_control.default_max_age');

        // Responses to `Authorization` requests may only be stored when they say so themselves (RFC 9111 §3.5). Action
        // responses can be personal without setting a cookie, so they only get a lifetime they set themselves too.
        // `request()` is the request after Craft rewrote it, such as for an action on a site with a base path.
        if ($maxAge === null || $request->headers->has('Authorization') || request()->isActionRequest()) {
            return null;
        }

        $policy = clone $response;
        $policy->setPublic()->setSharedMaxAge((int) $maxAge);
        $staleWhileRevalidate = config('http-cache.shared_cache_control.default_stale_while_revalidate');

        if ($staleWhileRevalidate !== null && ! $policy->headers->hasCacheControlDirective('stale-while-revalidate')) {
            $policy->setStaleWhileRevalidate((int) $staleWhileRevalidate);
        }

        return $policy;
    }

    private function directives(Response $policy): string
    {
        $maxAge = (int) $policy->getMaxAge();
        $expiry = $this->cacheability->getExpiryDate();

        if ($expiry !== null) {
            $maxAge = min($maxAge, $expiry->getTimestamp() - now()->getTimestamp());
        }

        $directives = new HeaderBag;
        $directives->addCacheControlDirective('public');
        $directives->addCacheControlDirective('max-age', (string) max(0, $maxAge));

        foreach (self::DIRECTIVES as $directive) {
            $value = $policy->headers->getCacheControlDirective($directive);

            if ($value !== null) {
                $directives->addCacheControlDirective($directive, (string) $value);
            }
        }

        return (string) $directives->get('Cache-Control');
    }
}
