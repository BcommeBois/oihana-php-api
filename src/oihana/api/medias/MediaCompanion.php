<?php

namespace oihana\api\medias ;

use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaProp ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use function oihana\core\objects\toAssociativeArray ;

/**
 * A file kept with a media, which is not a media of its own : the picture that shows a PDF or a video, the subtitles of a
 * video in a language.
 *
 * It lies in the storage of the media, under its hash, as the file of the media itself. The record of the media names it
 * in `companions` : it has neither key, nor rights, nor trash of its own, and goes with the media.
 *
 * Whatever keeps a file, moves it or erases it must follow every companion, whatever its role ({@see of()}) : a file no
 * record is known to hold is erased by the prune of the files.
 *
 * ```php
 * foreach ( MediaCompanion::of( $media ) as $companion )
 * {
 *     $storage->has( $companion->sha256 ) ;
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaCompanion
{
    /**
     * Creates a companion.
     *
     * @param string   $role           What it is for, one of {@see MediaCompanionRole} ; a role the library does not know
     *                                 is kept as it is written.
     * @param string   $sha256         The hash of its file.
     * @param string   $encodingFormat Its MIME type.
     * @param int|null $contentSize    Its size, in bytes ; null when the record does not say.
     * @param int|null $width          Its width, in pixels, for an image.
     * @param int|null $height         Its height, in pixels, for an image.
     * @param string   $inLanguage     The code of its language, for subtitles.
     * @param string   $name           The name a reader is shown, for subtitles.
     */
    public function __construct
    (
        public string $role           ,
        public string $sha256         ,
        public string $encodingFormat = Char::EMPTY ,
        public ?int   $contentSize    = null ,
        public ?int   $width          = null ,
        public ?int   $height         = null ,
        public string $inLanguage     = Char::EMPTY ,
        public string $name           = Char::EMPTY
    )
    {
    }

    /**
     * The key of the role of a companion, in the record of its media.
     */
    public const string ROLE = 'role' ;

    /**
     * Returns the files kept with a media, whatever their role, or those of one role. An entry without a hash names no file,
     * and is left out.
     *
     * @param object      $media The record of the media, with its `companions`.
     * @param string|null $role  The role, one of {@see MediaCompanionRole} ; null for any.
     *
     * @return list<MediaCompanion>
     */
    public static function of( object $media , ?string $role = null ) :array
    {
        $entries    = $media->{ MediaProp::COMPANIONS } ?? null ;
        $companions = [] ;

        foreach ( is_array( $entries ) ? $entries : [] as $entry )
        {
            $fields = is_array( $entry ) || is_object( $entry ) ? toAssociativeArray( $entry ) : [] ;

            $text   = static fn( string $name ) :string => is_string( $fields[ $name ] ?? null ) ? $fields[ $name ] : Char::EMPTY ;
            $number = static fn( string $name ) :?int   => is_int( $fields[ $name ] ?? null ) ? $fields[ $name ] : null ;

            $sha256 = $text( Schema::SHA256 ) ;

            if ( $sha256 === Char::EMPTY || ( $role !== null && $text( self::ROLE ) !== $role ) )
            {
                continue ;
            }

            $companions[] = new self
            (
                role           : $text  ( self::ROLE              ) ,
                sha256         : $sha256 ,
                encodingFormat : $text  ( Schema::ENCODING_FORMAT ) ,
                contentSize    : $number( Schema::CONTENT_SIZE    ) ,
                width          : $number( Schema::WIDTH           ) ,
                height         : $number( Schema::HEIGHT          ) ,
                inLanguage     : $text  ( Schema::IN_LANGUAGE     ) ,
                name           : $text  ( Schema::NAME            )
            ) ;
        }

        return $companions ;
    }

    /**
     * Returns the companion as the record of its media writes it. What is not known is left out.
     *
     * @return array<string, int|string>
     */
    public function toArray() :array
    {
        return array_filter
        (
            [
                self::ROLE              => $this->role ,
                Schema::SHA256          => $this->sha256 ,
                Schema::ENCODING_FORMAT => $this->encodingFormat ,
                Schema::CONTENT_SIZE    => $this->contentSize ,
                Schema::WIDTH           => $this->width ,
                Schema::HEIGHT          => $this->height ,
                Schema::IN_LANGUAGE     => $this->inLanguage ,
                Schema::NAME            => $this->name ,
            ] ,
            static fn( int|string|null $value ) :bool => $value !== null && $value !== Char::EMPTY
        ) ;
    }

    /**
     * Returns the files kept with a media but those of a role, as its record writes them : what this class does not read of
     * an entry is not lost when the list is written again.
     *
     * @param object $media The record of the media, with its `companions`.
     * @param string $role  The role left out, one of {@see MediaCompanionRole}.
     *
     * @return list<mixed>
     */
    public static function without( object $media , string $role ) :array
    {
        $entries = $media->{ MediaProp::COMPANIONS } ?? null ;

        return array_values( array_filter
        (
            is_array( $entries ) ? $entries : [] ,
            static fn( mixed $entry ) :bool => ( ( is_object( $entry ) ? get_object_vars( $entry ) : (array) $entry )[ self::ROLE ] ?? null ) !== $role
        ) ) ;
    }
}
