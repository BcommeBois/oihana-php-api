<?php

namespace oihana\api\medias\exceptions ;

use RuntimeException ;
use Throwable ;

use oihana\api\medias\enums\MediaCatalogueRefusal ;

/**
 * A change of a catalogue refused, though its fields can be read : what a route answers `403` or `409` for, and a
 * command prints.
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
     */
    public function __construct
    (
        public readonly string $reason    ,
        public readonly string $catalogue ,
        string                 $message   ,
        ?Throwable             $previous  = null
    )
    {
        parent::__construct( $message , 0 , $previous ) ;
    }
}
