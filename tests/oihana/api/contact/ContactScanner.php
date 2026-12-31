<?php

namespace tests\oihana\api\contact ;

use oihana\medias\enums\MediaScanVerdict ;
use oihana\medias\exceptions\MediaScannerUnavailableException ;
use oihana\medias\MediaScan ;
use oihana\medias\MediaScanner ;

/**
 * An antivirus in memory : it says what the test wants.
 *
 * @package tests\oihana\api\contact
 * @author  Marc Alcaraz
 */
final class ContactScanner implements MediaScanner
{
    /**
     * How many files it examined.
     */
    public int $examined = 0 ;

    /**
     * What it says of a file ; null : it is clean.
     */
    public ?MediaScan $says = null ;

    /**
     * Whether it answers.
     */
    public bool $works = true ;

    public function scan( string $file ) :MediaScan
    {
        if( !$this->works )
        {
            throw new MediaScannerUnavailableException( 'The examiner is stopped.' ) ;
        }

        $this->examined++ ;

        return $this->says ?? new MediaScan( MediaScanVerdict::CLEAN ) ;
    }

    public function version() :string
    {
        return 'Examiner 1.0' ;
    }
}
