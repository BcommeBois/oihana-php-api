<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\arango\exceptions\RequestValidationException ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaShareLinkStateCondition ;
use function oihana\api\medias\helpers\mediaShareLinkStateExpression ;

/**
 * The filters `status` and `pauseReason` of the share links.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaShareLinkStateCondition' )]
final class MediaShareLinkStateConditionTest extends TestCase
{
    /**
     * The collections of the tests.
     */
    private const array COLLECTIONS = [ 'folder' => 'folders' , 'media' => 'medias' , 'share' => 'shares' , 'user' => 'users' ] ;

    private static function catalogues() :Catalogues
    {
        return new Catalogues( [ new Catalogue( 'sheets' , 'Sheets' , [ 'application/pdf' ] , 1024 ) ] ) ;
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function values() :array
    {
        return
        [
            'the status'           => [ 'status'      , [ 'active' , 'exhausted' , 'expired' , 'paused' ] ] ,
            'why a link is paused' => [ 'pauseReason' , [ 'authorDisabled' , 'closed' , 'closedAgain' , 'notAllowed' , 'notManager' , 'passwordMissing' , 'trashed' ] ] ,
        ] ;
    }

    /**
     * @param string       $property
     * @param list<string> $known
     */
    #[DataProvider( 'values' )]
    public function testItTakesEveryValueAndNoOther( string $property , array $known ) :void
    {
        $binds = [] ;
        $value = mediaShareLinkStateExpression( self::catalogues() , self::COLLECTIONS , $binds , 'link' , $property ) ;
        $given = $binds ;

        $condition = mediaShareLinkStateCondition( self::catalogues() , self::COLLECTIONS , [ 'key' => $property , 'op' => 'in' , 'val' => $known ] , $binds , 'link' , $property ) ;
        $bound     = array_diff_key( $binds , $given ) ;

        $this->assertSame( [ $known ] , array_values( $bound ) ) ;
        $this->assertSame( '(' . $value . ' IN @' . array_key_first( $bound ) . ')' , $condition ) ;

        $this->expectExceptionObject( new RequestValidationException( sprintf( 'The filter "%s" expects one of %s.' , $property , implode( ', ' , $known ) ) ) ) ;

        mediaShareLinkStateCondition( self::catalogues() , self::COLLECTIONS , [ 'key' => $property , 'val' => 'draft' ] , $binds , 'link' , $property ) ;
    }

    public function testItComparesTheStatusByDefault() :void
    {
        $binds = [] ;

        $this->assertStringContainsString
        (
            'RETURN linkStatus) == @' ,
            mediaShareLinkStateCondition( self::catalogues() , self::COLLECTIONS , [ 'key' => 'status' , 'val' => 'active' ] , $binds )
        ) ;
    }
}
