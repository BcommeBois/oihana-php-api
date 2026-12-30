<?php

namespace tests\oihana\api\search ;

use oihana\api\search\SearchQuestion ;
use oihana\api\search\SmallWords ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * The small words of a question.
 *
 * @package tests\oihana\api\search
 * @author  Marc Alcaraz
 */
#[CoversClass( SmallWords::class )]
final class SmallWordsTest extends TestCase
{
    public function testEachListHoldsSingleWordsInSmallLettersOnce() :void
    {
        foreach( SmallWords::BY_LANGUAGE as $language => $words )
        {
            $this->assertSame( array_values( array_unique( $words ) ) , $words , $language ) ;
            $this->assertSame( array_map( mb_strtolower( ... ) , $words ) , $words , $language ) ;

            foreach( $words as $word )
            {
                $this->assertSame( [ $word ] , SearchQuestion::wordsOf( $word ) , $language ) ;
            }
        }
    }

    public function testAWordThatMeansSomethingIsNotSmall() :void
    {
        foreach( [ 'ca' , 'avoir' , 'may' , 'devis' , 'prix' ] as $word )
        {
            $this->assertNotContains( $word , SmallWords::of([ 'en' , 'fr' ]) ) ;
        }
    }

    public function testTheWordsOfSomeLanguagesAreGivenOnce() :void
    {
        $this->assertSame( SmallWords::FR , SmallWords::of([ 'fr' ]) ) ;
        $this->assertSame( [] , SmallWords::of([ 'de' ]) ) ;
        $this->assertSame( [] , SmallWords::of([]) ) ;

        $both = SmallWords::of([ 'fr' , 'en' ]) ;

        $this->assertSame( array_values( array_unique( $both ) ) , $both ) ;
        $this->assertContains( 'comment' , $both ) ;
        $this->assertContains( 'how' , $both ) ;
    }
}
