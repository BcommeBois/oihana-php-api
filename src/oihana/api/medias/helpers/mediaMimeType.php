<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaTypes ;

use function oihana\files\getMimeType ;
use function oihana\files\getSoundMimeType ;
use function oihana\files\isTextFile ;
use function oihana\files\matchesMimeType ;
use function oihana\files\normalizeMimeType ;

/**
 * Returns the type of a file a catalogue receives : the one its content gives — or the one its tracks tell, for a sound in
 * the container of a video ({@see getSoundMimeType()}), and the one its name tells, for a text ({@see mediaTextType()}).
 *
 * A type told counts when the catalogue, the media library and the property all take it. One that any of them does not take
 * changes nothing : a catalogue of plain texts still takes a Markdown, as a plain text, and a catalogue of videos still
 * takes a voice, as a video.
 *
 * The type returned is not one the catalogue takes for all that : the caller checks it.
 *
 * ```php
 * mediaMimeType( $catalogue , $types , '/tmp/upload-7f3a' , [ 'README.md' ] ) ; // 'text/markdown'
 * ```
 *
 * @param Catalogue    $rules     The catalogue.
 * @param MediaTypes   $types     The types of file the media library takes.
 * @param string       $file      The path of the file.
 * @param list<mixed>  $names     The names the file may have, the surest first : the first that has an extension counts.
 * @param list<string> $mimeTypes The types the property takes ; none, any.
 *
 * @return string Empty when nothing tells it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaMimeType( Catalogue $rules , MediaTypes $types , string $file , array $names = [] , array $mimeTypes = [] ) :string
{
    $read = normalizeMimeType( getMimeType( $file ) ?? '' ) ;
    $name = array_find( $names , static fn( mixed $name ) :bool => is_string( $name ) && pathinfo( trim( $name ) , PATHINFO_EXTENSION ) !== '' ) ;

    $told = getSoundMimeType( $file ) ;

    if ( $told === null && is_string( $name ) && isTextFile( $file ) )
    {
        $told = mediaTextType( $read , $name , $types ) ;
    }

    $taken = $told !== null
          && $rules->admits( $told )
          && $types->admits( $told )
          && ( $mimeTypes === [] || matchesMimeType( $told , $mimeTypes ) ) ;

    return $taken ? $told : $read ;
}
