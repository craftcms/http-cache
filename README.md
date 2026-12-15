# HTTP Cache for Craft CMS

Purges CDNs and caching proxies when Craft content changes, and sends response tags to caches that read them.

Craft collects element dependencies and custom tags added with `CacheDependencyCollector::addTags()` on GET and HEAD requests outside the control panel.

Routes in the `craft` group collect dependencies by default. Other Laravel routes can opt in with `->middleware(CollectCacheDependencies::class)`.

This package handles:

- **Clients:** named FOSHttpCache clients (Varnish, Fastly, Cloudflare, or your own through `HttpCache::extend()`) in `config/http-cache.php`, sent through Laravel's HTTP client.
- **Tag header:** sends the response's tags from Craft's `ResponseCacheability::getTags()` in the header your `tags.formatter` sets.
- **Shared cache lifetime:** with `shared_cache_control.header` set, such as to `CDN-Cache-Control`, tells a CDN how long it may store each response: the page's own lifetime, or `default_max_age` for pages without one, capped at the earliest collected expiry. Responses a shared cache mustn't store get `no-store`.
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
- Craft's `CraftCms\Cms\Http\ResponseCacheability` gives the response's tags (`getTags()`) and earliest expiry date (`getExpiryDate()`), for drivers that keep their own index or lifetime. Check its `isCacheable()` before storing a response or adding your own shared-cache header, such as `CDN-Cache-Control`, so `no-store`, `no-cache`, `private`, expired and cookie-setting responses don't get one.

## Testing a plugin that uses it

Testbench doesn't run package discovery, so register the provider in your plugin's test case:

```php
protected function getPackageProviders($app): array
{
    return [...parent::getPackageProviders($app), \CraftCms\HttpCache\HttpCacheServiceProvider::class];
}
```

Invalidations queued while setting up a test, such as by saving entries, are sent when the next request in the test terminates, which can clear a page that request just cached. Call `HttpCache::sendInvalidations()` at the end of your setup.
