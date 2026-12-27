<?php

namespace tests\oihana\api\medias ;

use FilesystemIterator ;
use Imagick ;
use ImagickPixel ;
use RecursiveDirectoryIterator ;
use RecursiveIteratorIterator ;
use SplFileInfo ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaPortraits ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaReleaser ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\files\enums\ImageFit ;
use oihana\files\storage\DiskStorage ;

use Slim\Psr7\UploadedFile ;

use tests\oihana\api\medias\controllers\MediasControllerTestCase ;

/**
 * What the tests of the photo of the persons share : a catalogue `avatars` with two square copies, 8 and 16 pixels wide, and
 * a type `users` whose property `image` holds one photo, erased when it leaves, at least 10 pixels wide.
 *
 * The persons are fictional.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
abstract class PortraitTestCase extends MediasControllerTestCase
{
    /**
     * The address of the persons.
     */
    protected const string USERS = 'https://api.example.org/users' ;

    protected MediaAttacher $attacher ;

    protected MediaLinksModel $links ;

    protected MediaPortraits $portraits ;

    protected MediaProperties $properties ;

    protected MediaResource $users ;

    protected function setUp() :void
    {
        parent::setUp() ;

        mkdir( $this->work . '/copies' , 0700 ) ;

        $sizes = [ new MediaSize( 'small' , 8 , 8 , ImageFit::COVER ) , new MediaSize( 'medium' , 16 , 16 , ImageFit::COVER ) ] ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'avatars' , 'Avatars' , [ 'image/jpeg' , 'image/png' ] , 1048576 , maxPixels : 1000000 , duplicates : $this->duplicates() , sizes : $sizes ) ,
        ]) ;

        $this->storages   = new Storages( [ 'disk' => new DiskStorage( $this->root ) ] , [ 'disk' => new DiskStorage( $this->work . '/copies' ) ] ) ;
        $this->links      = new MediaLinksModel() ;
        $this->users      = new MediaResource( 'users' , 'users' , 'models:users' , '/users' ) ;
        $this->properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $this->users ] ) , $this->catalogues ) ;

        $this->properties->create( [ 'resource' => 'users' , 'name' => 'image' , 'catalogues' => [ 'avatars' ] , 'max' => 1 , 'minWidth' => 10 , 'onRemove' => 'purge' ] ) ;

        $this->attacher  = new MediaAttacher( $this->links , $this->records , $this->properties , 'medias' ) ;
        $this->portraits = new MediaPortraits
        (
            $this->attacher ,
            $this->recorder() ,
            $this->releaser() ,
            $this->purger() ,
            $this->records ,
            $this->catalogues ,
            $this->users ,
            self::USERS
        ) ;
    }

    /**
     * The rule of the catalogue for a file it holds already.
     */
    protected function duplicates() :string
    {
        return MediaDuplicates::ALLOW ;
    }

    /**
     * What becomes of a photo that leaves.
     */
    protected function releaser() :MediaReleaser
    {
        return new MediaReleaser( $this->attacher , $this->properties , $this->records , $this->purger() , $this->catalogues ) ;
    }

    /**
     * The files the storage of the originals holds, or that of the copies.
     */
    protected function stored( bool $copies = false ) :int
    {
        $files = 0 ;

        foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $copies ? $this->work . '/copies' : $this->root , FilesystemIterator::SKIP_DOTS ) ) as $file )
        {
            $files += $file instanceof SplFileInfo && $file->isFile() ? 1 : 0 ;
        }

        return $files ;
    }

    /**
     * Writes a square image, and returns its path.
     */
    protected function photo( string $color = 'white' , int $width = 20 ) :string
    {
        $path  = $this->work . '/' . bin2hex( random_bytes( 4 ) ) . '.png' ;
        $image = new Imagick() ;

        $image->newImage( $width , $width , new ImagickPixel( $color ) ) ;
        $image->setImageFormat( 'png' ) ;
        $image->writeImage( $path ) ;

        return $path ;
    }

    /**
     * A file, as a form sends it.
     */
    protected static function sent( string $path , int $error = UPLOAD_ERR_OK ) :UploadedFile
    {
        return new UploadedFile( $path , 'lea-martin-id-card.png' , 'image/png' , (int) filesize( $path ) , $error ) ;
    }
}
