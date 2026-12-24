<?php

namespace tests\oihana\api\medias ;

use Closure ;
use Throwable ;

use oihana\api\medias\enums\MediaScanVerdict ;
use oihana\api\medias\exceptions\MediaScannerUnavailableException ;
use oihana\api\medias\MediaScan ;
use oihana\api\medias\MediaScanner ;

/**
 * An examiner of the tests : it says what it is told to say.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class FakeMediaScanner implements MediaScanner
{
    /**
     * What happens while a file is examined.
     *
     * @var (Closure(string):void)|null
     */
    public ?Closure $during = null ;

    /**
     * What an examination throws.
     */
    public ?Throwable $error = null ;

    /**
     * What the files examined hold.
     *
     * @var list<string>
     */
    public array $files = [] ;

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
        if ( !$this->works )
        {
            throw new MediaScannerUnavailableException( 'The examiner is stopped.' ) ;
        }

        $this->files[] = (string) file_get_contents( $file ) ;

        if ( $this->during !== null )
        {
            ( $this->during )( $file ) ;
        }

        return $this->error === null ? ( $this->says ?? new MediaScan( MediaScanVerdict::CLEAN ) ) : throw $this->error ;
    }

    public function version() :string
    {
        return $this->works ? 'Examiner 1.0' : throw new MediaScannerUnavailableException( 'The examiner is stopped.' ) ;
    }
}
