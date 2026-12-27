<?php

namespace oihana\api\medias\helpers ;

use Casbin\Exceptions\CasbinException ;

use oihana\api\medias\Catalogues ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\enums\Char ;

/**
 * Returns the keys of the catalogues a person reads : those whose capability ({@see mediaCatalogueCapability()}) he holds on
 * the object of the media library.
 *
 * ```php
 * mediaReadableCatalogues( $catalogues , $enforcer , 'u42' , '/medias' ) ; // [ 'photos' , 'posters' ]
 * mediaReadableCatalogues( $catalogues , $enforcer , null  , '/medias' ) ; // []
 * ```
 *
 * @param Catalogues                       $catalogues The register of the catalogues.
 * @param CapabilityEnforcerInterface|null $enforcer   What tells the capabilities of a person.
 * @param mixed                            $userId     The identifier of the person, as the request holds it.
 * @param string                           $object     The object the capabilities of the catalogues are given on.
 *
 * @return list<string> Empty without a person or an enforcer.
 *
 * @throws CasbinException
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaReadableCatalogues( Catalogues $catalogues , ?CapabilityEnforcerInterface $enforcer , mixed $userId , string $object ) :array
{
    if ( $enforcer === null || !is_string( $userId ) || $userId === Char::EMPTY )
    {
        return [] ;
    }

    return array_values
    (
        array_filter
        (
            $catalogues->keys() ,
            static fn( string $key ) :bool => $enforcer->has( $userId , $object , mediaCatalogueCapability( $key ) )
        )
    ) ;
}
