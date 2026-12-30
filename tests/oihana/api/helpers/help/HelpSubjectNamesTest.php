<?php

namespace tests\oihana\api\helpers\help ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\help\HelpModel ;

use function oihana\api\helpers\help\helpSubjectNames ;

/**
 * The names of the subjects of the help guides.
 *
 * @package tests\oihana\api\helpers\help
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\help\helpSubjectNames' )]
final class HelpSubjectNamesTest extends TestCase
{
    public function testTheNamesAreGivenByKey() :void
    {
        $subjects = new HelpModel
        ([
            'a' => [ '_key' => 'a' , 'name' => 'selling' ] ,
            'b' => [ '_key' => 'b' , 'name' => 'files'   ] ,
            'c' => [ '_key' => 'c' ] ,
        ]) ;

        $this->assertSame( [ 'a' => 'selling' , 'b' => 'files' ] , helpSubjectNames( $subjects ) ) ;
        $this->assertSame( [] , helpSubjectNames( new HelpModel() ) ) ;
    }
}
