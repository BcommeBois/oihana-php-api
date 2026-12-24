<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\arango\exceptions\RequestValidationException ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaValueCondition ;

/**
 * The filter on a value the query works out, one of a list known beforehand.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaValueCondition' )]
final class MediaValueConditionTest extends TestCase
{
    /**
     * The values of the filter.
     */
    private const array KNOWN = [ 'low' , 'high' ] ;

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: mixed}>
     */
    public static function filters() :array
    {
        return
        [
            'a value'           => [ [ 'val' => 'low' ] , '==' , 'low' ] ,
            'an empty operator' => [ [ 'op' => '' , 'val' => 'low' ] , '==' , 'low' ] ,
            'eq'                => [ [ 'op' => 'eq' , 'val' => 'high' ] , '==' , 'high' ] ,
            'ne'                => [ [ 'op' => 'ne' , 'val' => 'high' ] , '!=' , 'high' ] ,
            'in'                => [ [ 'op' => 'in' , 'val' => [ 'high' , 'low' ] ] , 'IN' , [ 'high' , 'low' ] ] ,
            'nin'               => [ [ 'op' => 'nin' , 'val' => [ 'low' ] ] , 'NOT IN' , [ 'low' ] ] ,
        ] ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusals() :array
    {
        $one  = 'The filter "level" expects one of low, high.' ;
        $list = 'The filter "level" expects a list of low, high.' ;
        $op   = 'The filter "level" takes the operators eq, ne, in and nin.' ;

        return
        [
            'no value'                => [ [] , $one ] ,
            'null'                    => [ [ 'val' => null ] , $one ] ,
            'an unknown value'        => [ [ 'val' => 'medium' ] , $one ] ,
            'another case'            => [ [ 'val' => 'Low' ] , $one ] ,
            'a list with eq'          => [ [ 'val' => [ 'low' ] ] , $one ] ,
            'a text with in'          => [ [ 'op' => 'in' , 'val' => 'low' ] , $list ] ,
            'an empty list'           => [ [ 'op' => 'in' , 'val' => [] ] , $list ] ,
            'an unknown value in it'  => [ [ 'op' => 'nin' , 'val' => [ 'low' , 'medium' ] ] , $list ] ,
            'an operator of a number' => [ [ 'op' => 'le' , 'val' => 'low' ] , $op ] ,
            'an operator not a text'  => [ [ 'op' => [ 'eq' ] , 'val' => 'low' ] , $op ] ,
            'another parameter'       => [ [ 'val' => 'low' , 'alt' => 'upper' ] , 'The filter "level" does not take "alt".' ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $filter
     * @param string               $message
     */
    #[DataProvider( 'refusals' )]
    public function testAFilterThatCannotBeReadIsRefused( array $filter , string $message ) :void
    {
        $binds = [] ;

        $this->expectExceptionObject( new RequestValidationException( $message ) ) ;

        mediaValueCondition( 'level' , self::KNOWN , 'doc.level' , [ 'key' => 'level' , ...$filter ] , $binds ) ;
    }

    /**
     * @param array<string, mixed> $filter
     * @param string               $comparator
     * @param mixed                $expected
     */
    #[DataProvider( 'filters' )]
    public function testItComparesTheExpression( array $filter , string $comparator , mixed $expected ) :void
    {
        $binds     = [] ;
        $condition = mediaValueCondition( 'level' , self::KNOWN , 'doc.level' , [ 'key' => 'level' , ...$filter ] , $binds ) ;

        $this->assertSame( [ $expected ] , array_values( $binds ) ) ;
        $this->assertSame( '(doc.level ' . $comparator . ' @' . array_key_first( $binds ) . ')' , $condition ) ;
    }
}
