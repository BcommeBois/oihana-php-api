<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaArchivePaths ;

/**
 * Tests of {@see mediaArchivePaths()} : each file in the folders it lies in.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaArchivePaths' )]
final class MediaArchivePathsTest extends TestCase
{
    public function testAFileLiesInItsFoldersWhateverTheirOrder() :void
    {
        $this->assertSame
        (
            [ 1 => 'plan.pdf' , 2 => 'Oak/plan.pdf' , 3 => 'Oak/North/plan.pdf' ] ,
            mediaArchivePaths
            (
                '200' ,
                [ '211' => [ '210' , 'North' ] , '210' => [ '200' , 'Oak' ] ] ,
                [ '1' => [ '200' , 'plan.pdf' ] , '2' => [ '210' , 'plan.pdf' ] , '3' => [ '211' , 'plan.pdf' ] ]
            )
        ) ;
    }

    public function testTheSameNameIsNumbered() :void
    {
        $this->assertSame
        (
            [ 1 => 'plan.pdf' , 2 => 'Plan (2).pdf' , 3 => 'plan (3).pdf' , 4 => 'OAK (3)' , 5 => 'Oak/a' , 6 => 'oak (2)/a' ] ,
            mediaArchivePaths
            (
                '200' ,
                [ '210' => [ '200' , 'Oak' ] , '220' => [ '200' , 'oak' ] ] ,
                [
                    '1' => [ '200' , 'plan.pdf' ] ,
                    '2' => [ '200' , 'Plan.pdf' ] ,
                    '3' => [ '200' , 'plan.pdf' ] ,
                    '4' => [ '200' , 'OAK'      ] ,
                    '5' => [ '210' , 'a'        ] ,
                    '6' => [ '220' , 'a'        ] ,
                ]
            )
        ) ;
    }

    public function testAFileWhoseFolderIsNotGivenIsLeftOut() :void
    {
        $this->assertSame( [] , mediaArchivePaths( '200' , [ '221' => [ '220' , 'Under a closed one' ] ] , [ '1' => [ '220' , 'a' ] , '2' => [ '221' , 'b' ] ] ) ) ;
    }
}
