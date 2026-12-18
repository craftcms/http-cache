# HTTP Cache for Craft CMS

Purges CDNs and caching proxies when Craft content changes, and sends response tags to caches that read them.

Craft collects element dependencies and custom tags added with `CacheDependencyCollector::addTags()` on GET and HEAD requests, including control panel requests.

Routes in the `craft` group collect dependencies by default. Other Laravel routes can opt in with `->middleware(CollectCacheDependencies::class)`.

This package handles:

- **Clients:** named FOSHttpCache clients (Varnish, Fastly, Cloudflare, or your own through `HttpCache::extend()`) in `config/http-cache.php`, sent through Laravel's HTTP client.
- **Tag header:** sends the response's tags from Craft's `ResponseCacheability::getTags()` in the header your `tags.formatter` sets.
- **Invalidation:** invalidates tagged pages on every client that supports tags when Craft invalidates cache tags, such as when an element is saved.

It plays the role [FOSHttpCacheBundle](https://github.com/FriendsOfSymfony/FOSHttpCacheBundle) plays for Symfony, built on the [FOSHttpCache](https://github.com/FriendsOfSymfony/FOSHttpCache) library.

## Installation

```sh
composer require craftcms/http-cache
php artisan vendor:publish --tag=http-cache-config
```

## Drivers

A driver, such as a CDN integration or a static cache, builds on these:

- `HttpCache::invalidator()` queues invalidations by tag or URL for a client; `HttpCache::extend()` registers a driver. Queued invalidations are sent once with `HttpCache::sendInvalidations()`, after each request, console command and queued job.
- When Craft saves an element or a plugin calls `CacheInvalidator::invalidateTags('nav')`, this package sends the affected tags to the default client and every configured client that supports tag invalidation. List any non-default client registered with `extend()` in `http-cache.clients`, for example `'static-cache' => []`.
- Craft's `CraftCms\Cms\Http\ResponseCacheability` gives the response's tags (`getTags()`) and earliest expiry date (`getExpiryDate()`), for drivers that keep their own index. Check its `isCacheable()` before storing a response or adding your own shared-cache header, such as `CDN-Cache-Control`, so `no-store`, `no-cache`, `private`, expired and cookie-setting responses don't get one.
- To give responses a default lifetime, add it on the way in with `ResponseHeaders::cacheControl(default: true)->setPublic()->setSharedMaxAge(3600)`. Craft applies it only to successful responses with no `Cache-Control` or `Expires` header of their own, never to requests with an `Authorization` header, and caps it at the earliest expiry date. On the way out, read the lifetime with `$response->getMaxAge()` after `isCacheable()`.
- Craft adds no default of its own for action routes, so your default applies to them too. Action responses still set the session cookie, which `isCacheable()` rejects, so a driver that checks it before caching is safe. A driver that wants to skip every action anyway can check `$request->isActionRequest()` before adding its default. Control panel routes get `no-store, private` by default.

## Testing a plugin that uses it

Testbench doesn't run package discovery, so register the provider in your plugin's test case:

```php
protected function getPackageProviders($app): array
{
    return [...parent::getPackageProviders($app), \CraftCms\HttpCache\HttpCacheServiceProvider::class];
}
```

Invalidations queued while setting up a test, such as by saving entries, are sent when the next request in the test terminates, which can clear a page that request just cached. Call `HttpCache::sendInvalidations()` at the end of your setup.
