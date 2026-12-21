<?php

namespace oihana\api\medias\helpers ;

use oihana\enums\Char ;

/**
 * Returns the path of files in an archive of a folder, each in the folders it lies in.
 *
 * Two names that differ only by their case are the same on Windows and on a Mac : the second one is numbered, before its
 * extension.
 *
 * ```php
 * mediaArchivePaths
 * (
 *     '200' ,
 *     [ '210' => [ '200' , 'Oak' ] ] ,
 *     [ '1' => [ '200' , 'plan.pdf' ] , '2' => [ '200' , 'Plan.pdf' ] , '3' => [ '210' , 'plan.pdf' ] ]
 * ) ;
 * // [ '1' => 'plan.pdf' , '2' => 'Plan (2).pdf' , '3' => 'Oak/plan.pdf' ]
 * ```
 *
 * @param string                                       $root    The key of the folder of the archive, not written.
 * @param array<array-key, array{0: string, 1: string}> $folders The folders under it, by key : the folder each lies in, and its name.
 * @param array<array-key, array{0: string, 1: string}> $files   The files, by key : the folder each lies in, and its name.
 *
 * @return array<array-key, string> The paths, by key ; a file whose folder is not given is left out.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaArchivePaths( string $root , array $folders , array $files ) :array
{
    $taken  = [] ;
    $paths  = [ $root => Char::EMPTY ] ;
    $placed = static function( string $folder , string $name , string $fallback ) use ( &$taken ) :string
    {
        $name      = mediaArchiveName( $name , $fallback ) ;
        $extension = pathinfo( $name , PATHINFO_EXTENSION ) ;
        $extension = $extension === Char::EMPTY || str_starts_with( $name , '.' ) ? Char::EMPTY : '.' . $extension ;
        $base      = $extension === Char::EMPTY ? $name : substr( $name , 0 , -strlen( $extension ) ) ;

        for ( $number = 2 ; isset( $taken[ $folder ][ mb_strtolower( $name ) ] ) ; $number++ )
        {
            $name = $base . ' (' . $number . ')' . $extension ;
        }

        $taken[ $folder ][ mb_strtolower( $name ) ] = true ;

        return $name ;
    } ;

    do
    {
        $found = false ;

        foreach ( $folders as $key => [ $parent , $name ] )
        {
            if ( isset( $paths[ $parent ] ) && !isset( $paths[ $key ] ) )
            {
                $paths[ $key ] = $paths[ $parent ] . $placed( $parent , $name , (string) $key ) . Char::SLASH ;
                $found         = true ;
            }
        }
    }
    while ( $found ) ;

    $written = [] ;

    foreach ( $files as $key => [ $parent , $name ] )
    {
        if ( isset( $paths[ $parent ] ) )
        {
            $written[ $key ] = $paths[ $parent ] . $placed( $parent , $name , (string) $key ) ;
        }
    }

    return $written ;
}
