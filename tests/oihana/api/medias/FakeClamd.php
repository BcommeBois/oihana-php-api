<?php

namespace tests\oihana\api\medias ;

use RuntimeException ;

/**
 * Starts a false `clamd` (`clamd.php`) in a process of its own, on a socket of the temporary directory, and stops it.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class FakeClamd
{
    /**
     * Starts the daemon, and waits until it listens.
     *
     * @param string $answer What it says of any file, as `stream: OK`, or one of the ways it fails, as `clamd.php` names them.
     */
    public function __construct( string $answer )
    {
        $this->path    = sys_get_temp_dir() . '/clamd-' . bin2hex( random_bytes( 6 ) ) ;
        $this->address = 'unix://' . $this->path ;

        $process = proc_open( [ PHP_BINARY , __DIR__ . '/clamd.php' , $this->address , $answer ] , [ 1 => [ 'pipe' , 'w' ] ] , $pipes ) ;

        if ( !is_resource( $process ) || fgets( $pipes[ 1 ] ) !== "ready\n" )
        {
            throw new RuntimeException( 'The false clamd does not start.' ) ;
        }

        $this->process = $process ;
    }

    /**
     * The address of its socket.
     */
    public readonly string $address ;

    /**
     * The path of its socket.
     */
    private readonly string $path ;

    /**
     * Its process.
     *
     * @var resource
     */
    private $process ;

    /**
     * Stops the daemon, and removes its socket.
     */
    public function stop() :void
    {
        proc_terminate( $this->process ) ;
        proc_close( $this->process ) ;

        if ( file_exists( $this->path ) )
        {
            unlink( $this->path ) ;
        }
    }
}
