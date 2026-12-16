<?php

namespace oihana\api\helpers\http ;

use oihana\api\enums\UploadedFileKey ;

use Slim\Psr7\UploadedFile ;

/**
 * Turns the files PHP parsed — the `$_FILES` structure — into the tree of PSR-7 uploaded files
 * a request carries.
 *
 * PHP gives a field sent as a list (`photos[]`) one list per key rather than one entry per
 * file. This helper moves the index up a level, at any depth, so each file becomes an
 * {@see UploadedFile} at the place the form gave it :
 *
 * ```php
 * normalizeUploadedFiles
 * ([
 *     'photo'  => [ 'name' => 'a.jpg' , 'type' => 'image/jpeg' , 'tmp_name' => '/tmp/phpA' , 'error' => 0 , 'size' => 1024 ] ,
 *     'photos' => [ 'name' => [ 'b.jpg' , 'c.jpg' ] , 'tmp_name' => [ '/tmp/phpB' , '/tmp/phpC' ] , … ] ,
 * ]) ;
 * // [ 'photo' => UploadedFile , 'photos' => [ UploadedFile , UploadedFile ] ]
 * ```
 *
 * Each file is created as a SAPI upload : `moveTo()` goes through `move_uploaded_file()`, as for
 * the files of a `POST`. Slim holds the same code, but private
 * (`UploadedFile::parseUploadedFiles()`), and its public entry reads the global `$_FILES` —
 * which `request_parse_body()` never fills.
 *
 * @param array<array-key, mixed> $files The files as PHP parsed them.
 *
 * @return array<array-key, mixed> The tree of {@see UploadedFile}, keyed like the form fields.
 *
 * @package oihana\api\helpers\http
 * @author  Marc Alcaraz
 */
function normalizeUploadedFiles( array $files ) :array
{
    $normalized = [] ;

    foreach( $files as $field => $file )
    {
        if( !is_array( $file ) )
        {
            continue ;
        }

        if( !array_key_exists( UploadedFileKey::ERROR , $file ) )
        {
            $normalized[ $field ] = normalizeUploadedFiles( $file ) ;
            continue ;
        }

        $error = $file[ UploadedFileKey::ERROR ] ;

        if( is_array( $error ) )
        {
            $entries = [] ;

            foreach( array_keys( $error ) as $index )
            {
                foreach( [ UploadedFileKey::NAME , UploadedFileKey::TYPE , UploadedFileKey::TMP_NAME , UploadedFileKey::ERROR , UploadedFileKey::SIZE ] as $key )
                {
                    $values = $file[ $key ] ?? null ;
                    $entries[ $index ][ $key ] = is_array( $values ) ? ( $values[ $index ] ?? null ) : null ;
                }
            }

            $normalized[ $field ] = normalizeUploadedFiles( $entries ) ;
            continue ;
        }

        $tmpName = $file[ UploadedFileKey::TMP_NAME ] ?? null ;
        $name    = $file[ UploadedFileKey::NAME     ] ?? null ;
        $type    = $file[ UploadedFileKey::TYPE     ] ?? null ;
        $size    = $file[ UploadedFileKey::SIZE     ] ?? null ;

        $normalized[ $field ] = new UploadedFile
        (
            is_string( $tmpName ) ? $tmpName : '' ,
            is_string( $name    ) ? $name    : null ,
            is_string( $type    ) ? $type    : null ,
            is_int   ( $size    ) ? $size    : null ,
            is_int   ( $error   ) ? $error   : UPLOAD_ERR_NO_FILE ,
            true
        ) ;
    }

    return $normalized ;
}
