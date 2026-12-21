<?php

declare(strict_types=1);

namespace Lava83\LaravelDdd\Infrastructure\Audit;

use Lava83\LaravelDdd\Infrastructure\Audit\Exceptions\AggregateTypeNotMapped;

/**
 * Stable aliases for the `aggregate_type` column, analogous to
 * Relation::morphMap(): a renamed class must not orphan its audit rows.
 * Register the map in a service provider; an audited aggregate without an
 * entry throws, as Relation::enforceMorphMap() does.
 *
 * The map lives in a container singleton, not in a static property, so it
 * starts empty with every application instance.
 */
final class AggregateTypeMap
{
    /**
     * @var array<string, class-string>
     */
    private array $aliases = [];

    /**
     * @param  array<string, class-string>  $map  alias => aggregate class
     */
    public static function map(array $map, bool $merge = true): void
    {
        $instance = self::instance();

        $instance->aliases = $merge ? array_merge($instance->aliases, $map) : $map;
    }

    /**
     * @return array<string, class-string>
     */
    public static function aliases(): array
    {
        return self::instance()->aliases;
    }

    /**
     * @param  class-string  $class
     *
     * @throws AggregateTypeNotMapped
     */
    public static function aliasFor(string $class): string
    {
        $alias = array_search($class, self::instance()->aliases, true);

        if (! is_string($alias)) {
            throw AggregateTypeNotMapped::for($class);
        }

        return $alias;
    }

    private static function instance(): self
    {
        return app(self::class);
    }
}
