# HTTP Cache for Craft CMS

Sends cache tag headers and purges CDNs and caching proxies when Craft content changes. Built on [FOSHttpCache](https://github.com/FriendsOfSymfony/FOSHttpCache), like [FOSHttpCacheBundle](https://github.com/FriendsOfSymfony/FOSHttpCacheBundle) for Symfony.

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

- **Tags.** Craft collects tags on GET and HEAD requests to routes in the `craft` group. Other routes opt in with `->middleware(CollectCacheDependencies::class)`. `SendTagHeader` sends them in the header `tags.formatter` sets; with no formatter, no header.
- **Purging.** When Craft invalidates tags, such as on an element save or `CacheInvalidator::invalidateTags('nav')`, they go to the default client and every client in `clients` that can invalidate by tag. Drafts and revisions are skipped. Purges are sent once, after each request, console command and queued job.

## Writing a driver

- Register a client with `HttpCache::extend()`, and list it in `http-cache.clients` (for example `'static-cache' => []`) to receive tag purges. `HttpCache::invalidator()` holds invalidations by tag or URL until `HttpCache::sendInvalidations()`.
- Before storing a response or adding a shared-cache header such as `CDN-Cache-Control`, check Craft's `ResponseCacheability::isCacheable()`. It rejects `no-store`, `no-cache`, `private`, expired and cookie-setting responses. `getTags()` and `getExpiryDate()` give the response's tags and earliest expiry, for drivers with their own index.
- For a default lifetime, add it on the way in with `ResponseHeaders::cacheControl(default: true)->setPublic()->setSharedMaxAge(3600)`. Craft applies it only to successful responses with no `Cache-Control` or `Expires` header of their own, never to requests with an `Authorization` header, and caps it at the earliest expiry. On the way out, read `$response->getMaxAge()` after `isCacheable()`.
- Action routes get your default too. Most action responses set the session cookie, which `isCacheable()` rejects. To skip every action anyway, check `$request->isActionRequest()` before adding the default. Control panel routes default to `no-store, private`.

## Testing a plugin that uses it

Testbench skips package discovery, so register the provider:

```php
protected function getPackageProviders($app): array
{
    return [...parent::getPackageProviders($app), \CraftCms\HttpCache\HttpCacheServiceProvider::class];
}
```

Invalidations from test setup, such as saving entries, are sent when the next request terminates and can clear the page it just cached. Call `HttpCache::sendInvalidations()` at the end of setup.
