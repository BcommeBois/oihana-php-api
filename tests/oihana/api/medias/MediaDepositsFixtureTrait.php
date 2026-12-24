<?php

namespace tests\oihana\api\medias ;

use Imagick ;
use ImagickPixel ;

use oihana\api\medias\MediaDepositExaminer ;
use oihana\api\medias\MediaDeposits ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaShareEvents ;
use oihana\api\medias\Storages ;
use oihana\files\storage\DiskStorage ;

use xyz\oihana\schema\medias\MediaDeposit ;

/**
 * The files sent by the share links of the tests, over {@see MediaShareLinksFixtureTrait} : the link 9001 takes the images of
 * Jane Doe into « Decks » (200), for Lea (73005).
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
trait MediaDepositsFixtureTrait
{
    use MediaShareLinksFixtureTrait ;

    /**
     * The link that takes files.
     */
    protected object $door ;

    /**
     * The files of the test : what is sent, the waiting room and the library.
     */
    protected string $files ;

    /**
     * The media of the library.
     */
    protected MediaRecordsModel $library ;

    /**
     * The journal of the shares.
     */
    protected MediaShareEventsModel $lines ;

    /**
     * What examines the files.
     */
    protected FakeMediaScanner $scanner ;

    /**
     * The folders of the library.
     */
    protected MediaFoldersModel $tree ;

    /**
     * The deposits kept.
     */
    protected MediaDepositsModel $waiting ;

    /**
     * The directory of the waiting room.
     */
    protected RoomStorage $yard ;

    /**
     * Opens the waiting room.
     */
    protected function openRoom() :void
    {
        $this->files = sys_get_temp_dir() . '/medias-deposits-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->files . '/room'    , 0700 , true ) ;
        mkdir( $this->files . '/storage' , 0700 , true ) ;

        $this->openLinks() ;
        $this->takeDeposits() ;

        $this->door    = $this->depositLink() ;
        $this->library = new MediaRecordsModel() ;
        $this->lines   = new MediaShareEventsModel() ;
        $this->scanner = new FakeMediaScanner() ;
        $this->tree    = new MediaFoldersModel() ;
        $this->waiting = new MediaDepositsModel() ;
        $this->yard    = new RoomStorage( new DiskStorage( $this->files . '/room' ) , 10 * 1024 ** 3 ) ;

        $this->tree->folders[] = [ '_key' => '200' , 'name' => 'Decks' , 'catalogue' => 'posters' , 'isPartOf' => null , 'ancestors' => [] ] ;
    }

    /**
     * What examines the deposits.
     */
    protected function examiner() :MediaDepositExaminer
    {
        return new MediaDepositExaminer
        (
            $this->room() ,
            $this->scanner ,
            new MediaRecorder( $this->catalogues , new Storages( [ 'disk' => new DiskStorage( $this->files . '/storage' ) ] ) , $this->library , fn() :string => $this->now ) ,
            new MediaFolders( $this->tree , $this->library ) ,
            new MediaShareEvents( $this->lines )
        ) ;
    }

    /**
     * The path of a PNG of the test.
     */
    protected function picture( string $color = 'white' , int $width = 20 ) :string
    {
        $file  = $this->files . '/' . $color . '-' . $width . '.png' ;
        $image = new Imagick() ;

        $image->newImage( $width , 10 , new ImagickPixel( $color ) ) ;
        $image->setImageFormat( 'png' ) ;
        $image->writeImage( $file ) ;

        return $file ;
    }

    /**
     * The waiting room.
     */
    protected function room( int $keepDays = MediaDeposits::KEEP_DAYS ) :MediaDeposits
    {
        return new MediaDeposits( $this->waiting , $this->yard , $this->links , $this->catalogues , keepDays : $keepDays , clock : fn() :string => $this->now ) ;
    }

    /**
     * Receives a file by the link.
     */
    protected function send( ?string $file = null , ?string $name = 'plan.png' ) :MediaDeposit
    {
        $deposit = $this->room()->receive( $this->door , $file ?? $this->picture() , $name )[ 0 ] ;

        return $deposit instanceof MediaDeposit ? $deposit : new MediaDeposit() ;
    }

    /**
     * The state of a deposit.
     */
    protected static function statusOf( ?object $deposit ) :?string
    {
        return $deposit instanceof MediaDeposit ? $deposit->status : null ;
    }

    /**
     * Fields of the only deposit kept, or of the one of a key.
     *
     * @return list<mixed>
     */
    protected function told( string ...$fields ) :array
    {
        $deposit = $this->waiting->deposits[ array_key_first( $this->waiting->deposits ) ?? '' ] ?? [] ;

        return array_map( static fn( string $field ) :mixed => $deposit[ $field ] ?? null , array_values( $fields ) ) ;
    }

    /**
     * What the link has taken : its files and its bytes.
     *
     * @return array{mixed, mixed}
     */
    protected function taken() :array
    {
        return [ $this->records->links[ '9001' ][ 'files' ] ?? null , $this->records->links[ '9001' ][ 'bytes' ] ?? null ] ;
    }
}
