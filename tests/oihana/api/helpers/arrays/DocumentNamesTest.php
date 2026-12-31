<?php

namespace tests\oihana\api\helpers\arrays ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\arrays\documentNames ;

/**
 * The names of some documents, by key.
 *
 * @package tests\oihana\api\helpers\arrays
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\arrays\documentNames' )]
final class DocumentNamesTest extends TestCase
{
    public function testTheNamesAreGivenByKey() :void
    {
        $documents = [ (object) [ '_key' => 'a' , 'name' => 'admin' ] , (object) [ '_key' => '7' , 'name' => 'seller' ] ] ;

        $this->assertSame( [ 'a' => 'admin' , 7 => 'seller' ] , documentNames( $documents ) ) ;
        $this->assertSame( [] , documentNames( [] ) ) ;
    }

    public function testADocumentWithoutAKeyOrANameIsLeftOut() :void
    {
        $documents = [ (object) [ '_key' => 'a' ] , (object) [ 'name' => 'admin' ] , (object) [ '_key' => 'b' , 'name' => '' ] , [ '_key' => 'c' , 'name' => 'table' ] , null ] ;

        $this->assertSame( [] , documentNames( $documents ) ) ;
    }
}
