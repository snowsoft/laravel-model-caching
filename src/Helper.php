<?php

declare(strict_types=1);

namespace GeneaLabs\LaravelModelCaching;

use GeneaLabs\LaravelModelCaching\Cache\ModelCacheRepository;
use Illuminate\Container\Container;
use InvalidArgumentException;

class Helper
{
    protected static bool $runtimeDisabled = false;

    public static function disable(): void
    {
        static::$runtimeDisabled = true;
    }

    public static function enable(): void
    {
        static::$runtimeDisabled = false;
    }

    public static function isRuntimeDisabled(): bool
    {
        return static::$runtimeDisabled;
    }

    public function stats(): array
    {
        return ModelCacheRepository::stats();
    }

    public function resetStats(): void
    {
        ModelCacheRepository::resetStats();
    }

    public function flushL1(): void
    {
        ModelCacheRepository::flushL1();
    }

    public function runDisabled(callable $closure): mixed
    {
        $originalSetting = Container::getInstance()
            ->make("config")
            ->get('laravel-model-caching.enabled');
        $originalRuntimeDisabled = static::$runtimeDisabled;

        static::$runtimeDisabled = true;
        Container::getInstance()
            ->make("config")
            ->set(['laravel-model-caching.enabled' => false]);

        try {
            return $closure();
        } finally {
            static::$runtimeDisabled = $originalRuntimeDisabled;
            Container::getInstance()
                ->make("config")
                ->set(['laravel-model-caching.enabled' => $originalSetting]);
        }
    }

    public function invalidate($modelClasses): void
    {
        $modelClasses = is_array($modelClasses) ? $modelClasses : [$modelClasses];

        collect($modelClasses)
            ->each(function ($modelClass): void {
                $this->invalidateModel($modelClass);
            });
    }

    protected function invalidateModel(string $modelClass): void
    {
        $usesCachable = in_array(
            "GeneaLabs\LaravelModelCaching\Traits\Cachable",
            class_uses_recursive($modelClass),
        );

        if (! $usesCachable) {
            throw new InvalidArgumentException(
                "'{$modelClass}' does not use the Cachable trait and cannot be cache-invalidated.",
            );
        }

        (new $modelClass)->flushCache();
    }
}
