<?php

namespace tests\oihana\api\help ;

use RuntimeException ;

use oihana\api\exceptions\HelpMediaRefusedException ;
use oihana\api\help\HelpMedias ;
use oihana\api\help\HelpReader ;
use oihana\api\help\HelpRegister ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\MediaAttacher ;
use oihana\medias\MediaProperties ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;
use oihana\models\interfaces\ListModel ;

use PHPUnit\Framework\Attributes\CoversClass ;

use tests\oihana\api\medias\MediaPropertiesModel ;

/**
 * The images of the help guides : what a guide may name, what it holds, and what its readers are given.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpMediaRefusedException::class )]
#[CoversClass( HelpMedias::class )]
#[CoversClass( HelpReader::class )]
#[CoversClass( HelpRegister::class )]
final class HelpMediasTest extends HelpMediasTestCase
{
    // =========================================================================
    // What a guide holds
    // =========================================================================

    public function testTheMediaOfEveryLanguageAreGivenOnce() :void
    {
        $online = [ 'fr' => '![Un](/medias/2) ![Deux](/medias/1)' , 'en' => '![One](/medias/2)' , 'de' => null ] ;

        $this->assertSame( [ '2' , '1' , '3' ] , HelpMedias::keysOf( $online , null , '![Trois](/medias/3)' , (object) [ 'fr' => '![Un](/medias/1)' ] ) ) ;
        $this->assertSame( [] , HelpMedias::keysOf() ) ;
    }

    public function testAGuideHoldsTheMediaOfWhatIsOnlineAndOfItsDraft() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'selling' , ...self::says( '1' , '2' ) ] , 'marie' ) ;
        $this->assertSame( [ '0:medias/1' , '1:medias/2' ] , $this->linked() ) ;

        $this->publish() ;
        $this->assertSame( [ '0:medias/1' , '1:medias/2' ] , $this->linked() ) ;

        // The draft no longer names 1, that the guide still shows online.
        $this->write( self::says( '2' , '3' ) ) ;
        $this->assertSame( [ '0:medias/1' , '1:medias/2' , '2:medias/3' ] , $this->linked() ) ;

        $this->register->discard( self::GUIDE , $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'modified' ] , 'marie' ) ;
        $this->assertSame( [ '0:medias/1' , '1:medias/2' ] , $this->linked() ) ;

        $this->write( self::says( '3' ) ) ;
        $this->publish() ;
        $this->assertSame( [ '0:medias/3' ] , $this->linked() ) ;

        $this->register->unpublish( self::GUIDE , 'marie' ) ;
        $this->assertSame( [ '0:medias/3' ] , $this->linked() ) ;
        $this->assertSame( [ 'help' ] , array_values( array_unique( array_column( $this->links->edges , 'origin' ) ) ) ) ;
    }

    // =========================================================================
    // What is refused
    // =========================================================================

    public function testAMediaRefusedLeavesTheGuideAsItWas() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'selling' , ...self::says( '1' , '2' ) ] , 'marie' ) ;

        $before = [ $this->guides->rows , $this->links->edges ] ;

        $this->assertMediaRefused( MediaRejection::UNKNOWN_MEDIA , '404' , fn() => $this->write( self::says( '1' , '404' ) ) ) ;
        $this->assertMediaRefused( MediaRejection::NOT_ADMITTED  , '5'   , fn() => $this->write( self::says( '5' ) ) ) ;
        $this->assertMediaRefused( MediaRejection::PROPERTY_FULL , null  , fn() => $this->write( self::says( '1' , '2' , '3' , '4' ) ) ) ;
        $this->assertMediaRefused( MediaRejection::UNKNOWN_MEDIA , '404' , fn() => $this->register->create( 'x' , [ 'about' => 'selling' , ...self::says( '404' ) ] , 'marie' ) ) ;

        $this->assertSame( $before , [ $this->guides->rows , $this->links->edges ] ) ;
    }

    public function testAMediaOfACatalogueTheWriterDoesNotReadIsUnknown() :void
    {
        $new = [ 'about' => 'selling' , ...self::says( '1' ) ] ;

        $this->assertMediaRefused( MediaRejection::UNKNOWN_MEDIA , '1' , fn() => $this->register->create( self::GUIDE , $new , 'marie' , [ 'posters' ] ) ) ;

        $this->register->create( self::GUIDE , $new , 'marie' , [ 'help' ] ) ;

        // Somebody who does not read the catalogue corrects the text around the image, and adds none.
        $this->register->write( self::GUIDE , self::says( '1' ) , $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'modified' ] , 'paul' , [] ) ;

        $modified = $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'modified' ] ;

        $this->assertMediaRefused( MediaRejection::UNKNOWN_MEDIA , '2' , fn() => $this->register->write( self::GUIDE , self::says( '1' , '2' ) , $modified , 'paul' , [] ) ) ;
    }

    public function testAMediaThatIsGoneKeepsNobodyFromCorrectingTheRest() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'selling' , ...self::says( '1' , '2' ) ] , 'marie' ) ;

        // 1 is thrown away, 2 is erased with its links.
        $this->records->records[ 0 ][ 'trashed' ] = '2030-01-01T00:00:00Z' ;
        $this->records->delete( [ 'value' => '2' ] ) ;
        $this->links->edges = array_filter( $this->links->edges , static fn( array $edge ) :bool => $edge[ '_to' ] !== 'medias/2' ) ;

        $this->write( [ ...self::says( '1' , '2' , '3' ) , 'description' => [ 'fr' => 'Corrigé' ] ] ) ;

        $this->assertSame( 'Corrigé' , $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'description' ][ 'fr' ] ) ;
        $this->assertSame( [ '0:medias/1' , '1:medias/3' ] , $this->linked() ) ;
        $this->assertSame( [ '3' ] , array_column( $this->reader->draft( self::GUIDE )->medias , '_key' ) ) ;
        $this->assertCount( 1 , $this->logger->lines ) ;

        // Once out of the guide, it cannot come back : a former content that names it is refused.
        $this->write( self::says( '3' ) ) ;
        $this->assertMediaRefused( MediaRejection::UNKNOWN_MEDIA , '1' , fn() => $this->write( self::says( '1' , '3' ) ) ) ;
    }

    // =========================================================================
    // What is read
    // =========================================================================

    public function testAGuideGivesItsImagesWithTheirAddresses() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'selling' , ...self::says( '4' , '1' ) ] , 'marie' ) ;
        $this->publish() ;

        [ $drawing , $image ] = $this->reader->guide( self::GUIDE )->medias ;

        $address = self::URL . '/' . self::GUIDE . '/medias/' ;

        $this->assertSame( [ '4' , 'image/svg+xml' ] , [ $drawing[ '_key' ] , $drawing[ 'encodingFormat' ] ] ) ;
        $this->assertStringStartsWith( $address . '4?v=' , $drawing[ 'contentUrl' ] ) ;
        $this->assertArrayNotHasKey( 'thumbnail' , $drawing ) ;

        $this->assertSame( [ '1' , 'image/png' , 20 , 10 ] , [ $image[ '_key' ] , $image[ 'encodingFormat' ] , $image[ 'width' ] , $image[ 'height' ] ] ) ;
        $this->assertStringEndsWith( 'ImageObject' , $image[ 'additionalType' ] ) ;
        $this->assertSame( $address . '1' , $image[ 'contentUrl' ] ) ;
        $this->assertSame( [ 'small' => 5 , 'large' => 10 ] , array_column( $image[ 'thumbnail' ] , 'width' , 'name' ) ) ;
        $this->assertStringStartsWith( $address . '1?size=small&v=' , $image[ 'thumbnail' ][ 0 ][ 'contentUrl' ] ) ;

        foreach( [ 'catalogue' , 'companions' , 'name' , 'nature' , 'sha256' , 'storage' ] as $hidden )
        {
            $this->assertArrayNotHasKey( $hidden , $image ) ;
        }
    }

    public function testOnlyWhatSaysSomethingHasMedias() :void
    {
        $says = self::says( '1' ) ;

        $says[ 'alternateName' ][ 'en' ] = 'From basket to quote' ;
        $says[ 'description'   ][ 'en' ] = 'Turn a basket into a quote' ;
        $says[ 'text'          ][ 'en' ] = 'Open the basket. ![Image 2](/medias/2)' ;

        $this->register->create( self::GUIDE , [ 'about' => 'selling' , ...$says ] , 'marie' ) ;
        $this->assertSame( [] , $this->reader->guide( self::GUIDE , manage : true )->medias ) ;

        $this->publish() ;
        $this->write( self::says( '3' ) ) ;

        $keys     = static fn( object $content ) :array => array_column( $content->medias , '_key' ) ;
        $revision = array_key_first( $this->revisions->rows ) ;

        $this->assertSame( [ '1' , '2' ] , $keys( $this->reader->guide( self::GUIDE ) ) ) ;
        $this->assertSame( [ '2' ]       , $keys( $this->reader->guide( self::GUIDE , language : 'en' ) ) ) ;
        $this->assertSame( [ '3' ]       , $keys( $this->reader->draft( self::GUIDE ) ) ) ;
        $this->assertSame( [ '1' , '2' ] , $keys( $this->reader->revision( self::GUIDE , (string) $revision ) ) ) ;

        $this->assertObjectNotHasProperty( 'medias' , $this->reader->guides()[ 0 ] ) ;
        $this->assertObjectNotHasProperty( 'medias' , $this->reader->revisions( self::GUIDE )[ 0 ] ) ;
        $this->assertObjectNotHasProperty( 'medias' , new HelpReader( $this->guides , $this->revisions , 'users.model' , 'fr' )->guide( self::GUIDE ) ) ;
    }

    public function testAGuideIsReadWithoutTheImagesThatCannotBe() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'selling' , ...self::says( '1' , '2' ) ] , 'marie' ) ;
        $this->publish() ;

        $this->records->records[ 0 ][ 'trashed' ] = '2030-01-01T00:00:00Z' ;

        $this->assertSame( [ '2' ] , array_column( $this->reader->guide( self::GUIDE )->medias , '_key' ) ) ;

        $down = $this->createStub( ListModel::class ) ;

        $down->method( 'list' )->willThrowException( new RuntimeException( 'the base does not answer' ) ) ;

        $guides   = new MediaResource( 'help_guides' , 'help_guides' , 'models:help' , '/help' ) ;
        $attacher = new MediaAttacher( $this->links , $this->records , new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $guides ] ) , $this->catalogues ) , 'medias' ) ;
        $medias   = new HelpMedias( $attacher , $guides , $down , $this->catalogues , self::URL , logger : $this->logger ) ;

        $this->assertSame( [] , new HelpReader( $this->guides , $this->revisions , 'users.model' , 'fr' , $medias )->guide( self::GUIDE )->medias ) ;
        $this->assertCount( 1 , $this->logger->lines ) ;
    }

    public function testWhoIsShownAMedia() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'selling' , ...self::says( '1' ) ] , 'marie' ) ;

        $this->assertSame( [ false , true ] , $this->shown( '1' ) ) ;

        $this->publish() ;
        $this->write( self::says( '2' ) ) ;

        $this->assertSame( [ true  , true  ] , $this->shown( '1' ) ) ;
        $this->assertSame( [ false , true  ] , $this->shown( '2' ) ) ;
        $this->assertSame( [ false , false ] , $this->shown( '3' ) ) ;

        // 1 is now in a former content only.
        $this->publish() ;

        $this->assertSame( [ false , true ] , $this->shown( '1' ) ) ;
        $this->assertSame( [ true  , true ] , $this->shown( '2' ) ) ;

        $this->register->unpublish( self::GUIDE , 'marie' ) ;

        $this->assertSame( [ false , true ] , $this->shown( '2' ) ) ;
        $this->assertFalse( $this->reader->shows( 'unknown' , '2' , manage : true ) ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Asserts that a media is refused.
     *
     * @param callable():mixed $write
     */
    private function assertMediaRefused( string $reason , ?string $media , callable $write ) :void
    {
        try
        {
            $write() ;
        }
        catch( HelpMediaRefusedException $exception )
        {
            $this->assertSame( [ $reason , $media ] , [ $exception->reason , $exception->media ] ) ;
            return ;
        }

        $this->fail( 'It was taken.' ) ;
    }

    /**
     * Tells whether the guide shows a media to a reader, then to who writes.
     *
     * @return array{bool, bool}
     */
    private function shown( string $media ) :array
    {
        return [ $this->reader->shows( self::GUIDE , $media ) , $this->reader->shows( self::GUIDE , $media , manage : true ) ] ;
    }
}
