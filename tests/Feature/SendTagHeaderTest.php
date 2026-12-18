<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\Middleware\CollectCacheDependencies;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use FOS\HttpCache\TagHeaderFormatter\CommaSeparatedTagHeaderFormatter;
use Illuminate\Support\Facades\Route;

use function CraftCms\Cms\renderString;

beforeEach(function () {
    config([
        'http-cache.tags.formatter' => CommaSeparatedTagHeaderFormatter::class,
        'http-cache.tags.formatter_options' => ['headerName' => 'Cache-Tag'],
    ]);
});

it('sends element tags and tags added in PHP and Twig', function () {
    Route::middleware(CollectCacheDependencies::class)->get('/page', function () {
        Entry::find()->id(123)->one();
        CacheDependencyCollector::addTags('from-php');

        return response(renderString("{% do CacheDependencyCollector.addTags('from-twig') %}ok"));
    });

    $tags = explode(',', (string) $this->get('/page')->assertOk()->headers->get('Cache-Tag'));

    expect($tags)->toContain('element::'.Entry::class, 'element::123', 'from-php', 'from-twig');
});

it('leaves routes outside the craft group untagged unless they opt in', function () {
    Route::get('/host', function () {
        CacheDependencyCollector::addTags('host');

        return response('ok');
    });

    $this->get('/host')->assertOk()->assertHeaderMissing('Cache-Tag');
});

it('uses the configured formatter', function () {
    config(['http-cache.tags.formatter_options' => ['headerName' => 'Surrogate-Key', 'glue' => ' ']]);

    Route::middleware(CollectCacheDependencies::class)->get('/page', function () {
        CacheDependencyCollector::addTags(['a', 'b']);

        return response('ok', headers: ['Surrogate-Key' => 'existing']);
    });

    expect($this->get('/page')->headers->all('surrogate-key'))->toBe(['existing', 'a b']);
});

it('skips requests without collection and unsuccessful responses', function (string $method, string $uri, int $status) {
    Route::middleware(CollectCacheDependencies::class)->match(['GET', 'HEAD', 'POST'], $uri, function () use ($status) {
        CacheDependencyCollector::addTags('page');

        return response('ok', $status);
    });

    $this->call($method, $uri)->assertStatus($status)->assertHeaderMissing('Cache-Tag');
})->with([
    'POST' => ['POST', '/page', 200],
    'not found' => ['GET', '/page', 404],
    'server error' => ['GET', '/page', 500],
]);

it('sends the tags of GET requests to actions and the control panel', function (string $uri) {
    $uri = $uri === 'cp' ? '/'.Cms::config()->cpTrigger.'/page' : $uri;

    Route::middleware(CollectCacheDependencies::class)->get($uri, function () {
        CacheDependencyCollector::addTags('page');

        return response('ok');
    });

    $this->get($uri)->assertOk()->assertHeader('Cache-Tag', 'page');
})->with([
    'action' => ['/actions/foo/bar'],
    'control panel' => ['cp'],
]);

it('sends no tag header without a formatter', function () {
    config(['http-cache.tags.formatter' => null]);

    $tags = null;
    Route::middleware(CollectCacheDependencies::class)->get('/page', function () use (&$tags) {
        CacheDependencyCollector::addTags('page');
        $tags = app(ResponseCacheability::class)->getTags();

        return response('ok');
    });

    $this->get('/page')->assertOk()->assertHeaderMissing('Cache-Tag');
    expect($tags)->toBe(['page']);
});
