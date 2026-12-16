<?php

namespace oihana\api\enums\traits;

/**
 * Configuration constants for the `[observability]` section of the
 * application configuration. Composed into the application's `Config` enum
 * so every key consumed by the observability middleware DI fragments is a
 * typed constant — no magic strings.
 *
 * Currently scopes the `[observability.responseTime]` sub-section consumed
 * by {@see \oihana\api\middlewares\ResponseTime}. Future observability
 * middlewares (request id, tracing, …) extend this trait with their own
 * keys.
 *
 * @package oihana\api\enums\traits
 * @author  Marc Alcaraz
 */
trait ObservabilityConfigTrait
{
    /**
     * Top-level `[observability]` section name in `config.toml`.
     */
    public const string OBSERVABILITY = 'observability' ;

    /**
     * `[observability.responseTime] precision` — number of decimal places
     * in the formatted duration (default `2`).
     */
    public const string PRECISION = 'precision' ;

    /**
     * `[observability.responseTime]` — response-time stamping sub-section.
     */
    public const string RESPONSE_TIME = 'responseTime' ;

    /**
     * `[observability.responseTime] serverTimingMetric` — metric name used
     * in the `Server-Timing` header (default `total`).
     */
    public const string SERVER_TIMING_METRIC = 'serverTimingMetric' ;

    /**
     * `[observability.responseTime] useServerTiming` — emit the W3C
     * `Server-Timing` header instead of `X-Response-Time`.
     */
    public const string USE_SERVER_TIMING = 'useServerTiming' ;
}
