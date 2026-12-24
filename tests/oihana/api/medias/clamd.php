<?php

/**
 * A false `clamd`, for the tests : it speaks the protocol of ClamAV on a socket, and examines nothing.
 *
 * It is started by {@see \tests\oihana\api\medias\FakeClamd}, in a process of its own : `php clamd.php <address> <answer>`.
 * `<answer>` is what it says of any file, or one of the ways it fails, below. It answers one call after another, until it is
 * stopped.
 */

[ , $address , $answer ] = $argv ;

$server = stream_socket_server( $address ) ;

if ( $server === false )
{
    exit( 1 ) ;
}

echo "ready\n" ;

while ( $client = stream_socket_accept( $server , 60 ) )
{
    $command = stream_get_line( $client , 64 , "\0" ) ;

    if ( $command === 'zVERSION' )
    {
        fwrite( $client , ( $answer === 'mute version' ? 'UNKNOWN COMMAND' : 'ClamAV 1.4.6/27860/Tue Dec 22 08:24:11 2026' ) . "\0" ) ;
        fclose( $client ) ;

        continue ;
    }

    if ( $command !== 'zINSTREAM' )
    {
        fwrite( $client , "UNKNOWN COMMAND\0" ) ;
        fclose( $client ) ;

        continue ;
    }

    if ( $answer === 'too early' ) // it says all is well at once, and reads the rest without looking at it
    {
        fwrite( $client , "stream: OK\0" ) ;
        stream_get_contents( $client ) ;
        fclose( $client ) ;

        continue ;
    }

    if ( $answer === 'too large' ) // it reads one piece, refuses, and hangs up while the rest is sent
    {
        fread( $client , 1024 ) ;
        fwrite( $client , "INSTREAM size limit exceeded. ERROR\0" ) ;
        fclose( $client ) ;

        continue ;
    }

    $content = hash_init( 'sha256' ) ;

    while ( true )
    {
        $length = stream_get_contents( $client , 4 ) ;

        if ( strlen( (string) $length ) !== 4 )
        {
            fclose( $client ) ;

            continue 2 ;
        }

        $size = unpack( 'N' , $length )[ 1 ] ;

        if ( $size === 0 )
        {
            break ;
        }

        hash_update( $content , stream_get_contents( $client , $size ) ) ;
    }

    match ( $answer )
    {
        'silence' => sleep( 5 ) ,
        'cut'     => fwrite( $client , 'stream: O' ) ,
        'endless' => @fwrite( $client , str_repeat( 'x' , 200000 ) ) ,
        'pieces'  => array_map( static function( string $piece ) use ( $client ) :void { fwrite( $client , $piece ) ; usleep( 20000 ) ; } , [ 'stre' , 'am: O' , "K\0" ] ) ,
        'hash'    => fwrite( $client , 'stream: ' . hash_final( $content ) . " FOUND\0" ) ,
        default   => fwrite( $client , $answer . "\0" ) ,
    } ;

    fclose( $client ) ;
}
