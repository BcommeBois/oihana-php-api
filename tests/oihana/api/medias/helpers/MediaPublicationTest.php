<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaPublication ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\ImageObject ;

use function oihana\api\medias\helpers\mediaPublication ;

/**
 * What the publication of a media gives now : read without a token, paused, or none.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaPublication' )]
final class MediaPublicationTest extends TestCase
{
    /**
     * The end of the rights of the cases, `2027-03-31T21:59:59Z`.
     */
    private const int END = 1806530399 ;

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function cases() :array
    {
        return
        [
            'published'                    => [ MediaPublication::PUBLIC , [] ] ,
            'an empty end'                 => [ MediaPublication::PUBLIC , [ 'expires' => '' ] ] ,
            'in a closed folder'           => [ MediaPublication::PAUSED , [ 'closedIn' => '100043' ] ] ,
            'in the trash'                 => [ MediaPublication::PAUSED , [ 'trashed' => '2026-02-01T10:00:00Z' ] ] ,
            'a file kept elsewhere'        => [ MediaPublication::PAUSED , [ 'nature' => 'remote' ] ] ,
            'of another catalogue'         => [ MediaPublication::PAUSED , [ 'catalogue' => 'drafts' ] ] ,
            'an end that cannot be read'   => [ MediaPublication::PAUSED , [ 'expires' => 'someday' ] ] ,
            'not published'                => [ MediaPublication::NONE   , [ 'datePublished' => null ] ] ,
            'an empty date'                => [ MediaPublication::NONE   , [ 'datePublished' => '' ] ] ,
            'not published, in the trash'  => [ MediaPublication::NONE   , [ 'datePublished' => null , 'trashed' => '2026-02-01T10:00:00Z' ] ] ,
        ] ;
    }

    private static function catalogue( bool $public = true ) :Catalogue
    {
        return new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , public : $public , maxPixels : 1000 ) ;
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private static function media( array $changes = [] ) :array
    {
        return [ 'catalogue' => 'posters' , 'nature' => 'hosted' , 'datePublished' => '2026-01-02T10:00:00Z' , ...$changes ] ;
    }

    public function testACatalogueThatIsNotPublicPausesIt() :void
    {
        $this->assertSame( MediaPublication::PAUSED , mediaPublication( self::catalogue( false ) , self::media() ) ) ;
        $this->assertSame( MediaPublication::PAUSED , mediaPublication( null , self::media() ) , 'a catalogue no longer declared' ) ;
        $this->assertSame( MediaPublication::NONE   , mediaPublication( null , self::media( [ 'datePublished' => null ] ) ) ) ;
    }

    /**
     * @param string               $expected
     * @param array<string, mixed> $changes
     */
    #[DataProvider( 'cases' )]
    public function testEachCase( string $expected , array $changes ) :void
    {
        $media = self::media( $changes ) ;

        $this->assertSame( $expected , mediaPublication( self::catalogue() , $media ) , 'an array' ) ;
        $this->assertSame( $expected , mediaPublication( self::catalogue() , (object) $media ) , 'an object' ) ;
        $this->assertSame( $expected , mediaPublication( self::catalogue() , new ImageObject( $media ) ) , 'an object of its class' ) ;
    }

    public function testNoRecordIsNotPublished() :void
    {
        $this->assertSame( MediaPublication::NONE , mediaPublication( self::catalogue() , null ) ) ;
    }

    public function testTheEndOfTheRightsPausesIt() :void
    {
        $media = self::media( [ 'expires' => '2027-03-31T21:59:59Z' ] ) ;

        $this->assertSame( MediaPublication::PUBLIC , mediaPublication( self::catalogue() , $media , self::END - 1 ) , 'a second before' ) ;
        $this->assertSame( MediaPublication::PAUSED , mediaPublication( self::catalogue() , $media , self::END ) , 'at the end' ) ;
    }
}
