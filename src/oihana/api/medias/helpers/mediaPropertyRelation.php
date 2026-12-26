<?php

namespace oihana\api\medias\helpers ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\api\medias\MediaProperty ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Traversal ;
use oihana\arango\enums\Scope ;
use oihana\arango\models\enums\filters\FilterComparator ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBindRef ;

/**
 * Returns the relation that shows the media of a property in the record of a resource — a definition for the
 * `AQL::EDGES` of its model, under the name of the property.
 *
 * - it walks the links of the resource ({@see MediaLinkField}), and keeps those of the property — on the link ;
 * - it keeps the media the caller reads : of a catalogue bound to {@see MediaRelation::BIND}, out of the trash and of any closed folder. A media
 *   it does not keep is absent, without an error : a property of one media is then `null` ;
 * - it sorts them by their place, then by the key of the link.
 *
 * ```php
 * AQL::BINDS => mediaRelationBinds() ,
 * AQL::EDGES =>
 * [
 *     'cover'  => mediaPropertyRelation( 'shopHasMedia' , 'cover'  , '/medias' ) ,
 *     'photos' => mediaPropertyRelation( 'shopHasMedia' , 'photos' , '/medias' ) ,
 * ] ,
 * AQL::FIELDS => mediaPropertyField( mediaPropertyField( $fields , 'cover' , false ) , 'photos' , true ) ,
 * ```
 *
 * ```aql
 * LET photos = ( FOR vertex, edge IN OUTBOUND doc shop_has_media OPTIONS {…}
 *                FILTER (vertex.catalogue IN @mediaRelationCatalogues && vertex.closedIn == null && vertex.trashed == null) && edge.property == 'photos'
 *                SORT edge.position ASC, edge._key ASC RETURN … )
 * ```
 *
 * The controller of the resource binds the catalogues and gives the media their copies
 * ({@see \oihana\api\medias\controllers\traits\MediaRelationTrait}). What reads the model without it needs the default of
 * {@see mediaRelationBinds()} : else the base refuses the query.
 *
 * @param string                    $edges    The model of the links — an instance, or its service in the container.
 * @param string                    $property The name of the property : `photos`.
 * @param string                    $path     The path of the media library, to build the address of a media.
 * @param array<string, mixed>|null $fields   The fields of a media ; null for {@see mediaRelationFields()}.
 *
 * @return array<string, mixed>
 *
 * @throws InvalidArgumentException If the name of the property is not one a property may have.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPropertyRelation( string $edges , string $property , string $path , ?array $fields = null ) :array
{
    if ( preg_match( MediaProperty::NAME_PATTERN , $property ) !== 1 )
    {
        throw new InvalidArgumentException( sprintf( 'The name of a media property must match %s, "%s" given.' , MediaProperty::NAME_PATTERN , $property ) ) ;
    }

    return
    [
        AQL::MODEL      => $edges ,
        AQL::DIRECTION  => Traversal::OUTBOUND ,
        AQL::EDGE_WHERE => [ MediaLinkField::PROPERTY , FilterComparator::EQ , $property ] ,
        AQL::WHERE      =>
        [
            [ MediaProp::CATALOGUE , FilterComparator::IN , aqlBindRef( MediaRelation::BIND ) ] ,
            [ MediaProp::CLOSED_IN , FilterComparator::EQ , null ] ,
            [ MediaProp::TRASHED   , FilterComparator::EQ , null ] ,
        ] ,
        AQL::SORT       =>
        [
            MediaLinkField::POSITION => Scope::EDGE ,
            Schema::_KEY             => Scope::EDGE ,
        ] ,
        AQL::FIELDS     => $fields ?? mediaRelationFields( $path ) ,
    ] ;
}
