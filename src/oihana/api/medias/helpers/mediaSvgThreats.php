<?php

namespace oihana\api\medias\helpers ;

use LogicException ;

use oihana\files\enums\SvgThreat ;
use oihana\files\exceptions\StorageException ;
use oihana\files\storage\Storage ;

use function oihana\files\images\getSvgThreats ;

/**
 * Reads a SVG a storage keeps, and tells what makes it unsafe ({@see getSvgThreats()}).
 *
 * A storage that keeps no local file gives its content, read from a temporary file that goes at once. A SVG that is not
 * there cannot be called safe : it is `unreadable`.
 *
 * ```php
 * mediaSvgThreats( $storages->get( 'disk' ) , $sha256 ) ; // [ 'event' , 'script' ]
 * ```
 *
 * @param Storage|null $storage The storage ; null when it is no longer declared.
 * @param string       $sha256  The hash of the file.
 *
 * @return list<string> Values of {@see SvgThreat}, sorted ; empty when the SVG is safe.
 *
 * @throws LogicException   When no temporary file can be made.
 * @throws StorageException When the storage cannot be read.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaSvgThreats( ?Storage $storage , string $sha256 ) :array
{
    if ( $storage === null || !$storage->has( $sha256 ) )
    {
        return [ SvgThreat::UNREADABLE ] ;
    }

    $path = $storage->path( $sha256 ) ;

    if ( $path !== null )
    {
        return getSvgThreats( $path ) ;
    }

    $temporary = tempnam( sys_get_temp_dir() , 'media-svg-' ) ;

    if ( $temporary === false )
    {
        throw new LogicException( 'No temporary file can be made to read a SVG.' ) ;
    }

    try
    {
        $stream = $storage->open( $sha256 ) ;

        try
        {
            file_put_contents( $temporary , $stream ) ;
        }
        finally
        {
            fclose( $stream ) ;
        }

        return getSvgThreats( $temporary ) ;
    }
    finally
    {
        unlink( $temporary ) ;
    }
}
