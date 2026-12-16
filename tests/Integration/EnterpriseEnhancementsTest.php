<?php

declare(strict_types=1);

use GeneaLabs\LaravelModelCaching\Cache\ModelCacheRepository;
use GeneaLabs\LaravelModelCaching\Facades\ModelCache;
use GeneaLabs\LaravelModelCaching\Http\Middleware\BypassModelCacheMiddleware;
use GeneaLabs\LaravelModelCaching\Tests\Fixtures\Author;
use GeneaLabs\LaravelModelCaching\Tests\Fixtures\AuthorWithIgnoredColumns;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    ModelCache::resetStats();
    ModelCache::flushL1();
    ModelCache::enable();
    config([
        'laravel-model-caching.excluded-paths' => [],
        'laravel-model-caching.l1-memory' => true,
        'laravel-model-caching.l1-max-entries' => 500,
        'laravel-model-caching.compression-threshold' => 4_096,
        'laravel-model-caching.stampede-lock-seconds' => 0,
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    ModelCache::enable();
    DB::purge('testing');
    DB::disconnect('testing');
    gc_collect_cycles();
});

test('l1 memory caches repeated repository reads and evicts on invalidation', function () {
    useArrayModelCacheStore();
    ModelCache::resetStats();
    $repository = ModelCacheRepository::make();

    $calls = 0;
    $first = $repository->rememberForever('l1-key', ['tag-a'], function () use (&$calls) {
        $calls++;

        return ['ok' => true];
    });
    $second = $repository->rememberForever('l1-key', ['tag-a'], function () use (&$calls) {
        $calls++;

        return ['ok' => false];
    });

    expect($calls)->toBe(1)
        ->and($first)->toBe(['ok' => true])
        ->and($second)->toBe(['ok' => true])
        ->and(ModelCache::stats()['l1_hits'])->toBe(1);

    $repository->invalidateTags(['tag-a']);

    $third = $repository->rememberForever('l1-key', ['tag-a'], function () use (&$calls) {
        $calls++;

        return ['ok' => 'recomputed'];
    });

    expect($calls)->toBe(2)
        ->and($third)->toBe(['ok' => 'recomputed']);
});

test('l1 cache honors ttl expiry', function () {
    useArrayModelCacheStore();
    Carbon::setTestNow(Carbon::create(2_026, 12, 16, 12, 0, 0));
    $repository = ModelCacheRepository::make();

    $calls = 0;
    $repository->remember('ttl-l1-key', ['tag-ttl'], 30, function () use (&$calls) {
        $calls++;

        return 'v1';
    });
    $repository->remember('ttl-l1-key', ['tag-ttl'], 30, function () use (&$calls) {
        $calls++;

        return 'v2';
    });
    expect($calls)->toBe(1);

    Carbon::setTestNow(Carbon::create(2_026, 12, 16, 12, 0, 31));
    $afterExpiry = $repository->remember('ttl-l1-key', ['tag-ttl'], 30, function () use (&$calls) {
        $calls++;

        return 'v3';
    });

    expect($calls)->toBe(2)
        ->and($afterExpiry)->toBe('v3');
});

test('large payloads are compressed transparently and decoded back accurately', function () {
    useArrayModelCacheStore();
    ModelCache::resetStats();
    config(['laravel-model-caching.compression-threshold' => 128]);
    $repository = ModelCacheRepository::make();

    $largeText = str_repeat('nlk-partswift-product-description-', 40);
    $repository->forever('compressed-key', ['html' => $largeText], ['tag-gz']);

    $rawStored = app('cache')->store('ttl-array')->tags(['tag-gz'])->get('compressed-key');
    ModelCache::flushL1();
    $decoded = $repository->get('compressed-key', ['tag-gz']);

    expect($rawStored)->toStartWith(ModelCacheRepository::COMPRESSED_VALUE_PREFIX)
        ->and($decoded)->toBe(['html' => $largeText])
        ->and(ModelCache::stats()['compressed_writes'])->toBe(1)
        ->and(ModelCache::stats()['bytes_saved'])->toBeGreaterThan(0);
});

test('stampede lock guard executes remember safely', function () {
    useArrayModelCacheStore();
    config(['laravel-model-caching.stampede-lock-seconds' => 5]);
    $repository = ModelCacheRepository::make();

    $value = $repository->remember('stampede-key', ['tag-lock'], 60, fn () => 'locked-value');

    expect($value)->toBe('locked-value');
});

test('checkout and order paths bypass model caching via excluded paths and middleware', function () {
    useArrayModelCacheStore();
    config(['laravel-model-caching.excluded-paths' => ['sepet*', 'odeme*', 'siparis*']]);

    app()->instance('request', Request::create('/odeme/tamamla', 'POST'));
    expect((new Author)->isCachable())->toBeFalse();

    app()->instance('request', Request::create('/u/123/urun.html', 'GET'));
    expect((new Author)->isCachable())->toBeTrue();

    $middleware = new BypassModelCacheMiddleware;
    $insideState = null;
    $middleware->handle(Request::create('/siparis/onay', 'POST'), function () use (&$insideState) {
        $insideState = (new Author)->isCachable();

        return 'ok';
    });

    expect($insideState)->toBeFalse()
        ->and((new Author)->isCachable())->toBeTrue();
});

test('updating only ignored columns skips cache invalidation while real column changes flush', function () {
    useArrayModelCacheStore();

    $instance = AuthorWithIgnoredColumns::query()->orderBy('id')->first();
    $initialInvalidations = ModelCache::stats()['invalidations'];

    $instance->name = 'ignored-counter-change-' . uniqid();
    $instance->save();

    expect(ModelCache::stats()['invalidations'])->toBe($initialInvalidations);

    $instance->email = 'real-change-' . uniqid() . '@example.com';
    $instance->save();

    expect(ModelCache::stats()['invalidations'])->toBeGreaterThan($initialInvalidations);
});
