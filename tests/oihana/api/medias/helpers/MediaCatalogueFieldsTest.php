<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\files\enums\ImageFit ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaCatalogueFields ;

/**
 * A catalogue as its reader sees it : the rules a screen needs, what the reader may do in it, how many media it holds.
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaCatalogueFields' )]
final class MediaCatalogueFieldsTest extends TestCase
{
    public function testACatalogueOfImagesShowsItsRulesItsCopiesAndWhatItKeepsOfAPhoto() :void
    {
        $posters = new Catalogue
        (
            'posters' ,
            'Posters' ,
            [ 'image/*' , 'image/svg+xml' ] ,
            1048576 ,
            public        : true ,
            maxPixels     : 40000000 ,
            duplicates    : MediaDuplicates::REUSE ,
            trashDays     : 14 ,
            maxTotalBytes : 5368709120 ,
            photoData     : [ 'location' => 'drop' ] ,
            sizes         : [ new MediaSize( 'thumb' , 160 , 160 , ImageFit::COVER ) , new MediaSize( 'medium' , 640 ) ]
        ) ;

        $this->assertSame
        (
            [
                'key'        => 'posters' ,
                'name'       => 'Posters' ,
                'mimeTypes'  => [ 'image/*' , 'image/svg+xml' ] ,
                'maxBytes'   => 1048576 ,
                'maxPixels'  => 40000000 ,
                'duplicates' => 'reuse' ,
                'trashDays'  => 14 ,
                'photoData'  =>
                [
                    'author'      => 'keep' ,
                    'camera'      => 'keep' ,
                    'caption'     => 'keep' ,
                    'dateCreated' => 'keep' ,
                    'keywords'    => 'keep' ,
                    'location'    => 'drop' ,
                ] ,
                'sizes'      =>
                [
                    [ 'name' => 'thumb'  , 'width' => 160 , 'height' => 160 , 'fit' => 'cover'   ] ,
                    [ 'name' => 'medium' , 'width' => 640 ,                   'fit' => 'contain' ] ,
                ] ,
                'public'     => true ,
                'can'        => [ 'upload' => true , 'manage' => false ] ,
                'total'      => 128 ,
            ] ,
            mediaCatalogueFields( $posters , [ 'upload' => true , 'manage' => false ] , 128 )
        ) ;
    }

    public function testWhatBelongsToTheInstallationStaysOut() :void
    {
        $posters = new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , maxPixels : 1000 , storage : 'disk' , maxTotalBytes : 4096 , formats : [ 'webp' , 'jpeg' ] , quality : 70 ) ;

        $fields = mediaCatalogueFields( $posters , [] , 0 ) ;

        foreach ( [ 'storage' , 'maxTotalBytes' , 'copies' , 'formats' , 'quality' ] as $name )
        {
            $this->assertArrayNotHasKey( $name , $fields , $name ) ;
        }
    }

    public function testACatalogueOfDocumentsHasNoPhotoDataNoPixelsAndNoSizes() :void
    {
        $datasheets = new Catalogue( 'datasheets' , 'Datasheets' , [ 'application/pdf' ] , 2048 ) ;

        $fields = mediaCatalogueFields( $datasheets , [ 'upload' => false , 'manage' => false ] , 0 ) ;

        $this->assertArrayNotHasKey( 'photoData' , $fields ) ;
        $this->assertArrayNotHasKey( 'maxPixels' , $fields ) ;
        $this->assertSame( [] , $fields[ 'sizes' ] ) ;
        $this->assertSame( 0 , $fields[ 'total' ] ) ;
        $this->assertFalse( $fields[ 'public' ] ) ;
    }
}
