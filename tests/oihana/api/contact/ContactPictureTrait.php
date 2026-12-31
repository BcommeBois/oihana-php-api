<?php

namespace tests\oihana\api\contact ;

use Imagick ;
use ImagickPixel ;

/**
 * Makes the images of the tests, in a directory of their own, that goes with them.
 *
 * @package tests\oihana\api\contact
 * @author  Marc Alcaraz
 */
trait ContactPictureTrait
{
    /**
     * The files made, removed at the end of each test.
     *
     * @var list<string>
     */
    private array $pictures = [] ;

    protected function tearDown() :void
    {
        foreach( $this->pictures as $picture )
        {
            if( is_file( $picture ) )
            {
                unlink( $picture ) ;
            }
        }

        $this->pictures = [] ;
    }

    /**
     * Writes a file, and returns its path.
     */
    private function file( string $content ) :string
    {
        $path = (string) tempnam( sys_get_temp_dir() , 'contact-test-' ) ;

        file_put_contents( $path , $content ) ;

        return $this->pictures[] = $path ;
    }

    /**
     * Draws an image of one color, and returns its path.
     *
     * @param (callable(Imagick):mixed)|null $change What is done to it before it is written.
     */
    private function picture( int $width , int $height , string $format = 'png' , string $color = '#2060A0' , ?callable $change = null ) :string
    {
        $image = new Imagick() ;
        $image->newImage( $width , $height , new ImagickPixel( $color ) , $format ) ;

        if( $change !== null )
        {
            $change( $image ) ;
        }

        return $this->file( $image->getImageBlob() ) ;
    }

    /**
     * Opens a JPEG.
     */
    private function opened( string $jpeg ) :Imagick
    {
        $image = new Imagick() ;
        $image->readImageBlob( $jpeg ) ;

        return $image ;
    }
}
