<?php

namespace oihana\api\medias\helpers ;

/**
 * Writes a zip archive of one file, stored as it is, in memory : a sample to check what examines the files.
 *
 * ```php
 * mediaZipEntry( 'note.txt' , 'Hello' ) ;                      // an archive any tool opens
 * mediaZipEntry( 'note.txt' , random_bytes( 32 ) , true ) ;    // one that says its content is encrypted
 * ```
 *
 * @param string $name      The name of the file.
 * @param string $content   Its content.
 * @param bool   $encrypted Whether the archive says the content is encrypted. Nothing is encrypted here : give bytes nobody
 *                          reads, twelve at least.
 *
 * @return string The bytes of the archive.
 */
function mediaZipEntry( string $name , string $content , bool $encrypted = false ) :string
{
    $flags = $encrypted ? 1 : 0 ;
    $size  = strlen( $content ) ;
    $plain = $encrypted ? max( 0 , $size - 12 ) : $size ; // The first twelve bytes are the header of the encryption.
    $date  = ( 1 << 5 ) | 1 ;                             // The first of January 1980, the first day of the format.

    // What the two headers share : version needed, flags, method (0, stored), time, date, checksum, sizes, length of the name, of the extra.

    $common = pack( 'vvvvvVVVvv' , 20 , $flags , 0 , 0 , $date , crc32( $content ) , $size , $plain , strlen( $name ) , 0 ) ;

    $local   = "PK\x03\x04" . $common . $name . $content ;
    $central = "PK\x01\x02" . pack( 'v' , 20 ) . $common . pack( 'vvvVV' , 0 , 0 , 0 , 0 , 0 ) . $name ;
    $end     = "PK\x05\x06" . pack( 'vvvvVVv' , 0 , 0 , 1 , 1 , strlen( $central ) , strlen( $local ) , 0 ) ;

    return $local . $central . $end ;
}
