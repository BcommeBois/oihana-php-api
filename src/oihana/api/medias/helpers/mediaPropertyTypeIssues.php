<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\MediaResources ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\enums\MediaPropertyIssue ;

/**
 * Returns what goes wrong with a property, from its type of resource :
 *
 * - {@see MediaPropertyIssue::UNKNOWN_RESOURCE} : its type is no longer declared ;
 * - {@see MediaPropertyIssue::SHAPE} : its type shows one media and the property is a list, or the other way round.
 *
 * A property its type does not show is no issue : `declared` tells it. A type that does not tell what it shows is not asked,
 * nor is a property read without its `resource`.
 *
 * ```php
 * mediaPropertyTypeIssues( [ 'resource' => 'products' , 'name' => 'image' , 'max' => 6 ] , $resources ) ; // [ 'shape' ]
 * ```
 *
 * @param array<mixed>   $property  The document of the property : its `resource`, its `name` and its `max`, 1 when it tells none.
 * @param MediaResources $resources The register of the types of resource.
 *
 * @return list<string> Each one of {@see MediaPropertyIssue} ; empty when nothing goes wrong.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPropertyTypeIssues( array $property , MediaResources $resources ) :array
{
    $resource = $property[ MediaPropertyField::RESOURCE ] ?? null ;
    $name     = $property[ MediaPropertyField::NAME     ] ?? null ;

    if ( !is_string( $resource ) )
    {
        return [] ;
    }

    $type = $resources->get( $resource ) ;

    if ( $type === null )
    {
        return [ MediaPropertyIssue::UNKNOWN_RESOURCE ] ;
    }

    $list = is_string( $name ) ? ( $type->fields[ $name ] ?? null ) : null ;

    return $list !== null && $list !== ( ( $property[ MediaPropertyField::MAX ] ?? 1 ) > 1 )
         ? [ MediaPropertyIssue::SHAPE ]
         : [] ;
}
