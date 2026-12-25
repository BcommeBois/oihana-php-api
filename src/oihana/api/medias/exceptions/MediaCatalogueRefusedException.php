<?php

namespace oihana\api\medias\exceptions ;

use RuntimeException ;
use Throwable ;

use oihana\api\medias\enums\MediaCatalogueRefusal ;

/**
 * A change of a catalogue refused, though its fields can be read : what a route answers `403`, `409` or `422` for,
 * and a command prints.
 *
 * ```php
 * try
 * {
 *     $catalogues->archive( 'library' ) ;
 * }
 * catch ( MediaCatalogueRefusedException $exception )
 * {
 *     $exception->reason ;    // 'system'
 *     $exception->catalogue ; // 'library'
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\exceptions
 */
class MediaCatalogueRefusedException extends RuntimeException
{
    /**
     * Creates the refusal.
     *
     * @param string         $reason    Why : a value of {@see MediaCatalogueRefusal}.
     * @param string         $catalogue The key of the catalogue.
     * @param string         $message   What the refusal says.
     * @param Throwable|null $previous  The cause.
     * @param list<string>   $properties The keys of the properties of media the refusal names : those that name the
     *                                   catalogue, or would no longer hold ({@see MediaCatalogueRefusal::PROPERTIES}).
     * @param list<string>   $mimeTypes  The types of file the refusal names : those the media library does not take
     *                                   ({@see MediaCatalogueRefusal::MIME_TYPES}).
     * @param list<string>   $embeds     The sites the refusal names : those the media library does not take the media of
     *                                   ({@see MediaCatalogueRefusal::EMBEDS}).
     */
    public function __construct
    (
        public readonly string $reason    ,
        public readonly string $catalogue ,
        string                 $message   ,
        ?Throwable             $previous  = null ,
        public readonly array  $properties = [] ,
        public readonly array  $mimeTypes  = [] ,
        public readonly array  $embeds     = []
    )
    {
        parent::__construct( $message , 0 , $previous ) ;
    }
}
