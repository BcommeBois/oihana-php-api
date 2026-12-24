<?php

namespace oihana\api\medias\helpers ;

use ZipArchive ;

/**
 * Tells whether an office document asks for a password : nothing can look into it, and an antivirus may call it clean.
 *
 * - A Word, Excel or PowerPoint document is read by its container : the package of a recent one, the flag or the record that
 *   announces the password in an older one.
 * - An OpenDocument text, sheet or slide says in its manifest that its parts are encrypted.
 *
 * Any other file answers false : an archive or a PDF with a password is told by the examiner itself
 * ({@see \oihana\api\medias\MediaScanner}).
 *
 * ```php
 * mediaIsLocked( '/tmp/prices.xlsx' ) ; // true : it opens with a password
 * ```
 *
 * @param string $file The path of the file. It is read whole.
 *
 * @return bool False too for a file that cannot be read.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaIsLocked( string $file ) :bool
{
    $head = is_file( $file ) ? (string) @file_get_contents( $file , length : 8 ) : '' ;

    if ( str_starts_with( $head , "PK\x03\x04" ) )
    {
        $zip = new ZipArchive() ;

        if ( $zip->open( $file , ZipArchive::RDONLY ) !== true )
        {
            return false ;
        }

        // A manifest is a few kilobytes : what a trapped one would unfold to is not read.

        $manifest = (string) $zip->getFromName( 'META-INF/manifest.xml' , 1048576 ) ;

        $zip->close() ;

        return str_contains( $manifest , 'encryption-data' ) ;
    }

    if ( $head !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" )
    {
        return false ;
    }

    $content = (string) @file_get_contents( $file ) ;

    // The streams of the container that hold a document with a password : their names are in UTF-16.

    foreach ( [ 'EncryptedPackage' , 'EncryptedSummary' ] as $stream )
    {
        if ( str_contains( $content , mb_convert_encoding( $stream , 'UTF-16LE' , 'UTF-8' ) ) )
        {
            return true ;
        }
    }

    // Word : a document starts a sector of the container, and a bit of its head says it is encrypted.

    for ( $at = strpos( $content , "\xEC\xA5" ) ; $at !== false ; $at = strpos( $content , "\xEC\xA5" , $at + 2 ) )
    {
        if ( $at % 512 === 0 && ( ord( $content[ $at + 11 ] ?? "\0" ) & 1 ) === 1 )
        {
            return true ;
        }
    }

    // Excel : the record of the password follows the first one of the book, or the one that protects it from writing.

    return preg_match( '/\x09\x08[\x08\x10]\x00\x00[\x05\x06]\x05\x00(?:.{4}|.{12})(?:\x86\x00\x00\x00)?\x2F\x00[^\x00]\x00/s' , $content ) !== 0 ;
}
