<?php

namespace oihana\api\enums\traits ;

/**
 * Configuration constants for the `[httpCache]` section of the application
 * configuration. Composed into the application's `Config` enum so every key
 * consumed by the HTTP-cache middleware DI fragments is a typed constant — no
 * magic strings.
 *
 * Scopes the `[httpCache]` section consumed by
 * {@see \oihana\api\middlewares\ConditionalRequest} (ETag / `304 Not Modified`
 * support on read responses).
 *
 * @package oihana\api\enums\traits
 * @author  Marc Alcaraz
 */
trait HttpCacheConfigTrait
{
    /**
     * `[httpCache] algo` — hash algorithm (a `hash_algos()` name) used to
     * compute the ETag from the response body. Default `xxh128`.
     */
    public const string ALGO = 'algo' ;

    /**
     * Top-level `[httpCache]` section name in `config.toml`.
     */
    public const string HTTP_CACHE = 'httpCache' ;
}
