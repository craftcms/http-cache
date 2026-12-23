# HTTP Cache for Craft CMS

Sends cache tag headers and purges CDNs and caching proxies when Craft content changes. Built on [FOSHttpCache](https://github.com/FriendsOfSymfony/FOSHttpCache), like [FOSHttpCacheBundle](https://github.com/FriendsOfSymfony/FOSHttpCacheBundle) for Symfony.

## How it works

- **Tags.** Craft collects tags on GET and HEAD requests to routes in the `craft` group. Other routes opt in with `->middleware(CollectCacheDependencies::class)`. `SendTagHeader` sends them in the header `tags.formatter` sets; with no formatter, no header.
- **Purging.** When Craft invalidates tags, such as on an element save or `CacheInvalidator::invalidateTags('nav')`, they go to the default client and every configured client that can invalidate by tag. Drafts and revisions are skipped. Purges are sent once, after each request, console command and queued job.

## Installation

```sh
composer require craftcms/http-cache
php artisan vendor:publish --tag=http-cache-config
```

## Configuration

`config/http-cache.php` names the clients (`varnish`, `fastly`, `cloudflare`, or one registered with `HttpCache::extend()`) and the tag header format:

```php
return [
    'default' => 'site',
    'clients' => [
        'site' => [
            'driver' => 'fastly',
            'service_identifier' => env('FASTLY_SERVICE'),
            'authentication_token' => env('FASTLY_TOKEN'),
        ],
    ],
    'tags' => [
        'formatter' => \FOS\HttpCache\TagHeaderFormatter\CommaSeparatedTagHeaderFormatter::class,
        'formatter_options' => ['headerName' => 'Surrogate-Key', 'glue' => ' '],
    ],
];
```

## Drivers

A driver, such as a CDN integration or a static cache, registers a purge client and decides what to store:

```php
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\HttpCache\Facades\HttpCache;

// In a service provider. `MyCdnClient` is a FOSHttpCache `ProxyClient`; implement
// `TagCapable` to receive tag purges. List it in `http-cache.clients` ('my-cdn' => [])
// or make it `default`.
HttpCache::extend('my-cdn', fn ($app, array $config) => new MyCdnClient($config));

// Global middleware, outside Craft's route middleware.
class CacheResponse
{
    public function __construct(private ResponseCacheability $cacheability) {}

    public function handle($request, Closure $next)
    {
        // A default lifetime for responses that set no `Cache-Control` or `Expires`.
        // Craft skips `Authorization` requests and caps it at the earliest expiry.
        ResponseHeaders::cacheControl(default: true)->setPublic()->setSharedMaxAge(3600);

        $response = $next($request);

        // isCacheable() rejects `no-store`, `no-cache`, `private`, expired and cookie-setting responses.
        $maxAge = $response->getMaxAge();
        if ($maxAge !== null && $this->cacheability->isCacheable($response)) {
            $response->headers->set('CDN-Cache-Control', "max-age=$maxAge");
            // Drivers with their own index: $this->cacheability->getTags(), getExpiryDate()
        }

        return $response;
    }
}
```

Action routes get the default too. Most action responses set the session cookie, so `isCacheable()` rejects them; to skip every action, check `$request->isActionRequest()` before adding the default. Control panel routes default to `no-store, private`.

To purge outside of Craft's tag invalidation, use `HttpCache::invalidator('my-cdn')->invalidateTags([...])` or `->invalidatePath()`. Purges are sent after each request, command and job, or with `HttpCache::sendInvalidations()`.

## Testing a plugin that uses it

Testbench skips package discovery, so register the provider:

```php
protected function getPackageProviders($app): array
{
    return [...parent::getPackageProviders($app), \CraftCms\HttpCache\HttpCacheServiceProvider::class];
}
```

Saving entries in test setup queues purges, which are only sent when a request ends, so they'd go out after your test's first request and could purge the page it just cached. Call `HttpCache::sendInvalidations()` at the end of setup to send them first.
