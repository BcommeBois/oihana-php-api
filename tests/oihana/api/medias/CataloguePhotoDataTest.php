<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of the `photoData` rule of a {@see Catalogue} : what it keeps of the data a photo tells of itself.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( Catalogue::class )]
final class CataloguePhotoDataTest extends TestCase
{
    /**
     * @param mixed $photoData The `photoData` of the block ; none when null.
     *
     * @return array<string, mixed>
     */
    private static function sites( mixed $photoData = null ) :array
    {
        $definition =
        [
            MediaConfig::KEY        => 'sites' ,
            MediaConfig::MIME_TYPES => [ 'image/*' ] ,
            MediaConfig::MAX_BYTES  => 10485760 ,
            MediaConfig::MAX_PIXELS => 40000000 ,
        ] ;

        if ( $photoData !== null )
        {
            $definition[ MediaConfig::PHOTO_DATA ] = $photoData ;
        }

        return $definition ;
    }

    public function testEveryDataIsKeptButThePositionByDefault() :void
    {
        $catalogue = Catalogue::fromArray( self::sites() ) ;

        $this->assertSame( [] , $catalogue->photoData ) ;
        $this->assertSame( MediaPhotoRule::ASK , $catalogue->photoRule( MediaPhotoData::LOCATION ) ) ;

        foreach ( [ MediaPhotoData::AUTHOR , MediaPhotoData::CAMERA , MediaPhotoData::CAPTION , MediaPhotoData::DATE_CREATED , MediaPhotoData::KEYWORDS ] as $data )
        {
            $this->assertSame( MediaPhotoRule::KEEP , $catalogue->photoRule( $data ) , $data ) ;
        }
    }

    public function testTheRulesGivenReplaceTheDefaultOnesOneByOne() :void
    {
        $catalogue = Catalogue::fromArray( self::sites( [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP , MediaPhotoData::AUTHOR => MediaPhotoRule::DROP ] ) ) ;

        $this->assertSame( MediaPhotoRule::KEEP , $catalogue->photoRule( MediaPhotoData::LOCATION ) ) ;
        $this->assertSame( MediaPhotoRule::DROP , $catalogue->photoRule( MediaPhotoData::AUTHOR   ) ) ;
        $this->assertSame( MediaPhotoRule::KEEP , $catalogue->photoRule( MediaPhotoData::CAMERA   ) ) ;
    }

    public function testADataTheMediaLibraryDoesNotKnowIsNeverKept() :void
    {
        $this->assertSame( MediaPhotoRule::DROP , Catalogue::fromArray( self::sites() )->photoRule( 'heartbeat' ) ) ;
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unreadableRules() :array
    {
        return
        [
            'not a table'          => [ 'keep' ] ,
            'a list'               => [ [ 'keep' ] ] ,
            'a rule not a string'  => [ [ MediaPhotoData::LOCATION => true ] ] ,
            'an unknown data'      => [ [ 'heartbeat' => MediaPhotoRule::KEEP ] ] ,
            'an unknown rule'      => [ [ MediaPhotoData::LOCATION => 'maybe' ] ] ,
        ] ;
    }

    #[DataProvider( 'unreadableRules' )]
    public function testAnUnreadableRuleIsRefused( mixed $photoData ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        Catalogue::fromArray( self::sites( $photoData ) ) ;
    }
}
