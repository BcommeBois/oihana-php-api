<?php

namespace tests\oihana\api\medias\helpers ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaKeptPhotoData ;

/**
 * Tests of {@see mediaKeptPhotoData()} : the rule of the catalogue, then the choice of the sending, which never keeps
 * more than the catalogue allows.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaKeptPhotoDataTest extends TestCase
{
    /**
     * @param array<string, string> $photoData
     */
    private static function catalogue( array $photoData = [] ) :Catalogue
    {
        return new Catalogue( 'sites' , 'Sites' , [ 'image/*' ] , 4096 , maxPixels : 1000 , photoData : $photoData ) ;
    }

    public function testACatalogueThatSaysNothingKeepsEveryDataButThePosition() :void
    {
        $this->assertSame
        (
            [ MediaPhotoData::AUTHOR , MediaPhotoData::CAMERA , MediaPhotoData::CAPTION , MediaPhotoData::DATE_CREATED , MediaPhotoData::KEYWORDS ] ,
            mediaKeptPhotoData( self::catalogue() )
        ) ;
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: bool}>
     */
    public static function rulesAndChoices() :array
    {
        return
        [
            'keep, nothing said' => [ MediaPhotoRule::KEEP , null                 , true  ] ,
            'keep, kept'         => [ MediaPhotoRule::KEEP , MediaPhotoRule::KEEP , true  ] ,
            'keep, dropped'      => [ MediaPhotoRule::KEEP , MediaPhotoRule::DROP , false ] ,
            'ask, nothing said'  => [ MediaPhotoRule::ASK  , null                 , false ] ,
            'ask, kept'          => [ MediaPhotoRule::ASK  , MediaPhotoRule::KEEP , true  ] ,
            'ask, dropped'       => [ MediaPhotoRule::ASK  , MediaPhotoRule::DROP , false ] ,
            'drop, nothing said' => [ MediaPhotoRule::DROP , null                 , false ] ,
            'drop, kept'         => [ MediaPhotoRule::DROP , MediaPhotoRule::KEEP , false ] ,
            'drop, dropped'      => [ MediaPhotoRule::DROP , MediaPhotoRule::DROP , false ] ,
        ] ;
    }

    #[DataProvider( 'rulesAndChoices' )]
    public function testTheSendingNeverKeepsMoreThanTheCatalogueAllows( string $rule , ?string $choice , bool $kept ) :void
    {
        $choices = $choice === null ? [] : [ MediaPhotoData::CAMERA => $choice ] ;

        $this->assertSame( $kept , in_array( MediaPhotoData::CAMERA , mediaKeptPhotoData( self::catalogue( [ MediaPhotoData::CAMERA => $rule ] ) , $choices ) , true ) ) ;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string|null, 3: bool}>
     */
    public static function catalogueAndPropertyRules() :array
    {
        return
        [
            'keep, keep, nothing said' => [ MediaPhotoRule::KEEP , MediaPhotoRule::KEEP , null                 , true  ] ,
            'keep, ask, nothing said'  => [ MediaPhotoRule::KEEP , MediaPhotoRule::ASK  , null                 , false ] ,
            'keep, ask, kept'          => [ MediaPhotoRule::KEEP , MediaPhotoRule::ASK  , MediaPhotoRule::KEEP , true  ] ,
            'keep, drop, kept'         => [ MediaPhotoRule::KEEP , MediaPhotoRule::DROP , MediaPhotoRule::KEEP , false ] ,
            'ask, keep, nothing said'  => [ MediaPhotoRule::ASK  , MediaPhotoRule::KEEP , null                 , false ] ,
            'ask, keep, kept'          => [ MediaPhotoRule::ASK  , MediaPhotoRule::KEEP , MediaPhotoRule::KEEP , true  ] ,
            'ask, drop, kept'          => [ MediaPhotoRule::ASK  , MediaPhotoRule::DROP , MediaPhotoRule::KEEP , false ] ,
            'drop, keep, kept'         => [ MediaPhotoRule::DROP , MediaPhotoRule::KEEP , MediaPhotoRule::KEEP , false ] ,
            'keep, unknown, kept'      => [ MediaPhotoRule::KEEP , 'forever'            , MediaPhotoRule::KEEP , false ] ,
        ] ;
    }

    #[DataProvider( 'catalogueAndPropertyRules' )]
    public function testThePropertyOnlyNarrowsTheCatalogue( string $catalogue , string $property , ?string $choice , bool $kept ) :void
    {
        $choices = $choice === null ? [] : [ MediaPhotoData::CAMERA => $choice ] ;
        $data    = mediaKeptPhotoData( self::catalogue( [ MediaPhotoData::CAMERA => $catalogue ] ) , $choices , [ MediaPhotoData::CAMERA => $property ] ) ;

        $this->assertSame( $kept , in_array( MediaPhotoData::CAMERA , $data , true ) ) ;
    }

    public function testAPropertyThatSaysNothingLeavesTheCatalogue() :void
    {
        $this->assertSame( mediaKeptPhotoData( self::catalogue() ) , mediaKeptPhotoData( self::catalogue() , [] , [] ) ) ;
    }

    /**
     * @return array<string, array{0: array<mixed, mixed>}>
     */
    public static function unreadableChoices() :array
    {
        return
        [
            'an unknown data'  => [ [ 'heartbeat' => MediaPhotoRule::KEEP ] ] ,
            'a numbered data'  => [ [ MediaPhotoRule::KEEP ] ] ,
            'ask'              => [ [ MediaPhotoData::LOCATION => MediaPhotoRule::ASK ] ] ,
            'an unknown rule'  => [ [ MediaPhotoData::LOCATION => 'yes' ] ] ,
            'not a text'       => [ [ MediaPhotoData::LOCATION => [ MediaPhotoRule::KEEP ] ] ] ,
        ] ;
    }

    /**
     * @param array<mixed, mixed> $choices
     */
    #[DataProvider( 'unreadableChoices' )]
    public function testAnUnreadableChoiceIsRefused( array $choices ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        mediaKeptPhotoData( self::catalogue() , $choices ) ;
    }
}
