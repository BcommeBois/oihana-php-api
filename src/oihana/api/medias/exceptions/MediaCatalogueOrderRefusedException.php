<?php

namespace oihana\api\medias\exceptions ;

use RuntimeException ;
use Throwable ;

use oihana\api\medias\enums\MediaCatalogueOrder ;
use oihana\api\medias\enums\MediaCatalogueOrderRefusal ;

/**
 * An order of the catalogues refused : nothing is written. It names the keys at fault.
 *
 * ```php
 * try
 * {
 *     $catalogues->order( [ 'logos' , 'photos' ] ) ;
 * }
 * catch ( MediaCatalogueOrderRefusedException $exception )
 * {
 *     $exception->reason ;  // 'catalogues'
 *     $exception->missing ; // [ 'documents' ]
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\exceptions
 */
class MediaCatalogueOrderRefusedException extends RuntimeException
{
    /**
     * Creates the refusal.
     *
     * @param string         $reason     Why : a value of {@see MediaCatalogueOrderRefusal}.
     * @param string         $message    What the refusal says.
     * @param list<string>   $duplicates The keys sent more than once.
     * @param list<string>   $unknown    The keys sent that name no catalogue.
     * @param list<string>   $archived   The keys sent that name an archived catalogue.
     * @param list<string>   $missing    The keys of the active catalogues left out.
     * @param Throwable|null $previous   The cause.
     */
    public function __construct
    (
        public readonly string $reason     ,
        string                 $message    ,
        public readonly array  $duplicates = [] ,
        public readonly array  $unknown    = [] ,
        public readonly array  $archived   = [] ,
        public readonly array  $missing    = [] ,
        ?Throwable             $previous   = null
    )
    {
        parent::__construct( $message , 0 , $previous ) ;
    }

    /**
     * Returns the keys at fault, by what is wrong with them : only the lists that hold some.
     *
     * @return array<string, list<string>>
     */
    public function keys() :array
    {
        return array_filter
        ([
            MediaCatalogueOrder::DUPLICATES => $this->duplicates ,
            MediaCatalogueOrder::UNKNOWN    => $this->unknown    ,
            MediaCatalogueOrder::ARCHIVED   => $this->archived   ,
            MediaCatalogueOrder::MISSING    => $this->missing    ,
        ] , static fn( array $keys ) :bool => $keys !== [] ) ;
    }
}
