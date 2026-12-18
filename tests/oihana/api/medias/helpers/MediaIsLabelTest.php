<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaIsLabel ;

/**
 * Tests of {@see mediaIsLabel()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaIsLabelTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function values() :array
    {
        return
        [
            'a text'                  => [ 'Photos'                                  , true  ] ,
            'an empty text'           => [ ''                                        , true  ] ,
            'a text by language'      => [ [ 'fr' => 'Photos' , 'en' => 'Photos' ]   , true  ] ,
            'a language and a region' => [ [ 'fr-CA' => 'Photos' ]                   , true  ] ,
            'no language'             => [ []                                        , false ] ,
            'a word, not a language'  => [ [ 'french' => 'Photos' ]                  , false ] ,
            'an uppercase language'   => [ [ 'FR' => 'Photos' ]                      , false ] ,
            'a list'                  => [ [ 'Photos' ]                              , false ] ,
            'a number by language'    => [ [ 'fr' => 42 ]                            , false ] ,
            'a number'                => [ 42                                        , false ] ,
            'null'                    => [ null                                      , false ] ,
        ] ;
    }

    #[DataProvider( 'values' )]
    public function testTellsALabel( mixed $value , bool $expected ) :void
    {
        $this->assertSame( $expected , mediaIsLabel( $value ) ) ;
    }
}
