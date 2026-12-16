<?php

namespace oihana\api\config;

use Devium\Toml\Toml;
use Devium\Toml\TomlError;

use RuntimeException;

use oihana\files\exceptions\DirectoryException;
use oihana\files\exceptions\FileException;

use function oihana\core\accessors\getKeyValue;
use function oihana\core\accessors\setKeyValue;
use function oihana\files\writeFileAtomic;

/**
 * Reads and writes the per-environment overlay (`config.local.toml`) consumed
 * by the `config:init` and `config:set` commands.
 *
 * The overlay is the ONLY file these commands edit; the rendered, merged
 * `config.toml` stays the build pipeline's responsibility (`bun refresh`).
 * The editor owns the overlay's whole lifecycle as a single, array-typed
 * facade — load it, tell whether it is effectively empty, deep get / set a
 * dotted path, and write it back. Deep get / set wrap the shared {@see getKeyValue} / {@see setKeyValue}
 * accessors, pinned to array mode so callers always get an `array` back.
 *
 * Two safety properties matter:
 *
 *  1. A freshly-seeded overlay holds only commented examples; it decodes to an
 *     empty array. {@see self::isEffectivelyEmpty()} treats "absent" and
 *     "comments only" identically, so the wizard can create it without ever
 *     clobbering a populated one.
 *  2. A malformed overlay makes {@see self::load()} throw rather than return
 *     an empty array — a syntax error must NEVER be mistaken for "empty" and
 *     trigger an overwrite of real secrets.
 *
 * @package oihana\api\config
 * @author  Marc Alcaraz
 */
class ConfigLocalEditor
{
    /**
     * The permissions of an overlay the editor creates : it carries every password of the
     * server, and only the user running the scripts and the config commands reads it. An
     * existing overlay keeps its own.
     */
    public const int NEW_FILE_PERMISSIONS = 0600 ;

    /**
     * Loads the overlay into an associative array.
     *
     * Returns an empty array when the file does not exist (a not-yet-created
     * overlay) or when it holds only comments / whitespace (decodes to an empty
     * table). A malformed document throws — it must not be silently treated as
     * empty, or a subsequent {@see self::save()} would wipe real values.
     *
     * @param string $path Absolute path to `config.local.toml`.
     *
     * @return array<array-key,mixed>
     *
     * @throws TomlError When the file exists but cannot be parsed.
     */
    public function load( string $path ) :array
    {
        if( $path === '' || !is_file( $path ) )
        {
            return [] ;
        }

        $decoded = Toml::decode( (string) file_get_contents( $path ) , true ) ;

        return is_array( $decoded ) ? $decoded : [] ;
    }

    /**
     * Whether the overlay carries no usable key — either absent or made of
     * comments / whitespace only. This is the signal the wizard uses to decide
     * it may seed a fresh overlay without overwriting a populated one.
     *
     * @param string $path Absolute path to `config.local.toml`.
     *
     * @throws TomlError When the file exists but cannot be parsed.
     */
    public function isEffectivelyEmpty( string $path ) :bool
    {
        return $this->load( $path ) === [] ;
    }

    /**
     * Reads a value from the overlay by dotted path, or `$default` when absent.
     *
     * @param array<array-key,mixed> $config The loaded overlay.
     * @param string                  $path   Dotted key path (e.g. `arango.password`).
     * @param mixed                   $default Fallback when the path is missing.
     */
    public function get( array $config , string $path , mixed $default = null ) :mixed
    {
        return getKeyValue( $config , $path , $default ) ;
    }

    /**
     * Encodes the overlay array to TOML and writes it to `$path`.
     *
     * Comments and manual alignment are NOT preserved: the overlay is a
     * machine-managed file and the doctor validates the rendered config, not
     * this file. Key/section order follows the array's insertion order, so
     * existing keys keep their place and new ones append.
     *
     * The write is atomic : the overlay goes to a hidden temporary file in the same
     * directory, which is then renamed over `$path`. A run stopped halfway — full
     * disk, interrupted session — leaves the previous file whole, never a truncated
     * one that the next config refresh would silently merge. The file keeps its
     * permissions ({@see self::NEW_FILE_PERMISSIONS} when it is created). Being written anew, it belongs to the
     * user who runs the command, with that user's primary group.
     *
     * @param string                  $path   Absolute path to `config.local.toml`.
     * @param array<array-key,mixed> $config The overlay to serialize.
     *
     * @throws RuntimeException When encoding or writing fails — the previous file is then left untouched.
     */
    public function save( string $path , array $config ) :void
    {
        try
        {
            $encoded = Toml::encode( $config ) ;
        }
        catch( TomlError $error )
        {
            throw new RuntimeException( 'Failed to encode the overlay to TOML: ' . $error->getMessage() , 0 , $error ) ;
        }

        $encoded     = rtrim( $encoded , "\n" ) . "\n" ;
        $permissions = is_file( $path ) ? fileperms( $path ) & 0777 : self::NEW_FILE_PERMISSIONS ;

        try
        {
            writeFileAtomic( $path , $encoded , $permissions ) ;
        }
        catch( DirectoryException | FileException $error )
        {
            throw new RuntimeException( 'Failed to write the overlay to ' . $path . ': ' . $error->getMessage() , 0 , $error ) ;
        }
    }

    /**
     * Returns a copy of the overlay with `$value` set at the dotted path,
     * creating intermediate sections as needed. Pinned to array mode, so the
     * result is always an array.
     *
     * @param array<array-key,mixed> $config The loaded overlay.
     * @param string                  $path   Dotted key path (e.g. `smtp.host`).
     * @param mixed                   $value  The value to assign.
     *
     * @return array<array-key,mixed>
     */
    public function set( array $config , string $path , mixed $value ) :array
    {
        $result = setKeyValue( $config , $path , $value , isArray : true ) ;

        return is_array( $result ) ? $result : [] ; // isArray:true always yields an array
    }
}
