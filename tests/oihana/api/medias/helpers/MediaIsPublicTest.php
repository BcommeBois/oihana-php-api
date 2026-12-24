<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\ImageObject ;

use function oihana\api\medias\helpers\mediaIsPublic ;

/**
 * The rule of a public read : a public catalogue, a published media, a file kept by the API, out of the trash.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaIsPublic' )]
final class MediaIsPublicTest extends TestCase
{
    /**
     * @param array<string,mixed> $changes
     *
     * @return array<string,mixed>
     */
    private static function media( array $changes = [] ) :array
    {
        return
        [
            'catalogue'     => 'posters' ,
            'nature'        => 'hosted' ,
            'datePublished' => '2026-01-02T10:00:00+00:00' ,
            ...$changes ,
        ] ;
    }

    private static function posters( bool $public = true ) :Catalogue
    {
        return new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , public : $public , maxPixels : 1000 ) ;
    }

    public function testAPublishedMediaOfAPublicCatalogueIsPublic() :void
    {
        $this->assertTrue( mediaIsPublic( self::posters() , self::media() ) ) ;
        $this->assertTrue( mediaIsPublic( self::posters() , (object) self::media() ) ) ;
        $this->assertTrue( mediaIsPublic( self::posters() , new ImageObject( self::media() ) ) , 'an object of its class' ) ;
        $this->assertTrue( mediaIsPublic( self::posters() , self::media( [ 'trashed' => null ] ) ) ) ;
    }

    public function testItIsPublicUntilItsRightsOfUseEnd() :void
    {
        $media = self::media( [ 'expires' => '2027-03-31T21:59:59Z' ] ) ;
        $end   = 1806530399 ;

        $this->assertTrue( mediaIsPublic( self::posters() , $media , $end - 1 ) , 'a second before' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , $media , $end ) , 'at the end' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , (object) $media , $end + 1 ) , 'after it' ) ;
        $this->assertTrue( mediaIsPublic( self::posters() , self::media( [ 'expires' => null ] ) ) , 'rights without an end' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , self::media( [ 'expires' => 'someday' ] ) ) , 'an end that cannot be read' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , self::media( [ 'expires' => '2020-01-01T00:00:00Z' ] ) ) , 'by the clock of the system' ) ;
    }

    public function testEachConditionMissingKeepsItPrivate() :void
    {
        $this->assertFalse( mediaIsPublic( self::posters( false ) , self::media() ) , 'a catalogue that is not public' ) ;
        $this->assertFalse( mediaIsPublic( null , self::media() ) , 'a catalogue no longer declared' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , self::media( [ 'datePublished' => null ] ) ) , 'not published' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , self::media( [ 'datePublished' => '' ] ) ) , 'an empty date' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , self::media( [ 'nature' => 'linked' ] ) ) , 'a file the API does not keep' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , self::media( [ 'trashed' => '2026-01-03T10:00:00+00:00' ] ) ) , 'in the trash' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , self::media( [ 'closedIn' => '101' ] ) ) , 'in a closed folder' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , self::media( [ 'closedIn' => (object) [ '_key' => '101' , 'name' => 'Contracts' ] ] ) ) , 'in a closed folder, as served' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , self::media( [ 'catalogue' => 'drafts' ] ) ) , 'of another catalogue' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , new ImageObject( self::media( [ 'closedIn' => '101' ] ) ) ) , 'an object of its class, in a closed folder' ) ;
        $this->assertFalse( mediaIsPublic( self::posters() , null ) ) ;
    }
}
