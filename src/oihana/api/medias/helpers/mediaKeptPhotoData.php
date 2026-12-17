<?php

namespace oihana\api\medias\helpers ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;

/**
 * Returns the data of a photo a record keeps : the rule of its catalogue for each data ({@see Catalogue::photoRule()}),
 * narrowed by the rule of the property the file is sent through, when there is one — the stricter of the two applies,
 * `drop` before `ask` before `keep` —, then the choice of the sending, which never keeps more than that rule allows.
 *
 * | Catalogue | Sending says nothing | Sending says `keep` | Sending says `drop` |
 * | :--       | :--                  | :--                 | :--                 |
 * | `keep`    | kept                 | kept                | dropped             |
 * | `ask`     | dropped              | kept                | dropped             |
 * | `drop`    | dropped              | dropped             | dropped             |
 *
 * ```php
 * // a catalogue that says nothing : every data kept but the position
 * mediaKeptPhotoData( $catalogue , [ 'location' => 'keep' , 'author' => 'drop' ] ) ;
 * // [ 'camera' , 'caption' , 'dateCreated' , 'keywords' , 'location' ]
 *
 * // a property that never keeps the camera : the choice of the sending cannot bring it back
 * mediaKeptPhotoData( $catalogue , [ 'camera' => 'keep' ] , [ 'camera' => 'drop' ] ) ;
 * ```
 *
 * @param Catalogue            $catalogue The catalogue of the media.
 * @param array<mixed, mixed>  $choices   The choices of the sending : `keep` or `drop` by data of {@see MediaPhotoData}.
 * @param array<string, string> $rules    The rules of a property : a rule of {@see MediaPhotoRule} by data, which only
 *                                        narrows that of the catalogue ; a rule it does not know is the strictest.
 *
 * @return list<string> The data kept, in alphabetical order.
 *
 * @throws InvalidArgumentException When a choice names a data the media library does not know, or is neither `keep`
 *                                  nor `drop`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaKeptPhotoData( Catalogue $catalogue , array $choices = [] , array $rules = [] ) :array
{
    foreach ( $choices as $data => $choice )
    {
        if ( !is_string( $data ) || !MediaPhotoData::includes( $data , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'A photo tells no data named "%s".' , $data ) ) ;
        }

        if ( $choice !== MediaPhotoRule::KEEP && $choice !== MediaPhotoRule::DROP )
        {
            throw new InvalidArgumentException( sprintf( 'The data "%s" of a photo is kept or dropped : "%s" or "%s".' , $data , MediaPhotoRule::KEEP , MediaPhotoRule::DROP ) ) ;
        }
    }

    $kept       = [] ;
    $strictness = [ MediaPhotoRule::DROP => 0 , MediaPhotoRule::ASK => 1 , MediaPhotoRule::KEEP => 2 ] ;

    foreach ( MediaPhotoData::enums() as $data )
    {
        if ( !is_string( $data ) )
        {
            continue ;
        }

        $rule   = $catalogue->photoRule( $data ) ;
        $narrow = $rules[ $data ] ?? MediaPhotoRule::KEEP ;
        $rule   = ( $strictness[ $narrow ] ?? 0 ) < ( $strictness[ $rule ] ?? 0 ) ? $narrow : $rule ;
        $choice = $choices[ $data ] ?? null ;

        if ( $rule === MediaPhotoRule::KEEP ? $choice !== MediaPhotoRule::DROP : $rule === MediaPhotoRule::ASK && $choice === MediaPhotoRule::KEEP )
        {
            $kept[] = $data ;
        }
    }

    return $kept ;
}
