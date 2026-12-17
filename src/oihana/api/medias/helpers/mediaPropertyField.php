<?php

namespace oihana\api\medias\helpers ;

use InvalidArgumentException ;

use oihana\api\medias\MediaProperty ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;

/**
 * Adds to the fields of a model the field of a media property — read through the relation of the same name
 * ({@see mediaPropertyRelation()}) : one media (`Filter::EDGE`) or an ordered list (`Filter::EDGES`).
 *
 * The field keeps what an ordinary field may declare — `Field::SKINS`, `Field::REQUIRES`… —, given in `$options`.
 *
 * A property never takes the place of a field the model already declares, unless `$override` says so : the relation
 * then shows its media in the record, and the stored field stays in the base, untouched — it comes back when the
 * option is removed.
 *
 * ```php
 * mediaPropertyField( $fields , 'photos' , true , options : [ Field::SKINS => [ 'full' ] ] ) ;
 * mediaPropertyField( $fields , 'image'  , false ) ;                  // refused : `image` is already a field
 * mediaPropertyField( $fields , 'image'  , false , override : true ) ; // the media take its place
 * ```
 *
 * @param array<array-key, mixed> $fields   The fields of the model.
 * @param string                  $name     The name of the property — and of its relation.
 * @param bool                    $list     Whether the property holds a list : its `max` is more than one.
 * @param bool                    $override Whether the property takes the place of a field of the same name.
 * @param array<string, mixed>    $options  What the field declares besides its filter.
 *
 * @return array<array-key, mixed> The fields, with the field of the property.
 *
 * @throws InvalidArgumentException If the name is not one a property may have, if a field of the same name is
 *                                  declared without `$override`, or if `$options` declares a filter.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPropertyField( array $fields , string $name , bool $list , bool $override = false , array $options = [] ) :array
{
    if ( preg_match( MediaProperty::NAME_PATTERN , $name ) !== 1 )
    {
        throw new InvalidArgumentException( sprintf( 'The name of a media property must match %s, "%s" given.' , MediaProperty::NAME_PATTERN , $name ) ) ;
    }

    if ( array_key_exists( Field::FILTER , $options ) )
    {
        throw new InvalidArgumentException( sprintf( 'The field of the media property "%s" is read through its relation : it takes no filter.' , $name ) ) ;
    }

    if ( array_key_exists( $name , $fields ) && !$override )
    {
        throw new InvalidArgumentException( sprintf( 'The model already declares a field "%s" : a media property takes its place only with the option to override it.' , $name ) ) ;
    }

    $fields[ $name ] = [ Field::FILTER => $list ? Filter::EDGES : Filter::EDGE , ...$options ] ;

    return $fields ;
}
