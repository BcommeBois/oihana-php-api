<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\arango\exceptions\RequestValidationException ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaPublicationCondition ;
use function oihana\api\medias\helpers\mediaPublicationExpression ;

/**
 * The filter `publication` of the media.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaPublicationCondition' )]
final class MediaPublicationConditionTest extends TestCase
{
    private static function catalogues() :Catalogues
    {
        return new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , public : true , maxPixels : 1000 ) ] ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: mixed}>
     */
    public static function filters() :array
    {
        return
        [
            'a value'              => [ [ 'val' => 'public' ] , '==' , 'public' ] ,
            'an empty operator'    => [ [ 'op' => '' , 'val' => 'none' ] , '==' , 'none' ] ,
            'eq'                   => [ [ 'op' => 'eq' , 'val' => 'paused' ] , '==' , 'paused' ] ,
            'ne'                   => [ [ 'op' => 'ne' , 'val' => 'none' ] , '!=' , 'none' ] ,
            'in'                   => [ [ 'op' => 'in' , 'val' => [ 'public' , 'paused' ] ] , 'IN' , [ 'public' , 'paused' ] ] ,
            'nin'                  => [ [ 'op' => 'nin' , 'val' => [ 'none' ] ] , 'NOT IN' , [ 'none' ] ] ,
        ] ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function refusals() :array
    {
        return
        [
            'no value'                 => [ [] ] ,
            'null'                     => [ [ 'val' => null ] ] ,
            'an unknown value'         => [ [ 'val' => 'draft' ] ] ,
            'another case'             => [ [ 'val' => 'Public' ] ] ,
            'a list with eq'           => [ [ 'val' => [ 'public' ] ] ] ,
            'a text with in'           => [ [ 'op' => 'in' , 'val' => 'public' ] ] ,
            'an empty list'            => [ [ 'op' => 'in' , 'val' => [] ] ] ,
            'an unknown value in it'   => [ [ 'op' => 'nin' , 'val' => [ 'public' , 'draft' ] ] ] ,
            'an operator of a number'  => [ [ 'op' => 'le' , 'val' => 'public' ] ] ,
            'an operator not a text'   => [ [ 'op' => [ 'eq' ] , 'val' => 'public' ] ] ,
            'an alteration'            => [ [ 'val' => 'public' , 'alt' => 'upper' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $filter
     */
    #[DataProvider( 'refusals' )]
    public function testAFilterThatCannotBeReadIsRefused( array $filter ) :void
    {
        $binds = [] ;

        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionCode( 400 ) ;

        mediaPublicationCondition( self::catalogues() , [ 'key' => 'publication' , ...$filter ] , $binds ) ;
    }

    /**
     * @param array<string, mixed> $filter
     * @param string               $comparator
     * @param mixed                $expected
     */
    #[DataProvider( 'filters' )]
    public function testItComparesThePublication( array $filter , string $comparator , mixed $expected ) :void
    {
        $binds = [] ;
        $value = mediaPublicationExpression( self::catalogues() , $binds , 'media' ) ;
        $given = $binds ;

        $condition = mediaPublicationCondition( self::catalogues() , [ 'key' => 'publication' , ...$filter ] , $binds , 'media' ) ;
        $bound     = array_diff_key( $binds , $given ) ;

        $this->assertCount( 1 , $bound ) ;
        $this->assertSame( $expected , array_first( $bound ) ) ;
        $this->assertSame( '(' . $value . ' ' . $comparator . ' @' . array_key_first( $bound ) . ')' , $condition ) ;
    }

    public function testTheRefusalNamesTheValues() :void
    {
        $binds = [] ;

        $this->expectExceptionMessage( 'The filter "publication" expects one of none, paused, public.' ) ;

        mediaPublicationCondition( self::catalogues() , [ 'key' => 'publication' , 'val' => 'draft' ] , $binds ) ;
    }
}
