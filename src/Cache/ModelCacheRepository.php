<?php

declare(strict_types=1);

namespace GeneaLabs\LaravelModelCaching\Cache;

use DateInterval;
use DateTimeInterface;
use Illuminate\Cache\DynamoDbStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\RedisTagSet;
use Illuminate\Cache\Repository;
use Illuminate\Cache\TaggableStore;
use Illuminate\Cache\TaggedCache;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Predis\ClientInterface;
use Predis\Command\Processor\KeyPrefixProcessor;
use RuntimeException;
use Throwable;

class ModelCacheRepository
{
    protected const DYNAMODB_NAMESPACE_PREFIX = 'genealabs:laravel-model-caching:dynamodb:v1:';
    protected const KEY_PREFIX = 'genealabs:laravel-model-caching:';
    public const SERIALIZED_VALUE_PREFIX = 'genealabs:lmc:v1:serialized:';
    public const COMPRESSED_VALUE_PREFIX = 'genealabs:lmc:v1:gz:';

    /** @var array<int, array<string, array{raw: string, expires_at: ?int, tags: array<int, string>}>> */
    protected static array $l1Cache = [];

    /** @var array<string, int> */
    protected static array $stats = [
        'hits' => 0,
        'l1_hits' => 0,
        'misses' => 0,
        'writes' => 0,
        'invalidations' => 0,
        'compressed_writes' => 0,
        'bytes_saved' => 0,
    ];

    public function __construct(
        protected Repository $repository,
        protected bool $usesDynamoDb = false,
    ) {}

    /** @return array<string, int> */
    public static function stats(): array
    {
        return static::$stats;
    }

    public static function resetStats(): void
    {
        static::$stats = [
            'hits' => 0,
            'l1_hits' => 0,
            'misses' => 0,
            'writes' => 0,
            'invalidations' => 0,
            'compressed_writes' => 0,
            'bytes_saved' => 0,
        ];
    }

    public static function flushL1(): void
    {
        static::$l1Cache = [];
    }

    public static function make(): static
    {
        $container = Container::getInstance();
        $cache = $container->make('cache');
        $config = $container->make('config');
        $storeName = $config->get('laravel-model-caching.store');
        $repository = $storeName
            ? $cache->store($storeName)
            : $cache->store();
        $driver = $storeName
            ? $config->get("cache.stores.{$storeName}.driver")
            : $config->get('cache.default');
        $usesDynamoDb = $driver === 'dynamodb';

        if (
            ! $usesDynamoDb
            && class_exists('\Illuminate\Cache\DynamoDbStore')
        ) {
            $usesDynamoDb = $repository->getStore() instanceof DynamoDbStore;
        }

        return new static($repository, $usesDynamoDb);
    }

    public function usesDynamoDb(): bool
    {
        return $this->usesDynamoDb;
    }

    public function get(string $key, array $tags = [], bool $hash = false): mixed
    {
        $itemKey = $this->itemKey(key: $key, tags: $tags, hash: $hash);
        $l1Hit = $this->getFromL1($itemKey, $tags);

        if ($l1Hit !== null) {
            static::$stats['hits']++;
            static::$stats['l1_hits']++;

            return $this->unwrap(cached: $l1Hit);
        }

        $cached = $this->repositoryFor(tags: $tags)->get(key: $itemKey);

        if ($cached === null) {
            static::$stats['misses']++;

            return null;
        }

        static::$stats['hits']++;

        if (is_string($cached)) {
            $this->putInL1($itemKey, $tags, $cached, null);
        }

        return $this->unwrap(cached: $cached);
    }

    public function remember(
        string $key,
        array $tags,
        DateTimeInterface|DateInterval|int $ttl,
        callable $callback,
        bool $hash = false,
    ): mixed {
        $itemKey = $this->itemKey(key: $key, tags: $tags, hash: $hash);
        $l1Hit = $this->getFromL1($itemKey, $tags);

        if ($l1Hit !== null) {
            static::$stats['hits']++;
            static::$stats['l1_hits']++;

            return $this->unwrap(cached: $l1Hit);
        }

        $repo = $this->repositoryFor(tags: $tags);
        $expiresAt = $this->ttlToTimestamp($ttl);
        $existing = $repo->get(key: $itemKey);

        if ($existing !== null) {
            static::$stats['hits']++;

            if (is_string($existing)) {
                $this->putInL1($itemKey, $tags, $existing, $expiresAt);
            }

            return $this->unwrap(cached: $existing);
        }

        $computed = false;
        $computedValue = null;

        $encode = function () use ($callback, $itemKey, $tags, $expiresAt, &$computed, &$computedValue): string {
            $computed = true;
            $computedValue = $callback();
            $encoded = $this->encodePayload($computedValue);
            static::$stats['misses']++;
            static::$stats['writes']++;
            $this->putInL1($itemKey, $tags, $encoded, $expiresAt);

            return $encoded;
        };

        $cached = $this->withStampedeLock($itemKey, function () use ($repo, $itemKey, $ttl, $tags, $expiresAt, $encode): mixed {
            $rechecked = $repo->get(key: $itemKey);

            if ($rechecked !== null) {
                static::$stats['hits']++;

                if (is_string($rechecked)) {
                    $this->putInL1($itemKey, $tags, $rechecked, $expiresAt);
                }

                return $rechecked;
            }

            return $repo->remember(
                key: $itemKey,
                ttl: $ttl,
                callback: $encode,
            );
        });

        if ($computed) {
            return $computedValue;
        }

        if (! $this->stampedeLockSeconds()) {
            static::$stats['hits']++;
        }

        if (is_string($cached)) {
            $this->putInL1($itemKey, $tags, $cached, $expiresAt);
        }

        return $this->unwrap(cached: $cached);
    }

    public function rememberForever(
        string $key,
        array $tags,
        callable $callback,
        bool $hash = false,
    ): mixed {
        $itemKey = $this->itemKey(key: $key, tags: $tags, hash: $hash);
        $l1Hit = $this->getFromL1($itemKey, $tags);

        if ($l1Hit !== null) {
            static::$stats['hits']++;
            static::$stats['l1_hits']++;

            return $this->unwrap(cached: $l1Hit);
        }

        $repo = $this->repositoryFor(tags: $tags);
        $existing = $repo->get(key: $itemKey);

        if ($existing !== null) {
            static::$stats['hits']++;

            if (is_string($existing)) {
                $this->putInL1($itemKey, $tags, $existing, null);
            }

            return $this->unwrap(cached: $existing);
        }

        $computed = false;
        $computedValue = null;

        $encode = function () use ($callback, $itemKey, $tags, &$computed, &$computedValue): string {
            $computed = true;
            $computedValue = $callback();
            $encoded = $this->encodePayload($computedValue);
            static::$stats['misses']++;
            static::$stats['writes']++;
            $this->putInL1($itemKey, $tags, $encoded, null);

            return $encoded;
        };

        $cached = $this->withStampedeLock($itemKey, function () use ($repo, $itemKey, $tags, $encode): mixed {
            $rechecked = $repo->get(key: $itemKey);

            if ($rechecked !== null) {
                static::$stats['hits']++;

                if (is_string($rechecked)) {
                    $this->putInL1($itemKey, $tags, $rechecked, null);
                }

                return $rechecked;
            }

            return $repo->rememberForever(
                key: $itemKey,
                callback: $encode,
            );
        });

        if ($computed) {
            return $computedValue;
        }

        if (! $this->stampedeLockSeconds()) {
            static::$stats['hits']++;
        }

        if (is_string($cached)) {
            $this->putInL1($itemKey, $tags, $cached, null);
        }

        return $this->unwrap(cached: $cached);
    }

    protected function encodePayload(mixed $value): string
    {
        $serialized = serialize(value: $value);
        $threshold = $this->compressionThreshold();

        if (
            $threshold > 0
            && strlen($serialized) >= $threshold
            && function_exists('gzencode')
        ) {
            $compressed = gzencode($serialized, 3);

            if (is_string($compressed) && strlen($compressed) < strlen($serialized)) {
                static::$stats['compressed_writes']++;
                static::$stats['bytes_saved'] += strlen($serialized) - strlen($compressed);

                return static::COMPRESSED_VALUE_PREFIX . $compressed;
            }
        }

        return static::SERIALIZED_VALUE_PREFIX . $serialized;
    }

    protected function unwrap(mixed $cached): mixed
    {
        if (! is_string(value: $cached)) {
            return $cached;
        }

        if (str_starts_with(haystack: $cached, needle: static::COMPRESSED_VALUE_PREFIX)) {
            if (! function_exists('gzdecode')) {
                throw new RuntimeException('Cannot decode compressed model cache entry without ext-zlib.');
            }

            $decoded = gzdecode(substr(string: $cached, offset: strlen(string: static::COMPRESSED_VALUE_PREFIX)));

            if ($decoded === false) {
                return null;
            }

            return unserialize(
                data: $decoded,
                options: ["allowed_classes" => true],
            );
        }

        if (! str_starts_with(haystack: $cached, needle: static::SERIALIZED_VALUE_PREFIX)) {
            return $cached;
        }

        return unserialize(
            data: substr(string: $cached, offset: strlen(string: static::SERIALIZED_VALUE_PREFIX)),
            options: ["allowed_classes" => true],
        );
    }

    public function forever(string $key, mixed $value, array $tags = [], bool $hash = false): bool
    {
        $itemKey = $this->itemKey(key: $key, tags: $tags, hash: $hash);
        $encoded = $this->encodePayload($value);
        static::$stats['writes']++;
        $this->putInL1($itemKey, $tags, $encoded, null);

        return $this->repositoryFor(tags: $tags)->forever(
            key: $itemKey,
            value: $encoded,
        );
    }

    public function forget(string $key, array $tags = [], bool $hash = false): bool
    {
        $itemKey = $this->itemKey($key, $tags, $hash);
        $this->forgetFromL1($itemKey, $tags);

        return $this->repositoryFor($tags)->forget($itemKey);
    }

    public function invalidateTags(array $tags): void
    {
        static::$stats['invalidations']++;
        $this->evictL1ByTags($tags);

        if (! $this->usesDynamoDb) {
            $this->flushTaggedCache($this->repositoryFor($tags));

            return;
        }

        collect($this->normalizeTags($tags))
            ->each(function (string $tag): void {
                $this->repository->forever($this->tagVersionKey($tag), $this->freshVersion());
            });
    }

    protected function flushTaggedCache(Repository|TaggedCache $repository): void
    {
        try {
            $repository->flush();
        } catch (Throwable $exception) {
            if (
                ! $repository instanceof TaggedCache
                || ! $this->isCrossSlotException($exception)
            ) {
                throw $exception;
            }

            $this->flushTaggedCacheBySlot($repository);
        }
    }

    protected function isCrossSlotException(Throwable $exception): bool
    {
        return stripos($exception->getMessage(), 'CROSSSLOT') !== false;
    }

    protected function flushTaggedCacheBySlot(TaggedCache $repository): void
    {
        $store = $repository->getStore();

        if (! $store instanceof RedisStore) {
            throw new RuntimeException(
                'Cannot recover from a cross-slot cache flush failure on a '
                . 'non-Redis store.',
            );
        }

        $tags = $repository->getTags();
        $prefix = $store->getPrefix();
        $connection = $store->connection();

        if ($tags instanceof RedisTagSet) {
            $tags->entries()
                ->each(function (string $key) use ($connection, $prefix): void {
                    $connection->del($prefix . $key);
                });
        }

        $tags->flush();
    }

    public function invalidateAll(): void
    {
        static::$stats['invalidations']++;
        unset(static::$l1Cache[$this->storeObjectId()]);

        if ($this->usesDynamoDb) {
            $this->repository->forever($this->globalVersionKey(), $this->freshVersion());

            return;
        }

        $store = $this->repository->getStore();

        if ($store instanceof RedisStore) {
            $this->flushRedisStoreByPrefix($store);

            return;
        }

        $this->repository->flush();
    }

    protected function flushRedisStoreByPrefix(RedisStore $store): void
    {
        $connection = $store->connection();
        $client = $connection->client();

        [$clientPrefix, $restoreClientPrefix] = $this->neutralizeClientPrefix($client);

        try {
            $storePrefix = $clientPrefix . $store->getPrefix();
            $escapedStorePrefix = addcslashes($storePrefix, '*?[]^\\');
            $tagSetPattern = $escapedStorePrefix . 'tag:' . static::KEY_PREFIX . '*:entries';

            foreach ($this->scanRedisKeys($connection, $client, $tagSetPattern) as $tagSetKeys) {
                collect($tagSetKeys)
                    ->each(function (string $tagSetKey) use ($connection, $storePrefix): void {
                        $this->deleteTaggedEntries($connection, $tagSetKey, $storePrefix);
                    });
            }

            $packageKeyPattern = $escapedStorePrefix . '*' . static::KEY_PREFIX . '*';

            foreach ($this->scanRedisKeys($connection, $client, $packageKeyPattern) as $keys) {
                $this->deleteRedisKeys($connection, $keys);
            }
        } finally {
            $restoreClientPrefix();
        }
    }

    protected function scanRedisKeys($connection, object $client, string $pattern): \Generator
    {
        $cursor = $client instanceof ClientInterface ? 0 : null;

        do {
            $result = $connection->scan($cursor, ['match' => $pattern, 'count' => 1_000]);

            if ($result === false) {
                break;
            }

            [$cursor, $keys] = $result;

            if (is_array($keys) && $keys !== []) {
                yield $keys;
            }
        } while ((int) $cursor !== 0);
    }

    protected function deleteTaggedEntries($connection, string $tagSetKey, string $storePrefix): void
    {
        $start = 0;

        do {
            $members = $connection->zrange($tagSetKey, $start, $start + 999);
            $members = is_array($members) ? $members : [];

            if ($members !== []) {
                $this->deleteRedisKeys(
                    $connection,
                    collect($members)
                        ->map(fn (string $member): string => $storePrefix . $member)
                        ->all(),
                );
            }

            $start += 1_000;
        } while (count($members) === 1_000);
    }

    protected function neutralizeClientPrefix(object $client): array
    {
        if ($client instanceof ClientInterface) {
            $processor = $client->getOptions()->prefix ?? null;

            if (! $processor instanceof KeyPrefixProcessor) {
                return ['', static fn (): null => null];
            }

            $original = $processor->getPrefix();
            $processor->setPrefix('');

            return [
                $original,
                static function () use ($processor, $original): void {
                    $processor->setPrefix($original);
                },
            ];
        }

        $option = \Redis::OPT_PREFIX;
        $original = (string) $client->getOption($option);
        $client->setOption($option, '');

        return [
            $original,
            static function () use ($client, $option, $original): void {
                $client->setOption($option, $original);
            },
        ];
    }

    protected function deleteRedisKeys($connection, array $keys): void
    {
        try {
            $connection->del($keys);
        } catch (Throwable $exception) {
            if (! $this->isCrossSlotException($exception)) {
                throw $exception;
            }

            collect($keys)
                ->each(function (string $key) use ($connection): void {
                    $connection->del($key);
                });
        }
    }

    protected function repositoryFor(array $tags): Repository|TaggedCache
    {
        if (
            ! $this->usesDynamoDb
            && is_subclass_of($this->repository->getStore(), TaggableStore::class)
        ) {
            return $this->repository->tags($tags);
        }

        return $this->repository;
    }

    protected function itemKey(string $key, array $tags, bool $hash): string
    {
        $key = $this->usesDynamoDb
            ? $this->versionedKey($key, $tags)
            : $key;

        return $hash
            ? sha1($key)
            : $key;
    }

    protected function versionedKey(string $key, array $tags): string
    {
        $versions = collect([$this->globalVersionKey()])
            ->merge(collect($this->normalizeTags($tags))
                ->map(fn (string $tag): string => $this->tagVersionKey($tag)))
            ->map(fn (string $versionKey): string => $this->currentVersion($versionKey))
            ->implode(':');

        return $key . ':versions:' . $versions;
    }

    protected function currentVersion(string $versionKey): string
    {
        return (string) $this->repository->rememberForever(
            $versionKey,
            fn () => $this->freshVersion(),
        );
    }

    protected function freshVersion(): string
    {
        return (string) Str::uuid();
    }

    protected function globalVersionKey(): string
    {
        return static::DYNAMODB_NAMESPACE_PREFIX . 'global-version';
    }

    protected function tagVersionKey(string $tag): string
    {
        return static::DYNAMODB_NAMESPACE_PREFIX . 'tag-version:' . sha1($tag);
    }

    protected function normalizeTags(array $tags): array
    {
        return collect($tags)
            ->filter()
            ->uniqueStrict()
            ->sort()
            ->values()
            ->all();
    }

    protected function storeObjectId(): int
    {
        return spl_object_id($this->repository->getStore());
    }

    protected function l1CacheKey(string $itemKey, array $tags): string
    {
        return $itemKey . '|' . implode(',', $this->normalizeTags($tags));
    }

    protected function l1Enabled(): bool
    {
        try {
            return (bool) Container::getInstance()
                ->make('config')
                ->get('laravel-model-caching.l1-memory', true);
        } catch (Throwable) {
            return true;
        }
    }

    protected function l1MaxEntries(): int
    {
        try {
            return max(0, (int) Container::getInstance()
                ->make('config')
                ->get('laravel-model-caching.l1-max-entries', 500));
        } catch (Throwable) {
            return 500;
        }
    }

    protected function compressionThreshold(): int
    {
        try {
            return max(0, (int) Container::getInstance()
                ->make('config')
                ->get('laravel-model-caching.compression-threshold', 4_096));
        } catch (Throwable) {
            return 4_096;
        }
    }

    protected function stampedeLockSeconds(): int
    {
        try {
            return max(0, (int) Container::getInstance()
                ->make('config')
                ->get('laravel-model-caching.stampede-lock-seconds', 0));
        } catch (Throwable) {
            return 0;
        }
    }

    protected function withStampedeLock(string $itemKey, callable $callback): mixed
    {
        $lockSeconds = $this->stampedeLockSeconds();
        $store = $this->repository->getStore();

        if ($lockSeconds <= 0 || ! $store instanceof LockProvider) {
            return $callback();
        }

        $lock = $store->lock('genealabs:lmc:lock:' . sha1($itemKey), $lockSeconds);

        try {
            return $lock->block(min(5, $lockSeconds), $callback);
        } catch (LockTimeoutException) {
            return $callback();
        }
    }

    protected function getFromL1(string $itemKey, array $tags): ?string
    {
        if (! $this->l1Enabled()) {
            return null;
        }

        $storeId = $this->storeObjectId();
        $l1Key = $this->l1CacheKey($itemKey, $tags);
        $entry = static::$l1Cache[$storeId][$l1Key] ?? null;

        if (! is_array($entry)) {
            return null;
        }

        $expiresAt = $entry['expires_at'] ?? null;

        if ($expiresAt !== null && Carbon::now()->getTimestamp() >= $expiresAt) {
            unset(static::$l1Cache[$storeId][$l1Key]);

            return null;
        }

        return $entry['raw'];
    }

    protected function putInL1(string $itemKey, array $tags, string $raw, ?int $expiresAt): void
    {
        if (! $this->l1Enabled()) {
            return;
        }

        $maxEntries = $this->l1MaxEntries();

        if ($maxEntries <= 0) {
            return;
        }

        $storeId = $this->storeObjectId();
        $l1Key = $this->l1CacheKey($itemKey, $tags);
        static::$l1Cache[$storeId] ??= [];

        if (! isset(static::$l1Cache[$storeId][$l1Key]) && count(static::$l1Cache[$storeId]) >= $maxEntries) {
            array_shift(static::$l1Cache[$storeId]);
        }

        static::$l1Cache[$storeId][$l1Key] = [
            'raw' => $raw,
            'expires_at' => $expiresAt,
            'tags' => $this->normalizeTags($tags),
        ];
    }

    protected function forgetFromL1(string $itemKey, array $tags): void
    {
        $storeId = $this->storeObjectId();
        $l1Key = $this->l1CacheKey($itemKey, $tags);
        unset(static::$l1Cache[$storeId][$l1Key]);
    }

    protected function evictL1ByTags(array $tags): void
    {
        $storeId = $this->storeObjectId();

        if (empty(static::$l1Cache[$storeId])) {
            return;
        }

        $normalized = $this->normalizeTags($tags);

        if ($normalized === []) {
            return;
        }

        foreach (static::$l1Cache[$storeId] as $l1Key => $entry) {
            if (array_intersect($entry['tags'], $normalized) !== []) {
                unset(static::$l1Cache[$storeId][$l1Key]);
            }
        }
    }

    protected function ttlToTimestamp(DateTimeInterface|DateInterval|int $ttl): ?int
    {
        if ($ttl instanceof DateTimeInterface) {
            return $ttl->getTimestamp();
        }

        if ($ttl instanceof DateInterval) {
            return Carbon::now()->add($ttl)->getTimestamp();
        }

        if ($ttl <= 0) {
            return Carbon::now()->getTimestamp();
        }

        return Carbon::now()->addSeconds($ttl)->getTimestamp();
    }
}
