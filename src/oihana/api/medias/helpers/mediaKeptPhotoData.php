<?php

namespace oihana\api\medias\helpers ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;

/**
 * Returns the data of a photo a record keeps : the rule of its catalogue for each data ({@see Catalogue::photoRule()}),
 * then the choice of the sending, which never keeps more than the catalogue allows.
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
 * ```
 *
 * @param Catalogue            $catalogue The catalogue of the media.
 * @param array<mixed, mixed>  $choices   The choices of the sending : `keep` or `drop` by data of {@see MediaPhotoData}.
 *
 * @return list<string> The data kept, in alphabetical order.
 *
 * @throws InvalidArgumentException When a choice names a data the media library does not know, or is neither `keep`
 *                                  nor `drop`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaKeptPhotoData( Catalogue $catalogue , array $choices = [] ) :array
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

    $kept = [] ;

    foreach ( MediaPhotoData::enums() as $data )
    {
        if ( !is_string( $data ) )
        {
            continue ;
        }

        $rule   = $catalogue->photoRule( $data ) ;
        $choice = $choices[ $data ] ?? null ;

        if ( $rule === MediaPhotoRule::KEEP ? $choice !== MediaPhotoRule::DROP : $rule === MediaPhotoRule::ASK && $choice === MediaPhotoRule::KEEP )
        {
            $kept[] = $data ;
        }
    }

    return $kept ;
}
