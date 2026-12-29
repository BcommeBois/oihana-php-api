<?php

namespace tests\oihana\api\privacy ;

use oihana\api\privacy\PrivacySubject ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Who the data are about.
 *
 * @package tests\oihana\api\privacy
 * @author  Marc Alcaraz
 */
#[CoversClass( PrivacySubject::class )]
final class PrivacySubjectTest extends TestCase
{
    public function testItKeepsEachKeyOnceAndDropsAnEmptyKind() :void
    {
        $subject = new PrivacySubject( [ 'users' => [ '42' , '7' , '42' ] , 'people' => [] ] ) ;

        $this->assertSame( [ 'users' => [ '42' , '7' ] ] , $subject->keys ) ;
        $this->assertNull( $subject->email ) ;
        $this->assertFalse( $subject->isEmpty() ) ;
    }

    public function testItWritesTheAddressTheWayItIsCompared() :void
    {
        $this->assertSame( 'élodie@example.com' , new PrivacySubject( [] , ' Élodie@Example.com ' )->email ) ;
        $this->assertFalse( new PrivacySubject( [] , 'nadia@example.com' )->isEmpty() ) ;
    }

    public function testNobodyIsChosenWithoutAKeyNorAnAddress() :void
    {
        $this->assertTrue( new PrivacySubject()->isEmpty() ) ;
        $this->assertTrue( new PrivacySubject( [ 'users' => [] ] , '  ' )->isEmpty() ) ;
    }
}
