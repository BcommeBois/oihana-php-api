<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaSubtitlesCondition ;

/**
 * Tests of {@see mediaSubtitlesCondition()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaSubtitlesCondition' )]
final class MediaSubtitlesConditionTest extends TestCase
{
    /**
     * The languages of the subtitles of a record ; `%s` is the bind variable of the role.
     */
    private const string LANGUAGES = 'media.companions[* FILTER CURRENT.role == @%s].inLanguage' ;

    /**
     * @return array<string, array{ array<string, mixed> , string , mixed }>
     */
    public static function languages() :array
    {
        return
        [
            'a language'         => [ [ FilterParam::VAL => 'fr' ] , 'IN' , 'fr' ] ,
            'another spelling'   => [ [ FilterParam::VAL => 'pt-br' ] , 'IN' , 'pt-BR' ] ,
            'not in a language'  => [ [ FilterParam::OP => FilterComparator::NE , FilterParam::VAL => 'fr' ] , 'NOT IN' , 'fr' ] ,
            'in one of several'  => [ [ FilterParam::OP => FilterComparator::IN , FilterParam::VAL => [ 'fr' , 'EN' ] ] , 'ANY IN' , [ 'fr' , 'en' ] ] ,
            'in none of several' => [ [ FilterParam::OP => FilterComparator::NIN , FilterParam::VAL => [ 'fr' , 'en' ] ] , 'NONE IN' , [ 'fr' , 'en' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $filter
     */
    #[DataProvider( 'languages' )]
    public function testItComparesTheLanguages( array $filter , string $comparator , mixed $expected ) :void
    {
        $binds             = [] ;
        $condition         = mediaSubtitlesCondition( [ FilterParam::KEY => MediaProp::SUBTITLES , ...$filter ] , $binds , 'media' ) ;
        [ $role , $value ] = array_map( strval( ... ) , array_keys( $binds ) ) ;

        $this->assertSame( [ MediaCompanionRole::SUBTITLE , $expected ] , array_values( $binds ) ) ;
        $this->assertSame( '(@' . $value . ' ' . $comparator . ' ' . sprintf( self::LANGUAGES , $role ) . ')' , $condition ) ;
    }

    public function testNullIsForTheMediaWithoutSubtitles() :void
    {
        foreach ( [ FilterComparator::EQ => '==' , FilterComparator::NE => '>' ] as $operator => $comparator )
        {
            $binds     = [] ;
            $condition = mediaSubtitlesCondition( [ FilterParam::OP => $operator , FilterParam::VAL => null ] , $binds , 'media' ) ;

            $this->assertSame( [ MediaCompanionRole::SUBTITLE ] , array_values( $binds ) ) ;
            $this->assertSame( '(LENGTH(' . sprintf( self::LANGUAGES , (string) array_key_first( $binds ) ) . ') ' . $comparator . ' 0)' , $condition ) ;
        }
    }

    /**
     * @return array<string, array{ array<string, mixed> }>
     */
    public static function refusals() :array
    {
        return
        [
            'no value'            => [ [] ] ,
            'a word'              => [ [ FilterParam::VAL => 'french' ] ] ,
            'an empty text'       => [ [ FilterParam::VAL => '' ] ] ,
            'a number'            => [ [ FilterParam::VAL => 1 ] ] ,
            'a list with eq'      => [ [ FilterParam::VAL => [ 'fr' ] ] ] ,
            'a text with in'      => [ [ FilterParam::OP => FilterComparator::IN , FilterParam::VAL => 'fr' ] ] ,
            'null with in'        => [ [ FilterParam::OP => FilterComparator::IN , FilterParam::VAL => null ] ] ,
            'an empty list'       => [ [ FilterParam::OP => FilterComparator::IN , FilterParam::VAL => [] ] ] ,
            'null in a list'      => [ [ FilterParam::OP => FilterComparator::NIN , FilterParam::VAL => [ 'fr' , null ] ] ] ,
            'an unknown operator' => [ [ FilterParam::OP => 'le' , FilterParam::VAL => 'fr' ] ] ,
            'an alteration'       => [ [ FilterParam::VAL => 'fr' , 'alt' => 'upper' ] ] ,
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

        mediaSubtitlesCondition( [ FilterParam::KEY => MediaProp::SUBTITLES , ...$filter ] , $binds ) ;
    }
}
