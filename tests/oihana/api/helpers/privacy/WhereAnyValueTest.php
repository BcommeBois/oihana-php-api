<?php

namespace tests\oihana\api\helpers\privacy ;

use oihana\exceptions\ValidationException ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\privacy\whereAnyValue ;

/**
 * A condition on a path, or on the values of a list.
 *
 * @package tests\oihana\api\helpers\privacy
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\privacy\whereAnyValue' )]
final class WhereAnyValueTest extends TestCase
{
    /**
     * @return array<string, array{ 0 : string , 1 : string }>
     */
    public static function paths() :array
    {
        return
        [
            'an attribute'         => [ 'email'                 , 'doc.email == @email' ] ,
            'an attribute inside'  => [ 'customer.id'           , 'doc.customer.id == @email' ] ,
            'an attribute of rows' => [ 'contactPoint[*].email' , 'LENGTH(doc.contactPoint[* FILTER CURRENT.email == @email]) > 0' ] ,
            'rows inside'          => [ 'about.people[*].a.b'   , 'LENGTH(doc.about.people[* FILTER CURRENT.a.b == @email]) > 0' ] ,
            'bare values'          => [ 'emails[*]'             , 'LENGTH(doc.emails[* FILTER CURRENT == @email]) > 0' ] ,
        ] ;
    }

    /**
     * @return array<string, array{ 0 : string }>
     */
    public static function refused() :array
    {
        return
        [
            'nothing'           => [ '' ] ,
            'code'              => [ 'email == 1 || true' ] ,
            'code in the rows'  => [ 'contactPoint[*].email == 1 || true' ] ,
            'two lists'         => [ 'employee[*].contactPoint[*].email' ] ,
        ] ;
    }

    #[DataProvider( 'paths' )]
    public function testItWritesTheConditionOnThePath( string $path , string $expected ) :void
    {
        $condition = whereAnyValue( $path , static fn( string $value ) :string => $value . ' == @email' ) ;

        $this->assertSame( str_replace( ' ' , '' , $expected ) , str_replace( ' ' , '' , $condition ) ) ;
    }

    #[DataProvider( 'refused' )]
    public function testItRefusesWhatIsNotAPath( string $path ) :void
    {
        $this->expectException( ValidationException::class ) ;

        whereAnyValue( $path , static fn( string $value ) :string => $value ) ;
    }
}
