<?php

namespace oihana\api\config\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Canonical configuration file names handled by the `config:*` commands.
 *
 * @package oihana\api\config\enums
 * @author  Marc Alcaraz
 */
class ConfigFile
{
    use ConstantsTrait ;

    /**
     * The configuration file name. The same name lives in two directories:
     * the committed, secret-free base at the project root (the reference
     * contract) and the rendered, merged result under the configs directory
     * (the active config the app loads).
     */
    public const string CONFIG = 'config.toml' ;

    /**
     * The compiled rendering of the active configuration — the PHP array the API
     * includes on every request instead of parsing the TOML. Written by
     * `config:compile`, chained by `bun refresh` and `bun config:refresh`.
     */
    public const string COMPILED = 'config.php' ;

    /**
     * The committed base template (the structural contract / reference). Lives
     * in the configs directory next to the manifest; rendered + merged with
     * the overlay into the active {@see self::CONFIG} by the build pipeline.
     */
    public const string TEMPLATE = 'config.template.toml' ;

    /**
     * The per-environment overlay (git-ignored) deep-merged on top of the
     * base template by the build pipeline. Holds only the keys an install
     * overrides (credentials, endpoints, env-specific values).
     */
    public const string LOCAL = 'config.local.toml' ;

    /**
     * The redacted, secret-free export produced by `config:export`.
     */
    public const string SAFE = 'config.safe.toml' ;

    /**
     * The key-classification manifest driving the `config:*` commands.
     */
    public const string MANIFEST = 'config.manifest.toml' ;
}
