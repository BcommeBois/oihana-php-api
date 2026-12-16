<?php

namespace oihana\api\config;

use Devium\Toml\Toml;
use Devium\Toml\TomlError;

use oihana\api\config\enums\ConfigManifestKey;

use RuntimeException;

/**
 * Loads a {@see ConfigManifest} from a `config.manifest.toml` file.
 *
 * The file declares string lists — `redact`, `required`, `sensitive`,
 * `optional`, `prompt`, `hidden` (see {@see ConfigManifestKey}). A missing or
 * non-list entry yields an empty list for that category. The whole point of
 * the file is evolutivity: adding a new secret / env-required / optional /
 * prompted key is a one-line edit, no code change.
 *
 * @package oihana\api\config
 * @author  Marc Alcaraz
 */
class ConfigManifestLoader
{
    /**
     * Builds a manifest from a TOML file.
     *
     * @param string $path Absolute path to the `config.manifest.toml` file.
     *
     * @throws RuntimeException When the file is missing or unreadable.
     * @throws TomlError        When the TOML cannot be parsed.
     */
    public function fromFile( string $path ) :ConfigManifest
    {
        if( $path === '' || !is_file( $path ) )
        {
            throw new RuntimeException( 'Config manifest not found: ' . ( $path === '' ? '(empty path)' : $path ) ) ;
        }

        $decoded = Toml::decode( (string) file_get_contents( $path ) , true ) ;
        $data    = is_array( $decoded ) ? $decoded : [] ;

        $redacted = $data[ ConfigManifestKey::REDACTED ] ?? '' ;

        return new ConfigManifest
        (
            redact    : $this->stringList( $data , ConfigManifestKey::REDACT ) ,
            required  : $this->stringList( $data , ConfigManifestKey::REQUIRED ) ,
            sensitive : $this->stringList( $data , ConfigManifestKey::SENSITIVE ) ,
            optional  : $this->stringList( $data , ConfigManifestKey::OPTIONAL ) ,
            prompt    : $this->stringList( $data , ConfigManifestKey::PROMPT ) ,
            hidden    : $this->stringList( $data , ConfigManifestKey::HIDDEN ) ,
            redacted  : is_string( $redacted ) ? $redacted : ''
        ) ;
    }

    /**
     * Extracts a clean list of non-empty strings under `$key`.
     *
     * @param array<array-key,mixed> $data
     *
     * @return list<string>
     */
    private function stringList( array $data , string $key ) :array
    {
        $value = $data[ $key ] ?? [] ;

        if( !is_array( $value ) )
        {
            return [] ;
        }

        $out = [] ;

        foreach( $value as $item )
        {
            if( is_string( $item ) && $item !== '' )
            {
                $out[] = $item ;
            }
        }

        return $out ;
    }
}
