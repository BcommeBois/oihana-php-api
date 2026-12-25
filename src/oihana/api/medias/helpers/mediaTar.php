<?php

namespace oihana\api\medias\helpers ;

/**
 * Writes a tar archive, not compressed, in memory : a sample to check what examines the files.
 *
 * ```php
 * mediaTar( [ 'note.txt' => 'Hello' , 'list.csv' => 'a;b' ] ) ; // an archive any tool opens
 * ```
 *
 * @param array<string, string> $files The contents by name, in their order. A name is short : a hundred bytes at most.
 *
 * @return string The bytes of the archive.
 */
function mediaTar( array $files ) :string
{
    $block = 512 ; // All is written by blocks of this size, in this format.
    $tar   = '' ;

    foreach ( $files as $name => $content )
    {
        // Name, mode, owner, group, size, date, checksum (spaces while it is counted), kind (0 : a file), link, format, its version.

        $header = str_pad( pack( 'a100a8a8a8a12a12a8a1a100a6a2' , $name , '0000644' , '0000000' , '0000000' , sprintf( '%011o' , strlen( $content ) ) , sprintf( '%011o' , 0 ) , str_repeat( ' ' , 8 ) , '0' , '' , "ustar\0" , '00' ) , $block , "\0" ) ;
        $sum    = sprintf( "%06o\0 " , array_sum( (array) unpack( 'C*' , $header ) ) ) ;

        $tar .= substr_replace( $header , $sum , 148 , 8 ) . $content . str_repeat( "\0" , ( $block - strlen( $content ) % $block ) % $block ) ;
    }

    return $tar . str_repeat( "\0" , 2 * $block ) ; // Two empty blocks tell the end.
}
