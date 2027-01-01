<?php

namespace tests\oihana\api\helpers\audience ;

use oihana\models\interfaces\ListModel ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\help\HelpModel ;

use function oihana\api\helpers\audience\audienceProfiles ;

/**
 * The profiles an account is of : those whose role it holds, and whose type is the one of a person it is linked to.
 *
 * @package tests\oihana\api\helpers\audience
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\audience\audienceProfiles' )]
final class AudienceProfilesTest extends TestCase
{
    /**
     * The address of a seller, as a person holds it.
     */
    private const string SELLER = 'https://schema.oihana.xyz/Seller' ;

    /**
     * @return array<string, array{ 0 : list<string> , 1 : list<string> , 2 : list<string> }>
     */
    public static function accounts() :array
    {
        return
        [
            'the role and the type'        => [ [ '7' ]       , [ self::SELLER ]           , [ '1' , '2' ] ] ,
            'one of its roles and types'   => [ [ '9' , '7' ] , [ 'Other' , self::SELLER ] , [ '1' , '2' ] ] ,
            'the role, linked to nobody'   => [ [ '7' ]       , []                         , []            ] ,
            'the type without the role'    => [ [ '8' ]       , [ self::SELLER ]           , []            ] ,
            'neither a role nor a person'  => [ []            , []                         , []            ] ,
            'a person, and no role'        => [ []            , [ self::SELLER ]           , []            ] ,
        ] ;
    }

    /**
     * @param list<string> $roles
     * @param list<string> $types
     * @param list<string> $expected
     */
    #[DataProvider( 'accounts' )]
    public function testAnAccountIsOfAProfileByItsRoleAndItsPerson( array $roles , array $types , array $expected ) :void
    {
        $profiles = new HelpModel
        ([
            '1' => [ '_key' => '1' , 'role' => '7' , 'expectedType' => self::SELLER ] ,
            '2' => [ '_key' => '2' , 'role' => '7' , 'expectedType' => self::SELLER ] ,
            '3' => [ '_key' => '3' , 'role' => '7' , 'expectedType' => 'Seller'     ] , // a short name is the one of nobody
            '4' => [ '_key' => '4' , 'role' => '7' ] ,
            '5' => [ '_key' => '5' , 'expectedType' => self::SELLER ] ,
        ]) ;

        $this->assertSame( $expected , audienceProfiles( $profiles , $roles , $types ) ) ;
    }

    public function testNothingIsReadForAnAccountWithoutARoleOrWithoutAPerson() :void
    {
        $profiles = $this->createMock( ListModel::class ) ;
        $profiles->expects( $this->never() )->method( 'list' ) ;

        $this->assertSame( [] , audienceProfiles( $profiles , [ '7' ] , [] ) ) ;
        $this->assertSame( [] , audienceProfiles( $profiles , [] , [ self::SELLER ] ) ) ;
    }
}
