<?php

namespace tests\oihana\api\help ;

use oihana\api\help\HelpMedias ;
use oihana\api\help\HelpReader ;
use oihana\api\help\HelpRegister ;
use oihana\files\storage\DiskStorage ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\enums\MediaProvenance ;
use oihana\medias\MediaAttacher ;
use oihana\medias\MediaProperties ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;
use oihana\medias\MediaSize ;
use oihana\medias\Storages ;

use tests\oihana\api\medias\controllers\MediasControllerTestCase ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * What the tests of the media of the guides share : a catalogue `help`, whose images have two copies, 5 and 10 pixels wide, a
 * catalogue `posters`, and the property `medias` of the guides, which takes three media of the first one.
 *
 * The media 1, 2 and 3 are images of `help`, 4 is a drawing of `help`, 5 is an image of `posters`.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
abstract class HelpMediasTestCase extends MediasControllerTestCase
{
    /**
     * The short name of the guide.
     */
    protected const string GUIDE = 'from-basket-to-quote' ;

    /**
     * The address of the guides.
     */
    protected const string URL = 'https://api.example.org/help' ;

    protected HelpModel $guides ;

    protected MediaLinksModel $links ;

    protected RecordingLogger $logger ;

    protected HelpMedias $medias ;

    protected HelpReader $reader ;

    protected HelpRegister $register ;

    protected HelpModel $revisions ;

    protected function setUp() :void
    {
        parent::setUp() ;

        mkdir( $this->work . '/copies' , 0700 ) ;

        $sizes = [ new MediaSize( 'small' , 5 ) , new MediaSize( 'large' , 10 ) ] ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'help'    , 'Help'    , [ 'image/*' , 'image/svg+xml' ] , 1048576 , maxPixels : 1000000 , sizes : $sizes ) ,
            new Catalogue( 'posters' , 'Posters' , [ 'image/*'                   ] , 1048576 , maxPixels : 1000000 ) ,
        ]) ;

        $this->storages = new Storages( [ 'disk' => new DiskStorage( $this->root ) ] , [ 'disk' => new DiskStorage( $this->work . '/copies' ) ] ) ;

        foreach( [ 'red' , 'green' , 'blue' ] as $color )
        {
            $this->recorder()->record( 'help' , $this->png( $color ) , MediaProvenance::UPLOADED ) ;
        }

        $this->recorder()->record( 'help'    , $this->svg()          , MediaProvenance::UPLOADED ) ;
        $this->recorder()->record( 'posters' , $this->png( 'black' ) , MediaProvenance::UPLOADED ) ;

        $guides     = new MediaResource( 'help_guides' , 'help_guides' , 'models:help' , '/help' ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $guides ] ) , $this->catalogues ) ;

        $properties->create( [ 'resource' => 'help_guides' , 'name' => 'medias' , 'catalogues' => [ 'help' ] , 'max' => 3 ] ) ;

        $this->guides    = new HelpModel() ;
        $this->links     = new MediaLinksModel() ;
        $this->logger    = new RecordingLogger() ;
        $this->revisions = new HelpModel() ;

        $attacher = new MediaAttacher( $this->links , $this->records , $properties , 'medias' ) ;
        $subjects = new HelpModel( [ 'selling' => [ '_key' => 'selling' ] ] ) ;

        $this->medias   = new HelpMedias( $attacher , $guides , $this->records , $this->catalogues , self::URL , logger : $this->logger ) ;
        $this->reader   = new HelpReader( $this->guides , $this->revisions , 'users.model' , 'fr' , $this->medias ) ;
        $this->register = new HelpRegister( $this->guides , $this->revisions , $subjects , [ 'fr' , 'en' ] , medias : $this->medias ) ;
    }

    /**
     * Writes a drawing in the directory of the test.
     *
     * @return string Its path.
     */
    protected function svg() :string
    {
        $file = $this->work . '/arrow.svg' ;

        file_put_contents( $file , '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="4"><path d="M0 0L8 4"/></svg>' ) ;

        return $file ;
    }

    /**
     * Returns the media linked to the guide.
     *
     * @return list<string> `position:medias/key`.
     */
    protected function linked() :array
    {
        return $this->links->order( 'help_guides/' . self::GUIDE , 'medias' ) ;
    }

    /**
     * Publishes the draft of the guide.
     */
    protected function publish() :void
    {
        $this->register->publish( self::GUIDE , $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'modified' ] ?? null , 'marie' ) ;
    }

    /**
     * Returns what a guide says, with some media.
     *
     * @param string ...$medias Their keys.
     *
     * @return array<string, mixed>
     */
    protected static function says( string ...$medias ) :array
    {
        $images = array_map( static fn( string $media ) :string => sprintf( '![Image %1$s](/medias/%1$s)' , $media ) , $medias ) ;

        return
        [
            'alternateName' => [ 'fr' => 'Du panier au devis' ] ,
            'description'   => [ 'fr' => 'Transformer un panier' ] ,
            'text'          => [ 'fr' => 'Ouvrez le panier. ' . implode( ' ' , $images ) ] ,
        ] ;
    }

    /**
     * Writes the draft of the guide again.
     *
     * @param array<string, mixed> $fields
     */
    protected function write( array $fields ) :void
    {
        $this->register->write( self::GUIDE , $fields , $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'modified' ] ?? null , 'marie' ) ;
    }
}
