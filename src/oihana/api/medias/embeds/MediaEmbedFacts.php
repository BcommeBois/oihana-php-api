<?php

namespace oihana\api\medias\embeds ;

use InvalidArgumentException ;

use oihana\api\medias\MediaFacts ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use function oihana\core\strings\truncate ;

/**
 * What a site tells of one of its media : its title, its author, its length. Each is null when the site does not tell it.
 *
 * Nothing else of the answer of a site is read : neither its HTML, nor its description, nor the address of its picture.
 *
 * 🚨 These are texts of a stranger : they are cleaned — no control character, none that turns the direction of the text, no
 * line break — and cut at {@see self::MAX_LENGTH} characters. They are texts, never HTML.
 *
 * ```php
 * $facts = MediaEmbedFacts::fromAnswer( [ 'title' => " Me at\nthe zoo " , 'author_name' => 'jawed' , 'duration' => 19 ] ) ;
 *
 * $facts->title    ; // 'Me at the zoo'
 * $facts->author   ; // 'jawed'
 * $facts->duration ; // 19.0
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\embeds
 */
final readonly class MediaEmbedFacts
{
    /**
     * Creates what is known of a media.
     *
     * @param string|null $title    Its title.
     * @param string|null $author   The name of its author.
     * @param float|null  $duration Its length, in seconds.
     */
    public function __construct
    (
        public ?string $title    = null ,
        public ?string $author   = null ,
        public ?float  $duration = null
    ) {}

    /**
     * The most characters kept of a text.
     */
    public const int MAX_LENGTH = 200 ;

    /**
     * The name of the author, in the answer of a site.
     */
    private const string AUTHOR = 'author_name' ;

    /**
     * The length of the media, in the answer of a site.
     */
    private const string DURATION = 'duration' ;

    /**
     * The title of the media, in the answer of a site.
     */
    private const string TITLE = 'title' ;

    /**
     * What a text never holds : the blanks — several become one space —, the control characters, and those that turn the
     * direction of the text.
     */
    private const string UNWANTED = '/[\s\p{Z}\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u' ;

    /**
     * Reads the answer of a site.
     *
     * @param array<mixed> $answer The answer, its JSON decoded.
     *
     * @return MediaEmbedFacts
     */
    public static function fromAnswer( array $answer ) :MediaEmbedFacts
    {
        return new MediaEmbedFacts
        (
            self::text( $answer[ self::TITLE ] ?? null ) ,
            self::text( $answer[ self::AUTHOR ] ?? null ) ,
            self::duration( $answer[ self::DURATION ] ?? null )
        ) ;
    }

    /**
     * Reads a length, by the rules of the one a sender tells ({@see MediaFacts}).
     *
     * @param mixed $value The value.
     *
     * @return float|null Null when it is not a length.
     */
    private static function duration( mixed $value ) :?float
    {
        try
        {
            $duration = new MediaFacts( [ Schema::DURATION => $value ] )->values[ Schema::DURATION ] ?? null ;
        }
        catch ( InvalidArgumentException )
        {
            return null ;
        }

        return is_float( $duration ) ? $duration : null ;
    }

    /**
     * Cleans a text.
     *
     * @param mixed $value The value.
     *
     * @return string|null Null when it is not a text, or when nothing is left of it.
     */
    private static function text( mixed $value ) :?string
    {
        if ( !is_string( $value ) )
        {
            return null ;
        }

        $text = trim( (string) preg_replace( self::UNWANTED , Char::SPACE , mb_scrub( $value ) ) ) ;

        return $text === Char::EMPTY ? null : truncate( $text , self::MAX_LENGTH ) ;
    }
}
