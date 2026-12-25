<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaFilterOperator ;

/**
 * Tests of {@see mediaFilterOperator()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaFilterOperator' )]
final class MediaFilterOperatorTest extends TestCase
{
    /**
     * The key of the filter.
     */
    private const string LEVEL = 'level' ;

    public function testTheOperatorIsReadAndIsAnEqualityByDefault() :void
    {
        $this->assertSame( FilterComparator::EQ , mediaFilterOperator( self::LEVEL , [ FilterParam::KEY => self::LEVEL ] ) ) ;
        $this->assertSame( FilterComparator::EQ , mediaFilterOperator( self::LEVEL , [ FilterParam::OP => '' ] ) ) ;

        foreach ( [ FilterComparator::EQ , FilterComparator::NE , FilterComparator::IN , FilterComparator::NIN ] as $operator )
        {
            $this->assertSame( $operator , mediaFilterOperator( self::LEVEL , [ FilterParam::OP => $operator , FilterParam::VAL => 'low' ] ) ) ;
        }
    }

    /**
     * @return array<string, array{ array<string, mixed> , string }>
     */
    public static function refusals() :array
    {
        $operators = 'The filter "level" takes the operators eq, ne, in and nin.' ;

        return
        [
            'an operator of a number' => [ [ FilterParam::OP => 'le' ] , $operators ] ,
            'an operator not a text'  => [ [ FilterParam::OP => [ FilterComparator::EQ ] ] , $operators ] ,
            'another parameter'       => [ [ 'alt' => 'upper' ] , 'The filter "level" does not take "alt".' ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $filter
     */
    #[DataProvider( 'refusals' )]
    public function testWhatCannotBeReadIsRefused( array $filter , string $message ) :void
    {
        $this->expectExceptionObject( new RequestValidationException( $message ) ) ;

        mediaFilterOperator( self::LEVEL , $filter ) ;
    }
}
