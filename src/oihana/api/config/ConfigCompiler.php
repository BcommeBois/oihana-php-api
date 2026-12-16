<?php

namespace oihana\api\config ;

use Throwable ;

use function oihana\files\writeFileAtomic ;
use function oihana\init\initConfig ;

/**
 * Compiles the TOML configuration into a PHP array file, and reads it back.
 *
 * 🔑 **Why a PHP file beside the TOML.** Parsing `config.toml` — five hundred
 * lines — cost 25 ms on every request of the staging, for a result that only
 * changes at a `bun refresh`. The TOML is now parsed **once**, at refresh time,
 * by `config:compile`, and written as a `return [ … ] ;` the API includes :
 * OPcache serves it in about a millisecond.
 *
 * 🚨 **Compiled by PHP, never by the build scripts.** The TOML parser has its
 * ways — a decimal comes back as the string `"1.5"` — and the project leans on
 * them. Written from the very same parse, the array is identical key by key and
 * type by type ; written by Node it would not be, silently.
 *
 * 🔑 **The TOML stays the reference.** `config:doctor`, `config:export`,
 * `config:set` and the manifest read it ; the compiled file replaces the
 * *reading* on every request, not the file. {@see self::isFresh()} tells whether
 * the compiled file may be trusted : it must exist and be no older than the TOML.
 *
 * @package oihana\api\config
 * @author  Marc Alcaraz
 */
class ConfigCompiler
{
    /**
     * The header of every compiled file.
     */
    public const string HEADER = '// Compiled from config.toml by `bun config:compile` — never edit : run `bun config:refresh`.' ;

    /**
     * Parses the TOML and writes the compiled PHP file, atomically, with the
     * given mode and group.
     *
     * @param string      $toml  The TOML file to parse.
     * @param string      $php   The compiled file to write.
     * @param int         $mode  The file mode, typically `0640` : the file carries the same secrets as the TOML.
     * @param string|null $group The group to give the file, typically the web server's ; `null` leaves it.
     *
     * @return array<array-key, mixed> The configuration as parsed, and as written.
     */
    public static function compile( string $toml , string $php , int $mode = 0640 , ?string $group = null ) :array
    {
        $config = initConfig( basePath : dirname( $toml ) , file : basename( $toml ) ) ;

        $content = '<?php' . PHP_EOL . PHP_EOL
                 . self::HEADER . PHP_EOL . PHP_EOL
                 . 'return ' . var_export( $config , true ) . ' ;' . PHP_EOL ;

        writeFileAtomic( $php , $content , $mode ) ;

        chmod( $php , $mode ) ;

        if ( $group !== null && $group !== '' )
        {
            @chgrp( $php , $group ) ;
        }

        return $config ;
    }

    /**
     * Tells whether the compiled file may be trusted : present, and no older than
     * the TOML it was compiled from.
     *
     * @param string $toml The TOML file.
     * @param string $php  The compiled file.
     *
     * @return bool
     */
    public static function isFresh( string $toml , string $php ) :bool
    {
        $compiledAt = @filemtime( $php ) ;
        $sourceAt   = @filemtime( $toml ) ;

        return $compiledAt !== false && $sourceAt !== false && $compiledAt >= $sourceAt ;
    }

    /**
     * Reads the compiled file : the configuration array, or `null` when the file
     * cannot be read or does not return an array.
     *
     * @param string $php The compiled file.
     *
     * @return array<array-key, mixed>|null
     */
    public static function load( string $php ) :?array
    {
        if ( !is_file( $php ) )
        {
            return null ;
        }

        try
        {
            $config = include $php ;
        }
        catch ( Throwable )
        {
            return null ;
        }

        return is_array( $config ) ? $config : null ;
    }
}
