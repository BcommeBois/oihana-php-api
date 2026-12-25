<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaAutoPublication ;

/**
 * The publication of a media as it enters its catalogue.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaAutoPublication' )]
final class MediaAutoPublicationTest extends TestCase
{
    /**
     * The date of the test.
     */
    private const string DATE = '2027-03-04T09:12:45.120Z' ;

    /**
     * A record that enters.
     */
    private const array MEDIA = [ 'nature' => 'hosted' , 'closedIn' => null ] ;

    /**
     * A catalogue of drawings, which publishes them at once or not.
     */
    private static function icons( bool $autoPublish = true ) :Catalogue
    {
        return new Catalogue( 'icons' , 'Icons' , [ 'image/svg+xml' ] , 1024 , public : true , autoPublish : $autoPublish ) ;
    }

    public function testItIsPublishedByWhoLetsItIn() :void
    {
        $expected = [ 'datePublished' => self::DATE , 'publishedBy' => '73012' ] ;

        $this->assertSame( $expected , mediaAutoPublication( self::icons() ,          self::MEDIA , '73012' , self::DATE ) ) ;
        $this->assertSame( $expected , mediaAutoPublication( self::icons() , (object) self::MEDIA , '73012' , self::DATE ) , 'a record read as an object' ) ;
    }

    public function testAServiceNamesNobody() :void
    {
        foreach ( [ null , '' , 12 ] as $account )
        {
            $this->assertSame( [ 'datePublished' => self::DATE , 'publishedBy' => null ] , mediaAutoPublication( self::icons() , self::MEDIA , $account , self::DATE ) ) ;
        }
    }

    public function testTheDateIsNowByDefault() :void
    {
        $this->assertEqualsWithDelta( time() , strtotime( (string) ( mediaAutoPublication( self::icons() , self::MEDIA )[ 'datePublished' ] ?? '' ) ) , 5 ) ;
    }

    public function testACatalogueThatDoesNotPublishAtOncePublishesNothing() :void
    {
        $this->assertSame( [] , mediaAutoPublication( self::icons( false ) , self::MEDIA , '73012' ) ) ;
        $this->assertSame( [] , mediaAutoPublication( null , self::MEDIA , '73012' ) , 'a catalogue that is not declared' ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unpublished() :array
    {
        return
        [
            'a media of another site'  => [ [ 'nature' => 'embedded' ] ] ,
            'a record without nature'  => [ [ 'nature' => null ] ] ,
            'in a closed folder'       => [ [ 'closedIn' => '100' ] ] ,
            'its rights have ended'    => [ [ 'expires' => '2027-03-01' ] ] ,
            'rights that are not read' => [ [ 'expires' => 'soon' ] ] ,
            'already published'        => [ [ 'datePublished' => '2026-01-02T10:00:00Z' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider( 'unpublished' )]
    public function testAMediaThatCannotBePublishedIsNot( array $changes ) :void
    {
        $this->assertSame( [] , mediaAutoPublication( self::icons() , [ ...self::MEDIA , ...$changes ] , '73012' , self::DATE , (int) strtotime( self::DATE ) ) ) ;
    }

    public function testAMediaWhoseRightsStillRunIsPublished() :void
    {
        $this->assertNotSame( [] , mediaAutoPublication( self::icons() , [ ...self::MEDIA , 'expires' => '2027-06-01' ] , now : (int) strtotime( self::DATE ) ) ) ;
    }
}
