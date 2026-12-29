<?php

namespace oihana\api\helpers\legal ;

use JsonException ;

use oihana\enums\HashAlgorithm ;

use org\schema\constants\Schema ;

/**
 * Returns the fingerprint of a version of a text people read or accept : what they confirm having read keeps it, and it shows
 * later that the text was not changed since.
 *
 * It covers the short name of the text, the number of the version, its title and its content, in every language. The order of the
 * languages does not count, and a language without a text is as if it was not there.
 *
 * The fingerprint is the SHA-256, in hexadecimal, of this JSON, without any space, with neither the slashes nor the letters
 * outside ASCII escaped, and the languages in alphabetical order :
 *
 * ```json
 * {"name":"personal-data","version":2,"headline":{"en":"Your data","fr":"Vos données"},"text":{"en":"…","fr":"…"}}
 * ```
 *
 * ⚠️ This format never changes : the fingerprints already kept would no longer match.
 *
 * @param string                                  $name     The short name of the text.
 * @param int                                     $version  The number of the version.
 * @param array<string, string|null>|object|null  $headline The title, by language.
 * @param array<string, string|null>|object|null  $text     The content, by language.
 *
 * @return string The fingerprint, 64 characters.
 *
 * @throws JsonException When a text is not valid UTF-8.
 *
 * @example
 * ```php
 * legalFingerprint( 'personal-data' , 2 , [ 'en' => 'Your data' ] , [ 'en' => '## Kept' ] ) ;
 * ```
 *
 * @package oihana\api\helpers\legal
 * @author  Marc Alcaraz
 */
function legalFingerprint( string $name , int $version , array|object|null $headline , array|object|null $text ) :string
{
    $byLanguage = static function( array|object|null $texts ) :object
    {
        $texts = array_filter( (array) $texts , static fn( mixed $value ) :bool => $value !== null && $value !== '' ) ;

        ksort( $texts , SORT_STRING ) ;

        return (object) $texts ; // An object, even empty : `[]` would be written as a list.
    } ;

    return hash( HashAlgorithm::SHA256 , json_encode
    (
        [
            Schema::NAME     => $name ,
            Schema::VERSION  => $version ,
            Schema::HEADLINE => $byLanguage( $headline ) ,
            Schema::TEXT     => $byLanguage( $text ) ,
        ] ,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS
    )) ;
}
