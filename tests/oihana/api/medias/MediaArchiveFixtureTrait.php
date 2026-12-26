<?php

namespace tests\oihana\api\medias ;

use ZipArchive ;

/**
 * An archive of the media of a catalogue, made by hand : what its description tells, and the files it holds.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
trait MediaArchiveFixtureTrait
{
    /**
     * Writes an archive.
     *
     * @param string                    $file     Its path.
     * @param array<string, mixed>      $manifest What its description tells, over an empty one of the catalogue `posters`.
     * @param array<int|string, string> $contents The contents : named by their hash, or by the name given.
     */
    private static function archive( string $file , array $manifest = [] , array $contents = [] ) :string
    {
        $manifest += [ 'version' => 1 , 'catalogue' => 'posters' , 'folders' => [] , 'medias' => [] ] ;

        return self::zipped( $file , [ 'manifest.json' => json_encode( $manifest , JSON_THROW_ON_ERROR ) , ...self::named( $contents ) ] ) ;
    }

    /**
     * Names the contents as an archive does.
     *
     * @param array<int|string, string> $contents
     *
     * @return array<string, string>
     */
    private static function named( array $contents ) :array
    {
        $named = [] ;

        foreach ( $contents as $name => $content )
        {
            $named[ 'files/' . ( is_int( $name ) ? hash( 'sha256' , $content ) : $name ) ] = $content ;
        }

        return $named ;
    }

    /**
     * Writes a ZIP.
     *
     * @param array<string, string> $entries The contents, by name.
     */
    private static function zipped( string $file , array $entries ) :string
    {
        $zip = new ZipArchive() ;
        $zip->open( $file , ZipArchive::CREATE | ZipArchive::OVERWRITE ) ;

        foreach ( $entries as $name => $content )
        {
            $zip->addFromString( $name , $content ) ;
        }

        $zip->close() ;

        return $file ;
    }

    /**
     * What an archive tells of a file.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function told( string $content , string $name , array $fields = [] ) :array
    {
        return
        [
            'encodingFormat' => 'text/plain' ,
            'name'           => $name ,
            'nature'         => 'hosted' ,
            'provenance'     => 'uploaded' ,
            'sha256'         => hash( 'sha256' , $content ) ,
            ...$fields ,
        ] ;
    }
}
