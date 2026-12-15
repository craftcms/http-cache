<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Middleware\CollectCacheDependencies;
use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    config(['http-cache.shared_cache_control' => [
        'header' => 'CDN-Cache-Control',
        'default_max_age' => 31_536_000,
        'default_stale_while_revalidate' => 3600,
    ]]);
    Carbon::setTestNow('2026-12-15 12:00:00 UTC');

    // Serves `/page` with the given response, after the closure, if any, expires the page's dependencies.
    $this->page = function (Closure $response, ?int $expiry = null): void {
        Route::middleware(CollectCacheDependencies::class)->match(['GET', 'HEAD', 'POST'], '/page', function () use ($response, $expiry) {
            if ($expiry !== null) {
                CacheDependencyCollector::addExpiryDate(now()->addSeconds($expiry));
            }

            return $response(new Response('page'));
        });
    };
});

afterEach(fn () => Carbon::setTestNow());

it('sends nothing without a header', function () {
    config(['http-cache.shared_cache_control.header' => null]);
    ($this->page)(fn (Response $r) => $r);

    $this->get('/page')->assertHeaderMissing('CDN-Cache-Control');
});

it('gives pages without a policy the default, capped at the earliest expiry', function (?int $expiry) {
    ($this->page)(fn (Response $r) => $r, $expiry);

    $this->get('/page')
        ->assertHeader('CDN-Cache-Control', 'max-age='.($expiry ?? 31_536_000).', public, stale-while-revalidate=3600')
        ->assertHeader('Cache-Control', 'no-cache, private');
})->with([null, 90]);

it('sends no-store when there is no default for pages without a policy', function () {
    config(['http-cache.shared_cache_control.default_max_age' => null]);
    ($this->page)(fn (Response $r) => $r);

    $this->get('/page')->assertHeader('CDN-Cache-Control', 'no-store');
});

it('uses the page’s own lifetime, capped at the earliest expiry', function (Closure $policy, ?int $expiry, string $expected) {
    ($this->page)($policy, $expiry);

    $this->get('/page')->assertHeader('CDN-Cache-Control', $expected);
})->with([
    'max-age' => [fn () => new Response('page', headers: ['Cache-Control' => 'public, max-age=600']), 900, 'max-age=600, public'],
    'max-age capped' => [fn () => new Response('page', headers: ['Cache-Control' => 'public, max-age=600']), 90, 'max-age=90, public'],
    's-maxage' => [
        fn (Response $r) => new Response('page', headers: ['Cache-Control' => 'public, max-age=60, s-maxage=600, stale-if-error=30']),
        null,
        'max-age=600, public, stale-if-error=30',
    ],
    'own CDN-Cache-Control' => [fn () => new Response('page', headers: ['CDN-Cache-Control' => 'max-age=600']), null, 'max-age=600, public'],
    'own CDN-Cache-Control capped' => [fn () => new Response('page', headers: ['CDN-Cache-Control' => 'max-age=600']), 90, 'max-age=90, public'],
]);

it('sends no-store for responses a shared cache mustn’t store', function (Closure $policy) {
    ($this->page)(function (Response $r) use ($policy) {
        $r->headers->set('CDN-Cache-Control', 'public, max-age=600');
        $policy($r);

        return $r;
    });

    $this->get('/page')->assertHeader('CDN-Cache-Control', 'no-store');
})->with([
    // The cache mustn't fall back to the `Cache-Control` the page sent browsers.
    'own no-store' => fn (Response $r) => $r->setPublic()->setMaxAge(600)->headers->set('CDN-Cache-Control', 'no-store'),
    'own private' => fn (Response $r) => $r->setPublic()->setMaxAge(600)->headers->set('CDN-Cache-Control', 'private'),
    'no-store' => fn (Response $r) => $r->headers->set('Cache-Control', 'public, no-store, max-age=60'),
    'no-cache' => fn (Response $r) => $r->headers->set('Cache-Control', 'public, no-cache, max-age=60'),
    'private' => fn (Response $r) => $r->setPrivate()->setMaxAge(60),
    'Set-Cookie' => fn (Response $r) => $r->headers->setCookie(new Cookie('preference', 'dark')),
]);

it('doesn’t give actions or Authorization requests the default', function (string $uri, array $headers) {
    Route::get($uri, fn () => response('page'));

    $this->get($uri, $headers)->assertHeader('CDN-Cache-Control', 'no-store');
})->with([
    'Authorization' => ['/page', ['Authorization' => 'Bearer x']],
    'action' => ['/actions/foo/bar', []],
]);

it('keeps the lifetime an action sets itself', function () {
    Route::get('/actions/foo/bar', fn () => response('page')->setPublic()->setMaxAge(60));

    $this->get('/actions/foo/bar')->assertHeader('CDN-Cache-Control', 'max-age=60, public');
});

it('treats unsafe methods as uncacheable and leaves error responses alone', function (string $method, int $status, ?string $expected) {
    ($this->page)(fn (Response $r) => $r->setStatusCode($status));

    $response = $this->call($method, '/page');

    expect($response->headers->get('CDN-Cache-Control'))->toBe($expected);
})->with([['POST', 200, 'no-store'], ['GET', 404, null]]);
